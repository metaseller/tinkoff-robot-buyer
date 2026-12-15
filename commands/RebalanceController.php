<?php

namespace app\commands;

use app\components\log\Log;
use app\components\traits\ProgressTrait;
use app\helpers\ArrayHelper;
use app\helpers\DateTimeHelper;
use app\helpers\NumbersHelper;
use app\models\TelegramBot;
use app\models\TIAccount;
use app\models\TIServices;
use Exception;
use Metaseller\TinkoffInvestApi2\dto\Price;
use Metaseller\TinkoffInvestApi2\dto\Quantity;
use Metaseller\TinkoffInvestApi2\exceptions\InstrumentNotFoundException;
use Metaseller\TinkoffInvestApi2\helpers\InstrumentsHelper;
use Metaseller\TinkoffInvestApi2\helpers\QuotationHelper;
use Throwable;
use Tinkoff\Invest\V1\Bond;
use Tinkoff\Invest\V1\Etf;
use Tinkoff\Invest\V1\CancelOrderRequest;
use Tinkoff\Invest\V1\GetOrdersRequest;
use Tinkoff\Invest\V1\GetOrdersResponse;
use Tinkoff\Invest\V1\OrderDirection;
use Tinkoff\Invest\V1\OrderExecutionReportStatus;
use Tinkoff\Invest\V1\OrderState;
use Tinkoff\Invest\V1\OrderType;
use Tinkoff\Invest\V1\PortfolioPosition;
use Tinkoff\Invest\V1\PortfolioResponse;
use Tinkoff\Invest\V1\Quotation;
use Tinkoff\Invest\V1\Share;
use Yii;
use yii\helpers\Console;
use yii\redis\Mutex;

/**
 * Консольный контроллер, обслуживающий стратегию автоматической ребалансировки и управления портфелем
 *
 * @package app\commands
 */
class RebalanceController extends BaseController
{
    use ProgressTrait;

    /**
     * @var string Режим работы "Автопокупка акций"
     */
    public const MODE_AUTO_BUY_SHARES = 'shares';

    /**
     * @var string Режим работы "Автопокупка облигаций"
     */
    public const MODE_AUTO_BUY_BONDS = 'bonds';

    /**
     * @var array Настройки временного периода, когда стратегия работает в экономичном режиме
     */
    public const ECONOMY_STRATEGY_WORK_HOURS = [
        'start' => [
            'h' => 15,
            'm' => 30,
        ],
        'end' => [
            'h' => 22,
            'm' => 40,
        ],
    ];

    /**
     * @var array Настройки временного периода, когда стратегия работает в форсированном режиме
     */
    public const FORCE_STRATEGY_WORK_HOURS = [
        'start' => [
            'h' => 22,
            'm' => 45,
        ],
        'end' => [
            'h' => 23,
            'm' => 35,
        ],
    ];

    /**
     * @var int Пауза после отмены заявки или продажи денежного фонда, в секундах
     */
    protected const int ORDER_SETTLEMENT_WAIT_SECONDS = 15;

    /**
     * @var int Срок хранения заявки в реестре, в секундах
     */
    protected const int ORDER_REGISTRY_TTL_SECONDS = DateTimeHelper::SECONDS_IN_DAY;

    /**
     * @var int Срок блокировки одновременных покупок на счёте, в секундах
     */
    protected const int BUY_ITERATION_LOCK_SECONDS = 30 * 60;

    /**
     * Выбор режима работы стратегии и запуск логики, соответствующей режиму
     *
     * @param string $strategy_alias Алиас стратегии
     *
     * @throws Exception
     *
     * @see RebalanceController::actionAutoBuyShares()
     * @see RebalanceController::actionAutoBuyBonds()
     */
    public function actionProcessing(string $strategy_alias): void
    {
        static::stdoutStart(__FUNCTION__, static::STRATEGY_MANAGE_LOG_TARGET);

        $current_mode = static::MODE_AUTO_BUY_BONDS;

        try {
            list ($economy_buy, $force_buy) = static::strategyWorkType();

            if (!$economy_buy && !$force_buy) {
                echo 'Sleep period' . PHP_EOL;

                static::stdoutEnd(static::STRATEGY_MANAGE_LOG_TARGET);

                return;
            }

            $all_manage_strategies = Yii::$app->params['strategies']['manage'] ?? [];
            $selected_strategy = $all_manage_strategies[$strategy_alias] ?? [];

            if (!$selected_strategy) {
                throw new Exception('Strategy not found');
            }

            $account = $selected_strategy['account'] ?? null;

            if (!$account) {
                echo 'Account is empty' . PHP_EOL;

                static::stdoutEnd(static::STRATEGY_MANAGE_LOG_TARGET);

                return;
            }

            $account = TIAccount::create($account);

            $current_mode = Yii::$app->cache->get(static::cacheKeyRebalanceMode($strategy_alias));

            echo 'Текущее состояние стратегии: ' . $current_mode . PHP_EOL;

            if (static::getForceRecalculateSharesTask($strategy_alias)) {
                try {
                    echo 'Выставлен флаг пересчета задания на покупку акций в рамках стратегии' . PHP_EOL;

                    static::setForceRecalculateSharesTaskFlag($strategy_alias, false);

                    $this->calculateSharesState($strategy_alias);
                } catch (Throwable $e) {
                    echo 'Возникла ошибка в ходе пересчета: ' . $e->getMessage() . PHP_EOL;
                }
            }

            $shares_task = Yii::$app->cache->get(static::cacheKeyStrategySharesTask($strategy_alias));

            if (!empty($shares_task)) {
                if ($current_mode !== self::MODE_AUTO_BUY_SHARES) {
                    $shares_percentage = Yii::$app->cache->get(static::cacheKeyStrategySharesPercentage($strategy_alias));

                    TelegramBot::notifyTelegram($account->accountId, static::escapeMarkdown('Появилось новое задание на покупку акций и режим работы переключен на АКЦИИ'));

                    $task_string = '';

                    if ($shares_percentage) {
                        foreach ($shares_percentage as $ticker => $target) {
                            if (!array_key_exists($ticker, $shares_task)) {
                                continue;
                            }

                            $task_string .= mb_sprintf("%-8s | %6s | %5s | %3s",
                                    $ticker,
                                    $target['target_quantity'],
                                    $target['target_quantity_to_buy'],
                                    $target['target_lots_to_buy'],

                                ) . PHP_EOL;
                        }
                    } else {
                        foreach ($shares_task as $ticker => $target) {
                            $task_string .= mb_sprintf("%-8s | %6s",
                                    $ticker,
                                    $target
                                ) . PHP_EOL;
                        }
                    }

                    if ($task_string) {
                        TelegramBot::notifyTelegram($account->accountId, '``` ' . static::escapeMarkdown('Состав задания:') . PHP_EOL . static::escapeMarkdown($task_string) . ' ```');
                    }
                }

                $current_mode = static::MODE_AUTO_BUY_SHARES;
            } else {
                if ($current_mode !== self::MODE_AUTO_BUY_BONDS) {
                    TelegramBot::notifyTelegram($account->accountId, static::escapeMarkdown('Режим работы переключен на ОБЛИГАЦИИ'));
                }

                $current_mode = static::MODE_AUTO_BUY_BONDS;
            }

            echo 'Следующее состояние стратегии: ' . $current_mode . PHP_EOL;

            Yii::$app->cache->set(static::cacheKeyRebalanceMode($strategy_alias), $current_mode);
        } catch (Throwable $e) {
            echo 'Ошибка: ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL;

            Log::error('Error on action ' . __FUNCTION__ . ': ' . $e->getMessage() . $e->getTraceAsString(), static::STRATEGY_MANAGE_LOG_TARGET);
        }

        if ($current_mode === static::MODE_AUTO_BUY_SHARES) {
            $this->actionAutoBuyShares($strategy_alias);
        } else {
            $this->actionAutoBuyBonds($strategy_alias);
        }

        static::stdoutEnd(static::STRATEGY_MANAGE_LOG_TARGET);
    }

    /**
     * Выполняет одну итерацию покупки облигаций по настройкам стратегии.
     *
     * @param string $strategy_alias Алиас стратегии
     */
    public function actionAutoBuyBonds(string $strategy_alias): void
    {
        $this->autoBuy($strategy_alias, static::MODE_AUTO_BUY_BONDS, __FUNCTION__);
    }

    /**
     * Итерация покупки акций по заданию из кеша.
     *
     * @param string $strategy_alias Алиас стратегии
     */
    public function actionAutoBuyShares(string $strategy_alias): void
    {
        $this->autoBuy($strategy_alias, static::MODE_AUTO_BUY_SHARES, __FUNCTION__);
    }

    /**
     * Автопарковка денежных средств портфеля в фонд денежных средств
     *
     * @param string $account Алиас или идентификатор аккаунта
     * @param string $type Тип инструмента
     * @param string $ticker Тикер инструмента
     * @param int|null $lots Целевое количество лотов или <code>null</code> для авто вычисления
     * @param float|null $price Объем средств к парковке
     */
    public function actionParkFreeMoney(string $account, string $type, string $ticker, ?int $lots = null, ?float $price = null): void
    {
        static::stdoutStart(__FUNCTION__, static::STRATEGY_MANAGE_LOG_TARGET);

        try {
            $account = TIAccount::create($account);
            $tinkoff_instruments = TIServices::instruments($account->profile);
            $marketdata = TIServices::marketdata($account->profile);

            echo 'Ищем инструмент' . PHP_EOL;

            $target_instrument = match ($type) {
                'etf' => $tinkoff_instruments->etfByTicker($ticker),
                'share' => $tinkoff_instruments->shareByTicker($ticker),
                'bond' => $tinkoff_instruments->bondByTicker($ticker),
                default => throw new Exception('Not supported type'),
            };

            echo 'Найден инструмент: ' . $target_instrument->serializeToJsonString() . PHP_EOL;

            if (!InstrumentsHelper::isReadyToTrade($target_instrument, true, true, true, false)) {
                echo 'Покупка не доступна' . PHP_EOL;

                throw new Exception('Покупка не доступна');
            }

            echo 'Покупка доступна' . PHP_EOL;

            $top_prices = $marketdata->getOrderbookTopPrices($target_instrument);

            $top_ask_price = $top_prices['ask'] ?? null;
            $top_bid_price = $top_prices['bid'] ?? null;

            if (!$top_ask_price) {
                echo 'Стакан пуст или биржа закрыта' . PHP_EOL;

                throw new Exception('Стакан пуст или биржа закрыта');
            }

            $current_buy_price = $top_ask_price;

            if ($price === null) {
                $current_buy_price_decimal = QuotationHelper::toCurrency($current_buy_price, $target_instrument);

                echo 'Целевая цена из стакана: ' . $current_buy_price_decimal . PHP_EOL;
            } else {
                $current_buy_price_decimal = $price;

                if (!QuotationHelper::isPriceValid($current_buy_price_decimal, $target_instrument)) {
                    echo 'Цена ' . $price . ' для инструмента не валидна, не подходящий шаг цены' . PHP_EOL;

                    static::stdoutEnd(static::STRATEGY_MANAGE_LOG_TARGET);

                    return;
                }

                echo 'Целевая цена: ' . $current_buy_price_decimal . PHP_EOL;
            }

            /** @var Quotation $current_buy_price */
            $current_buy_price = QuotationHelper::toQuotation($current_buy_price_decimal);

            echo 'Сконвертированная цена: ' . $current_buy_price->serializeToJsonString() . PHP_EOL;

            $portfolio_currency = $this->portfolioMoney($account->accountId)[$target_instrument->getCurrency()] ?? null;
            $currency_decimal = $portfolio_currency ? $portfolio_currency['available']->asDecimal() : 0;

            echo 'Свободно средств на счете: ' . $currency_decimal . PHP_EOL;

            $commission = static::COMMISSION;

            $can_buy_lots = (int) floor(($currency_decimal / ($current_buy_price_decimal * (1 + $commission))) / $target_instrument->getLot());
            $can_buy_lots = max(0, $can_buy_lots - (int) ceil(($can_buy_lots / (100 * $current_buy_price_decimal))));

            $can_buy_lots = min($lots ?? $can_buy_lots, $can_buy_lots);

            echo 'Вычислено к покупке ' . $can_buy_lots . ' лотов' . PHP_EOL;

            $commission_estimate = (int) floor($can_buy_lots * $current_buy_price_decimal * $commission * 100);

            echo '$commission_estimate = ' . $commission_estimate . PHP_EOL;

            if ($commission_estimate <= 1) {
                $commission_correction = 1.5;

                $optimal_buy_lots = (int) floor($commission_correction / ($current_buy_price_decimal * $commission * 100));

                echo '$commission_correction = ' . $commission_correction . PHP_EOL;
                echo '$optimal_buy_lots = ' . $optimal_buy_lots . PHP_EOL;
            } else {
                $commission_correction = (float) $commission_estimate + 0.5;
                $optimal_buy_lots = (int) floor($commission_correction / ($current_buy_price_decimal * $commission * 100));

                echo '$commission_correction = ' . $commission_correction . PHP_EOL;
                echo '$optimal_buy_lots = ' . $optimal_buy_lots . PHP_EOL;

                if ($optimal_buy_lots > $can_buy_lots) {
                    $commission_correction = (float) $commission_estimate - 0.5;
                    $optimal_buy_lots = (int) floor($commission_correction / ($current_buy_price_decimal * $commission * 100));

                    echo '$commission_correction = ' . $commission_correction . PHP_EOL;
                    echo '$optimal_buy_lots = ' . $optimal_buy_lots . PHP_EOL;
                }
            }

            echo 'Оптимально по комиссии к покупке ' . $optimal_buy_lots . ' лотов' . PHP_EOL;

            if (($optimal_buy_lots > 0) && ($can_buy_lots >= $optimal_buy_lots)) {
                $order_id = static::placeBuyOrder($account, $target_instrument, $optimal_buy_lots, $current_buy_price);

                if (!$order_id) {
                    echo 'Ошибка отправки торговой заявки' . PHP_EOL;

                    throw new Exception('Ошибка отправки торговой заявки');
                }

                echo 'Заявка с идентификатором ' . $order_id . ' отправлена' . PHP_EOL;
            }
        } catch (Throwable $e) {
            echo 'Ошибка: ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL;

            Log::error('Error on action ' . __FUNCTION__ . ': ' . $e->getMessage() . $e->getTraceAsString(), static::STRATEGY_MANAGE_LOG_TARGET);
        }

        static::stdoutEnd(static::STRATEGY_MANAGE_LOG_TARGET);
    }

    /**
     * Метод инициирует расчет баланса акций/облигаций портфеля и выбранной стратегии
     *
     *  Метод выводит данные в STDOUT и сохраняет лимит акций в кеш (если он больше минимально установленного лимита)
     *
     * @param string $strategy_alias Алиас стратегии
     * @param bool $notify Отправлять уведомление в телеграм
     */
    public function actionBalanceState(string $strategy_alias, bool $notify = false): void
    {
        $all_manage_strategies = Yii::$app->params['strategies']['manage'] ?? [];
        $selected_strategy = $all_manage_strategies[$strategy_alias] ?? [];
        $min_shares_money_limit = $selected_strategy['shares_money_limit'] ?? 0;

        try {
            $account = $selected_strategy['account'] ?? null;
            $account = TIAccount::create($account);

            list($portfolios_data, $total_data, $statistic, $balance_shares_percentage, $optimal_limit_for_shares) = $this->calculateBalanceState($strategy_alias);

            $message = 'Оценка содержимого портфелей в соответствии со стратегией: ' . PHP_EOL . PHP_EOL;

            if (!$portfolios_data) {
                echo 'Данные по указанной стратегии отсутствуют';

                return;
            }

            $template = "%-10s";
            $columns = ['Instrument'];
            $line = ['=========='];

            foreach ($portfolios_data as $account_alias => $data) {
                $template .= " | %10s";

                $columns[] = $account_alias;
                $line[] = '==========';
            }

            $template .= " | %10s | %10s";
            $columns[] = 'Total';
            $columns[] = 'Percentage';
            $line[] = '==========';
            $line[] = '==========';

            $message .= mb_sprintf($template, ...$columns) . PHP_EOL;
            $message .= mb_sprintf($template, ...$line) . PHP_EOL;

            foreach (['shares', 'bonds', 'money', 'ETFmoney'] as $type) {
                $columns = [$type];

                foreach ($portfolios_data as $data) {
                    $columns[] = NumbersHelper::printFloat($data[$type], 2, false);
                }

                $columns[] = NumbersHelper::printFloat($total_data[$type], 2, false);
                $columns[] = NumbersHelper::printFloat($statistic[$type], 2, false) . '%';

                $message .= mb_sprintf($template, ...$columns) . PHP_EOL;
            }

            $message .= mb_sprintf($template, ...$line) . PHP_EOL;

            $columns = ['total'];

            foreach ($portfolios_data as $data) {
                $columns[] = NumbersHelper::printFloat($data['total'], 2, false);
            }

            $columns[] = NumbersHelper::printFloat($total_data['total'], 2, false);
            $columns[] = NumbersHelper::printFloat($statistic['total'], 2, false) . '%';

            $message .= mb_sprintf($template, ...$columns) . PHP_EOL . PHP_EOL;

            echo PHP_EOL . $message;

            echo 'Процент выделенный на акции в рамках стратегии управления портфелем: ' . $balance_shares_percentage . '%' . PHP_EOL;
            echo 'Установленный минимальный объем акций для портфеля стратегии: ' . $min_shares_money_limit . ' rub' . PHP_EOL . PHP_EOL;

            echo 'Рассчитанный объема акций для портфеля стратегии: ' .
                NumbersHelper::printFloat($optimal_limit_for_shares, 2, false) . ' rub' . PHP_EOL . PHP_EOL;

            $message .= PHP_EOL . 'Минимальный объем акций: ' . $min_shares_money_limit . ' rub';
            $message .= PHP_EOL . 'Рассчитанный целевой объем акций (' . $balance_shares_percentage . '%): ' . NumbersHelper::printFloat($optimal_limit_for_shares, 2, false) . ' rub';

            if ($balance_shares_percentage && $optimal_limit_for_shares < $total_data['shares']) {
                echo 'В настоящее время акций в портфеле очень много. Необходимо докупить облигаций на сумму: ' .
                    NumbersHelper::printFloat(100 * $total_data['shares'] / $balance_shares_percentage  -  $total_data['total'], 2, false) . ' rub' . PHP_EOL . PHP_EOL;
            }

            if ($notify) {
                TelegramBot::notifyTelegram($account->accountId, '``` ' . static::escapeMarkdown($message) . '```');
            }
        } catch (Throwable $e) {
            echo 'Ошибка: ' . $e->getMessage() . PHP_EOL;

            Log::error('Error on action ' . __FUNCTION__ . ': ' . $e->getMessage(), static::MAIN_LOG_TARGET);
        }
    }

    /**
     * Метод инициирует расчет таблицы соответствия акций портфеля и выбранной стратегии
     *
     * Метод выводит данные в STDOUT и сохраняет стратегию в кеш
     *
     * @param string $strategy_alias Алиас стратегии
     */
    public function actionSharesState(string $strategy_alias): void
    {
        $all_manage_strategies = Yii::$app->params['strategies']['manage'] ?? [];
        $selected_strategy = $all_manage_strategies[$strategy_alias] ?? [];

        $shares_money_limit = max(
            $selected_strategy['shares_money_limit'] ?? 0,
            Yii::$app->cache->get(static::cacheKeyPortfolioSharesLimit($strategy_alias)) ?? 0
        );

        try {
            $account = $selected_strategy['account'] ?? null;
            $account = TIAccount::create($account);

            $portfolio = TIServices::portfolio($account->profile);

            /**
             * @var PortfolioResponse $response - Получаем ответ, содержащий информацию о портфеле
             */
            $response = $portfolio->getPortfolio($account->accountId);

            $shares_price = Price::createFromMoneyValue($response->getTotalAmountShares());
            $bonds_price = Price::createFromMoneyValue($response->getTotalAmountBonds());
            $etf_price = Price::createFromMoneyValue($response->getTotalAmountETF());
            $futures_price = Price::createFromMoneyValue($response->getTotalAmountFutures());
            $currencies = Price::createFromMoneyValue($response->getTotalAmountCurrencies());

            $total_portfolio_volume = $shares_price->asDecimal() + $bonds_price->asDecimal() + $etf_price->asDecimal() + $futures_price->asDecimal() + $currencies->asDecimal();

            echo 'Общая оценка стоимости портфеля: ' . NumbersHelper::printFloat($total_portfolio_volume) . PHP_EOL . PHP_EOL;

            echo 'Акции: ' . $shares_price->asString(2) . ($total_portfolio_volume > 0 ? ' (' . NumbersHelper::printFloat(100 * $shares_price->asDecimal() / $total_portfolio_volume, 2, false) . '%)' : '') . PHP_EOL;
            echo 'Облигации: ' . $bonds_price->asString(2) . ($total_portfolio_volume > 0 ? ' (' . NumbersHelper::printFloat(100 * $bonds_price->asDecimal() / $total_portfolio_volume, 2, false) . '%)' : '') . PHP_EOL;
            echo 'Фонды: ' . $etf_price->asString(2) . ($total_portfolio_volume > 0 ? ' (' . NumbersHelper::printFloat(100 * $etf_price->asDecimal() / $total_portfolio_volume, 2, false) . '%)' : '') . PHP_EOL;
            echo 'Фьючерсы: ' . $futures_price->asString(2) . ($total_portfolio_volume > 0 ? ' (' . NumbersHelper::printFloat(100 * $futures_price->asDecimal() / $total_portfolio_volume, 2, false) . '%)' : '') . PHP_EOL;
            echo 'Деньги: ' . $currencies->asString(2) . ($total_portfolio_volume > 0 ? ' (' . NumbersHelper::printFloat(100 * $currencies->asDecimal() / $total_portfolio_volume, 2, false) . '%)' : '') . PHP_EOL . PHP_EOL;

            $shares_portfolio_volume = $shares_price->asDecimal();
            $bond_portfolio_volume = $bonds_price->asDecimal();

            $main_portfolio_volume = $shares_portfolio_volume + $bonds_price->asDecimal();

            echo 'Соотношение Акций / Облигаций: ' . ($main_portfolio_volume > 0 ? NumbersHelper::printFloat(100 * $shares_portfolio_volume / $main_portfolio_volume) . '% / ' . NumbersHelper::printFloat(100 * $bond_portfolio_volume / $main_portfolio_volume) . '%' : '- / -') . PHP_EOL . PHP_EOL;

            echo PHP_EOL;

            echo 'Анализ акций в портфеле ' . $account->accountId . ' на предмет соответствия стратегии ' . $strategy_alias . PHP_EOL;
            echo 'В рамках стратегии на акции выделен лимит средств: ' . $shares_money_limit . PHP_EOL;
            echo 'В настоящее время акции в портфеле стоят: ' . $shares_price->asString(2) . PHP_EOL;

            $free_strategy_limit = max(0, $shares_money_limit - $shares_price->asDecimal());

            echo ($free_strategy_limit > 0 ? 'Необходимо докупить акции на сумму: ' . NumbersHelper::printFloat($free_strategy_limit) : 'Стоимость акций выше лимита в настоящее время') . PHP_EOL;

            echo PHP_EOL . 'Оценка долей акций в соответствии с заданием стратегии: ' . PHP_EOL . PHP_EOL;

            list ($positions_percentage, $shares_task, $strategy_need_money) = $this->calculateSharesState($strategy_alias);

            printf("%-10s | %-16s | %10s | %10s | %10s | %10s | %10s | %10s | %10s | %10s | %10s | %10s",
                'TICKER',
                'NAME',
                'TAR, %',
                'CUR, %',
                'TAR, COUNT',
                'CUR, COUNT',
                'BUY COUNT',
                'BUY LOTS',
                'INC, PRICE',
                'TAR, PRICE',
                'CUR, PRICE',
                'NEED MONEY'
            );

            echo PHP_EOL;
            printf("===============================================================================================================================================================");

            echo PHP_EOL;

            foreach ($positions_percentage as $ticker => $value) {
                $color = Console::FG_GREEN;

                if ($value['target_lots_to_buy'] > 0) {
                    $color = Console::FG_BLUE;
                } elseif ($value['target_quantity'] === 0) {
                    $color = Console::FG_RED;
                } elseif (($value['target_quantity'] ?? 0) < ($value['current_quantity'] ?? 0)) {
                    $color = Console::FG_CYAN;
                }

                $this->stdout(
                    mb_sprintf("%-10s | %-16s | %10s | %10s | %10s | %10s | %10s | %10s | %10s | %10s | %10s | %10s",
                        $ticker,
                        mb_substr($value['name'], 0, 16),

                        NumbersHelper::printFloat($value['target_percentage'], 2, false) . '%',
                        NumbersHelper::printFloat($value['current_percentage'], 2, false) . '%',

                        NumbersHelper::printFloat($value['target_quantity'], 0, false),
                        NumbersHelper::printFloat($value['current_quantity'], 0, false),

                        NumbersHelper::printFloat($value['target_quantity_to_buy'], 0, false),
                        NumbersHelper::printFloat($value['target_lots_to_buy'], 0, false),

                        NumbersHelper::printFloat($value['current_lot_size'] * $value['current_price'], 2, false),

                        NumbersHelper::printFloat($value['target_position_price'], 2, false),
                        NumbersHelper::printFloat($value['current_position_price'], 2, false),

                        NumbersHelper::printFloat($value['position_need_money'], 2, false),
                    ),
                    $color
                );

                echo PHP_EOL;
            }

            printf("===============================================================================================================================================================" . PHP_EOL);

            echo mb_sprintf("%-10s   %-16s   %10s   %10s   %10s   %10s   %10s   %10s   %10s   %10s   %10s | %10s",
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                'Нужно:',
                NumbersHelper::printFloat($strategy_need_money, 2, false)
            );

            echo PHP_EOL;
        } catch (Throwable $e) {
            echo 'Ошибка: ' . $e->getMessage() . PHP_EOL;

            Log::error('Error on action ' . __FUNCTION__ . ': ' . $e->getMessage(), static::MAIN_LOG_TARGET);
        }
    }

    /**
     * Метод инициирует расчет таблицы соответствия облигаций портфеля и выбранной стратегии
     *
     * Метод выводит данные в STDOUT
     *
     * @param string $strategy_alias Алиас стратегии
     */
    public function actionBondsState(string $strategy_alias): void
    {
        $all_manage_strategies = Yii::$app->params['strategies']['manage'] ?? [];
        $selected_strategy = $all_manage_strategies[$strategy_alias] ?? [];

        try {
            $account = $selected_strategy['account'] ?? null;
            $account = TIAccount::create($account);

            $portfolio = TIServices::portfolio($account->profile);

            /**
             * @var PortfolioResponse $response - Получаем ответ, содержащий информацию о портфеле
             */
            $response = $portfolio->getPortfolio($account->accountId);

            $shares_price = Price::createFromMoneyValue($response->getTotalAmountShares());
            $bonds_price = Price::createFromMoneyValue($response->getTotalAmountBonds());
            $etf_price = Price::createFromMoneyValue($response->getTotalAmountETF());
            $futures_price = Price::createFromMoneyValue($response->getTotalAmountFutures());
            $currencies = Price::createFromMoneyValue($response->getTotalAmountCurrencies());

            $total_portfolio_volume = $shares_price->asDecimal() + $bonds_price->asDecimal() + $etf_price->asDecimal() + $futures_price->asDecimal() + $currencies->asDecimal();

            echo 'Общая оценка стоимости портфеля: ' . NumbersHelper::printFloat($total_portfolio_volume) . PHP_EOL . PHP_EOL;

            echo 'Акции: ' . $shares_price->asString(2) . ($total_portfolio_volume > 0 ? ' (' . NumbersHelper::printFloat(100 * $shares_price->asDecimal() / $total_portfolio_volume, 2, false) . '%)' : '') . PHP_EOL;
            echo 'Облигации: ' . $bonds_price->asString(2) . ($total_portfolio_volume > 0 ? ' (' . NumbersHelper::printFloat(100 * $bonds_price->asDecimal() / $total_portfolio_volume, 2, false) . '%)' : '') . PHP_EOL;
            echo 'Фонды: ' . $etf_price->asString(2) . ($total_portfolio_volume > 0 ? ' (' . NumbersHelper::printFloat(100 * $etf_price->asDecimal() / $total_portfolio_volume, 2, false) . '%)' : '') . PHP_EOL;
            echo 'Фьючерсы: ' . $futures_price->asString(2) . ($total_portfolio_volume > 0 ? ' (' . NumbersHelper::printFloat(100 * $futures_price->asDecimal() / $total_portfolio_volume, 2, false) . '%)' : '') . PHP_EOL;
            echo 'Деньги: ' . $currencies->asString(2) . ($total_portfolio_volume > 0 ? ' (' . NumbersHelper::printFloat(100 * $currencies->asDecimal() / $total_portfolio_volume, 2, false) . '%)' : '') . PHP_EOL . PHP_EOL;

            $shares_portfolio_volume = $shares_price->asDecimal();
            $bond_portfolio_volume = $bonds_price->asDecimal();

            $main_portfolio_volume = $shares_portfolio_volume + $bonds_price->asDecimal();

            echo 'Соотношение Акций / Облигаций: ' . ($main_portfolio_volume > 0 ? NumbersHelper::printFloat(100 * $shares_portfolio_volume / $main_portfolio_volume) . '% / ' . NumbersHelper::printFloat(100 * $bond_portfolio_volume / $main_portfolio_volume) . '%' : '- / -') . PHP_EOL . PHP_EOL;

            echo 'Анализ облигаций в портфеле ' . $account->accountId . ' на предмет соответствия стратегии ' . $strategy_alias . PHP_EOL;

            echo PHP_EOL . 'Оценка выполнения задания стратегии: ' . PHP_EOL . PHP_EOL;

            list ($positions_quantity, $bonds_task, $strategy_need_money) = $this->calculateBondsState($strategy_alias);

            printf("%-16s | %-16s | %10s | %10s | %10s | %10s | %10s | %10s | %10s",
                'TICKER',
                'NAME',
                'TAR, COUNT',
                'CUR, COUNT',
                'BUY COUNT',
                'INC, PRICE',
                'TAR, PRICE',
                'CUR, PRICE',
                'NEED MONEY'
            );

            echo PHP_EOL;
            printf("==============================================================================================================================");

            echo PHP_EOL;

            foreach ($positions_quantity as $ticker => $value) {
                $color = Console::FG_GREEN;

                if ($value['target_quantity_to_buy'] > 0) {
                    $color = Console::FG_BLUE;
                } elseif ($value['target_quantity'] === 0) {
                    $color = Console::FG_RED;
                } elseif (($value['target_quantity'] ?? 0) < ($value['current_quantity'] ?? 0)) {
                    $color = Console::FG_CYAN;
                }

                $this->stdout(
                    mb_sprintf("%-16s | %-16s | %10s | %10s | %10s | %10s | %10s | %10s | %10s",
                        $ticker,
                        mb_substr($value['name'], 0, 16),

                        NumbersHelper::printFloat($value['target_quantity'], 0, false),
                        NumbersHelper::printFloat($value['current_quantity'], 0, false),

                        NumbersHelper::printFloat($value['target_quantity_to_buy'], 0, false),

                        NumbersHelper::printFloat($value['current_price'], 2, false),
                        NumbersHelper::printFloat($value['target_position_price'], 2, false),
                        NumbersHelper::printFloat($value['current_position_price'], 2, false),

                        NumbersHelper::printFloat($value['position_need_money'], 2, false),
                    ),
                    $color
                );

                echo PHP_EOL;
            }

            printf("==============================================================================================================================" . PHP_EOL);

            echo mb_sprintf("%-16s   %-16s   %10s   %10s   %10s   %10s   %10s   %10s | %10s",
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                'Нужно:',
                NumbersHelper::printFloat($strategy_need_money, 2, false)
            );

            echo PHP_EOL;
        } catch (Throwable $e) {
            echo 'Ошибка: ' . $e->getMessage() . PHP_EOL;

            Log::error('Error on action ' . __FUNCTION__ . ': ' . $e->getMessage(), static::MAIN_LOG_TARGET);
        }
    }

    /**
     * Метод расчета соответствия баланса портфелей и задания стратегии
     *
     * @param string $strategy_alias Алиас стратегии
     *
     * @return array Массив вида <code>[(array) $portfolios_data, (array) $total_data, (array) $statistic, (float) $balance_shares_percentage, (float) $optimal_limit_for_shares];</code>
     */
    public static function calculateBalanceState(string $strategy_alias): array
    {
        $all_manage_strategies = Yii::$app->params['strategies']['manage'] ?? [];
        $selected_strategy = $all_manage_strategies[$strategy_alias] ?? [];

        $balance_control_accounts = $selected_strategy['balance_control_accounts'] ?? [];
        $balance_shares_percentage = $selected_strategy['balance_shares_percentage'] ?? 0;

        $target_account_alias = $selected_strategy['account'] ?? null;

        $parking_money_etf = $selected_strategy['parking_money_etf'] ?? null;

        $total_data = [
            'shares' => 0,
            'bonds' => 0,
            'money' => 0,
            'ETFmoney' => 0,
            'total' => 0,
        ];

        $portfolios_data = [];

        $optimal_limit_for_shares = 0;

        try {
            foreach ($balance_control_accounts as $account_alias) {
                $account = TIAccount::create($account_alias);
                $portfolio = TIServices::portfolio($account->profile);

                /**
                 * @var PortfolioResponse $response - Получаем ответ, содержащий информацию о портфеле
                 */
                $response = $portfolio->getPortfolio($account->accountId);

                $shares = Price::createFromMoneyValue($response->getTotalAmountShares())->asDecimal();
                $bonds = Price::createFromMoneyValue($response->getTotalAmountBonds())->asDecimal();
                $money = Price::createFromMoneyValue($response->getTotalAmountCurrencies())->asDecimal();

                $money_etf = 0;

                if ($parking_money_etf) {
                    $portfolio_money_etf = static::portfolioMoneyETF($account->accountId, static::tickersInstruments($account->profile, 'etf', [$parking_money_etf]));

                    foreach ($portfolio_money_etf as $money_etf_data) {
                        $money_etf += $money_etf_data['price'] ?? 0;
                    }
                }

                $portfolio_total = $shares + $bonds + $money + $money_etf;

                $portfolios_data[$account_alias] = [
                    'shares' => $shares,
                    'bonds' => $bonds,
                    'money' => $money,
                    'ETFmoney' => $money_etf,
                    'total' => $portfolio_total,
                ];

                $total_data['shares'] += $shares;
                $total_data['bonds'] += $bonds;
                $total_data['money'] += $money;
                $total_data['ETFmoney'] += $money_etf;
                $total_data['total'] += $portfolio_total;

                if ($account_alias !== $target_account_alias) {
                    $optimal_limit_for_shares -= $shares;
                }
            }

            $total_money = $total_data['total'] ?? 0;

            foreach ($total_data as $key => $value) {
                $statistic[$key] = $total_money > 0 ? 100 * $value / $total_money : 0;
            }

            $optimal_limit_for_shares += $total_money * $balance_shares_percentage / 100;

            if ($balance_shares_percentage) {
                if ($optimal_limit_for_shares >= ($portfolios_data[$target_account_alias]['shares'] ?? 0)) {
                    Yii::$app->cache->set(static::cacheKeyPortfolioSharesLimit($strategy_alias), $optimal_limit_for_shares, 20 * 60 * 60);
                } else {
                    Yii::$app->cache->set(static::cacheKeyPortfolioSharesLimit($strategy_alias), $selected_strategy['shares_money_limit'] ?? $optimal_limit_for_shares, 20 * 60 * 60);
                }
            }
        } catch (Throwable $e) {
            echo 'Ошибка: ' . $e->getMessage() . $e->getTraceAsString() . PHP_EOL;

            Log::error('Error on action ' . __FUNCTION__ . ': ' . $e->getMessage(), static::MAIN_LOG_TARGET);
        }

        return [$portfolios_data, $total_data, $statistic ?? [], $balance_shares_percentage, $optimal_limit_for_shares];
    }

    /**
     * Запускает итерацию покупки с блокировкой по брокерскому счёту.
     *
     * @param string $strategy_alias Алиас стратегии
     * @param string $mode Ветка стратегии
     * @param string $action Имя консольной команды для журнала
     */
    protected function autoBuy(string $strategy_alias, string $mode, string $action): void
    {
        static::stdoutStart($action, static::STRATEGY_MANAGE_LOG_TARGET);

        try {
            [$economy_buy, $force_buy] = static::strategyWorkType();

            if (!$economy_buy && !$force_buy) {
                echo 'Sleep period' . PHP_EOL;

                return;
            }

            $strategy = Yii::$app->params['strategies']['manage'][$strategy_alias] ?? [];
            $is_bond = $mode === static::MODE_AUTO_BUY_BONDS;
            $buy_settings = $is_bond
                ? ($strategy['bonds'] ?? [])
                : Yii::$app->cache->get(static::cacheKeyStrategySharesTask($strategy_alias));

            if (!$buy_settings) {
                echo 'No ' . $mode . ' tasks' . PHP_EOL;

                return;
            }

            if (empty($strategy['account'])) {
                echo 'Account is empty' . PHP_EOL;

                return;
            }

            $account = TIAccount::create($strategy['account']);
            $lock_name = 'rebalance-buy:' . $account->accountId;
            $mutex = new Mutex(['expire' => static::BUY_ITERATION_LOCK_SECONDS]);

            if (!$mutex->acquire($lock_name)) {
                echo 'Another buy iteration is running for this account' . PHP_EOL;

                return;
            }

            try {
                $this->processBuyIteration(
                    $account,
                    $strategy_alias,
                    $mode,
                    $is_bond ? 'bond' : 'share',
                    $buy_settings,
                    $strategy['parking_money_etf'] ?? null
                );
            } finally {
                $mutex->release($lock_name);
            }
        } catch (Throwable $e) {
            echo 'Ошибка: ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL;
            Log::error('Error on action ' . $action . ': ' . $e->getMessage() . $e->getTraceAsString(), static::STRATEGY_MANAGE_LOG_TARGET);
        } finally {
            static::stdoutEnd(static::STRATEGY_MANAGE_LOG_TARGET);
        }
    }

    /**
     * Подбирает одну покупку и при необходимости последовательно освобождает средства.
     *
     * @param TIAccount $account Брокерский счёт стратегии
     * @param string $strategy_alias Алиас стратегии
     * @param string $mode Ветка стратегии
     * @param string $type Тип инструмента, <code>bond</code> или <code>share</code>
     * @param array<string, int> $buy_settings Целевое количество бумаг по тикерам
     * @param string|null $parking_ticker Тикер денежного фонда
     *
     * @throws Throwable
     */
    protected function processBuyIteration(
        TIAccount $account,
        string $strategy_alias,
        string $mode,
        string $type,
        array $buy_settings,
        ?string $parking_ticker
    ): void
    {
        $active_orders = static::getActiveOrders($account);
        $orders_to_cancel = static::syncBuyOrderRegistry($account, $strategy_alias, $active_orders);

        $base_tasks = static::prepareTaskInstruments($account, $type, $buy_settings);

        if (!$base_tasks) {
            echo 'Tasks list is empty' . PHP_EOL;

            return;
        }

        $available_tasks = static::tasksWithoutActiveOrders($base_tasks, $active_orders);
        $money_etf = $parking_ticker
            ? TIServices::instruments($account->profile)->etfByTicker($parking_ticker)
            : null;
        $repricing_attempted = false;

        while (true) {
            [$economy_buy, $force_buy] = static::strategyWorkType();

            if (!$economy_buy && !$force_buy) {
                echo 'Sleep period' . PHP_EOL;

                return;
            }

            if ($repricing_attempted && !$force_buy) {
                return;
            }

            $can_reprice = $force_buy && !$repricing_attempted && $orders_to_cancel;

            if (!$available_tasks && !$can_reprice) {
                echo 'Tasks already have active orders' . PHP_EOL;

                return;
            }

            [$cash, , $etf_price, $etf_quantity] = static::portfolioMoneyTotal($account->accountId, 'rub', $money_etf);
            $tasks = static::remainingBuyTasks($account, $type, $can_reprice ? $base_tasks : $available_tasks);
            [$purchase, $needs_money] = static::findPurchase(
                $account,
                array_intersect_key($tasks, $available_tasks),
                $economy_buy,
                $cash,
                $money_etf,
                $etf_price,
                $etf_quantity
            );

            if ($purchase) {
                $this->submitStrategyPurchase($account, $strategy_alias, $mode, $type, $purchase, $money_etf);

                return;
            }

            if ($can_reprice) {
                $replacement = static::findOrderToReprice(
                    $account,
                    array_diff_key($tasks, $available_tasks),
                    $active_orders,
                    $orders_to_cancel,
                    $cash,
                    $money_etf,
                    $etf_price,
                    $etf_quantity
                );

                if ($replacement) {
                    $this->cancelBuyOrder($account, $replacement['order']);

                    $active_orders = static::getActiveOrders($account);
                    static::syncBuyOrderRegistry($account, $strategy_alias, $active_orders);

                    $ticker = $replacement['ticker'];
                    $available_tasks = static::tasksWithoutActiveOrders([$ticker => $base_tasks[$ticker]], $active_orders);
                    $repricing_attempted = true;
                    $orders_to_cancel = [];

                    continue;
                }
            }

            if (!$needs_money) {
                break;
            }

            $oldest_order = array_shift($orders_to_cancel);

            if (!$oldest_order) {
                break;
            }

            $this->cancelBuyOrder($account, $oldest_order);
        }

        echo 'Nothing to buy after prepare' . PHP_EOL;
    }

    /**
     * Выставляет рассчитанную покупку и регистрирует принятую брокером заявку.
     *
     * @param TIAccount $account Брокерский счёт стратегии
     * @param string $strategy_alias Алиас стратегии
     * @param string $mode Ветка стратегии
     * @param string $type Тип инструмента, <code>bond</code> или <code>share</code>
     * @param array{instrument: Bond|Share, limit: int, price: Quotation, lots: int, etf_lots: int} $purchase Параметры покупки с ценой в валюте расчётов
     * @param Etf|null $money_etf Денежный фонд для пополнения свободных средств
     *
     * @throws Throwable
     */
    protected function submitStrategyPurchase(
        TIAccount $account,
        string $strategy_alias,
        string $mode,
        string $type,
        array $purchase,
        ?Etf $money_etf
    ): void
    {
        $instrument = $purchase['instrument'];
        $lots = $purchase['lots'];
        $price = $purchase['price'];

        if ($money_etf && $purchase['etf_lots'] > 0) {
            $this->sellTaskLogic($account->accountId, 'etf', $money_etf->getTicker(), $purchase['etf_lots']);
            $this->waitForOrderSettlement();

            [$economy_buy, $force_buy] = static::strategyWorkType();

            if (!$economy_buy && !$force_buy) {
                return;
            }

            [$cash] = static::portfolioMoneyTotal($account->accountId);
            $tasks = static::remainingBuyTasks($account, $type, [
                $instrument->getTicker() => ['instrument' => $instrument, 'limit' => $purchase['limit']],
            ]);
            [$updated_purchase] = static::findPurchase($account, $tasks, $economy_buy, $cash, null, 0, 0);

            if (!$updated_purchase) {
                echo 'Purchase skipped after refreshing cash and quotes' . PHP_EOL;

                return;
            }

            $lots = min($lots, $updated_purchase['lots']);
            $price = $updated_purchase['price'];
        }

        $response = static::postBuyOrder($account, $instrument, $lots, $price);
        $order_id = $response?->getOrderId();

        if (!$order_id || !in_array($response->getExecutionReportStatus(), [
            OrderExecutionReportStatus::EXECUTION_REPORT_STATUS_NEW,
            OrderExecutionReportStatus::EXECUTION_REPORT_STATUS_PARTIALLYFILL,
            OrderExecutionReportStatus::EXECUTION_REPORT_STATUS_FILL,
        ], true)) {
            throw new Exception('Buy order was not accepted');
        }

        static::rememberBuyOrder($account, $strategy_alias, $mode, $type, $instrument, $lots, $order_id);

        $instrument_name = $type === 'bond' ? 'облигации' : 'акции';

        echo 'Заявка с идентификатором ' . $order_id . ' отправлена' . PHP_EOL;

        TelegramBot::notifyTelegram(
            $account->accountId,
            'Инициирована покупка ' . $instrument_name . ' [[' . $instrument->getTicker() . ']] '
                . static::escapeMarkdown($instrument->getName()) . ' по цене ' . QuotationHelper::toDecimal($price)
        );

        if ($mode === static::MODE_AUTO_BUY_SHARES) {
            static::setForceRecalculateSharesTaskFlag($strategy_alias);
        }
    }

    /**
     * Отменяет заявку из реестра и выдерживает паузу перед проверкой средств.
     *
     * @param TIAccount $account Брокерский счёт стратегии
     * @param array $order Запись о заявке из реестра
     *
     * @throws Exception
     */
    protected function cancelBuyOrder(TIAccount $account, array $order): void
    {
        $client = TIServices::apiClient($account->profile)->ordersServiceClient;
        $request = (new CancelOrderRequest())
            ->setAccountId($account->accountId)
            ->setOrderId($order['order_id'])
        ;

        echo 'Cancel order: ' . $order['figi'] . ' (' . $order['order_id'] . ')' . PHP_EOL;

        [, $status] = $client->CancelOrder($request)->wait();
        static::processRequestStatus($status, true);

        $this->waitForOrderSettlement();
    }

    /**
     * Даёт брокеру время на обновление доступных средств после отмены или продажи.
     */
    protected function waitForOrderSettlement(): void
    {
        sleep(static::ORDER_SETTLEMENT_WAIT_SECONDS);
    }

    /**
     * Метод расчета соответствия акций портфеля и задания стратегии
     *
     * @param string $strategy_alias Алиас стратегии
     *
     * @return array Массив вида <code>[(array) $positions_percentage, (array) $shares_task, (float) $strategy_need_money];</code>
     */
    protected function calculateSharesState(string $strategy_alias): array
    {
        $all_manage_strategies = Yii::$app->params['strategies']['manage'] ?? [];
        $selected_strategy = $all_manage_strategies[$strategy_alias] ?? [];
        $strategy_weights = $selected_strategy['shares'] ?? [];

        $shares_money_limit = max(
            $selected_strategy['shares_money_limit'] ?? 0,
            Yii::$app->cache->get(static::cacheKeyPortfolioSharesLimit($strategy_alias)) ?? 0
        );

        $positions_percentage = [];
        $shares_task = [];
        $strategy_need_money = 0;

        try {
            $account = $selected_strategy['account'] ?? null;
            $account = TIAccount::create($account);

            $portfolio = TIServices::portfolio($account->profile);
            $instruments = TIServices::instruments($account->profile);
            $marketdata = TIServices::marketdata($account->profile);

            /**
             * @var PortfolioResponse $response - Получаем ответ, содержащий информацию о портфеле
             */
            $response = $portfolio->getPortfolio($account->accountId);

            $shares_price = Price::createFromMoneyValue($response->getTotalAmountShares());

            $shares_portfolio_volume = $shares_price->asDecimal();
            $positions = ArrayHelper::repeatedFieldToArray($response->getPositions());

            /** @var PortfolioPosition $position */
            foreach ($positions as $position) {
                if ($position->getInstrumentType() === 'share') {
                    $instrument = $instruments->shareByFigi($position->getFigi());

                    $current_price = Price::createFromMoneyValue($position->getCurrentPrice());
                    $current_quantity = Quantity::createFromQuotation($position->getQuantity());

                    $current_position_price = $current_price->asDecimal() * $current_quantity->asDecimal();
                    $current_percentage = $shares_money_limit > 0 ? 100 * $current_position_price / $shares_money_limit : -1;

                    $target_percentage = $strategy_weights[$position->getTicker()] ?? 0;
                    $target_position_price = $shares_money_limit * $target_percentage / 100;

                    $target_quantity = $current_price->asDecimal() > 0 ? (int) floor($target_position_price / $current_price->asDecimal()) : 0;
                    $target_quantity_to_buy = (int) max($target_quantity - $current_quantity->asDecimal(), 0);
                    $target_lots_to_buy = $target_quantity_to_buy;

                    if ($instrument_lot_size = $instrument->getLot()) {
                        $target_quantity = (int) ((floor($target_quantity / $instrument_lot_size)) * $instrument_lot_size);
                        $target_quantity_to_buy = (int) max($target_quantity - $current_quantity->asDecimal(), 0);
                        $target_lots_to_buy = (int) ($target_quantity_to_buy / $instrument_lot_size);
                    }

                    $position_need_money = $target_quantity_to_buy * $current_price->asDecimal();
                    $strategy_need_money += $position_need_money;

                    $positions_percentage[$position->getTicker()] = [
                        'name' => $instrument->getName(),

                        'current_price' => $current_price->asDecimal(),
                        'current_lot_size' => $instrument_lot_size,

                        'target_percentage' => $target_percentage,
                        'current_percentage' => $current_percentage,

                        'target_quantity' => $target_quantity,
                        'current_quantity' => $current_quantity->asDecimal(),

                        'target_quantity_to_buy' => $target_quantity_to_buy,
                        'target_lots_to_buy' => $target_lots_to_buy,

                        'target_position_price' => $target_position_price,
                        'current_position_price' => $current_position_price,

                        'position_need_money' => $position_need_money,
                    ];

                    unset($strategy_weights[$position->getTicker()]);
                }
            }

            uasort($positions_percentage, function ($a, $b) {
                return $b['target_percentage'] <=> $a['target_percentage'];
            });

            arsort($strategy_weights);

            foreach ($strategy_weights as $ticker => $weight) {
                $instrument = $instruments->shareByTicker($ticker);
                $top_prices = $marketdata->getOrderbookTopPrices($instrument);

                $current_price = $top_prices['ask'] ?? null;
                $current_price = $current_price ? Price::createFromQuotation($current_price) : null;

                $target_percentage = $weight;
                $target_position_price = $shares_money_limit * $target_percentage / 100;

                $target_quantity = $current_price && $current_price->asDecimal() > 0 ? $target_position_price / $current_price->asDecimal() : 0;
                $target_quantity_to_buy = (int) $target_quantity;
                $target_lots_to_buy = $target_quantity_to_buy;

                if ($instrument_lot_size = $instrument->getLot()) {
                    $target_quantity = (int) ((floor($target_quantity / $instrument_lot_size)) * $instrument_lot_size);
                    $target_quantity_to_buy = (int) max($target_quantity, 0);
                    $target_lots_to_buy = (int) ($target_quantity_to_buy / $instrument_lot_size);
                }

                $position_need_money = $current_price ? $target_quantity_to_buy * $current_price->asDecimal() : 0;
                $strategy_need_money += $position_need_money;

                $positions_percentage[$instrument->getTicker()] = [
                    'name' => $instrument->getName(),

                    'current_price' => $current_price ? $current_price->asDecimal() : 0,
                    'current_lot_size' => $instrument_lot_size,

                    'target_percentage' => $target_percentage,
                    'current_percentage' => 0,

                    'target_quantity' => $target_quantity,
                    'current_quantity' => 0,

                    'target_quantity_to_buy' => $target_quantity_to_buy,
                    'target_lots_to_buy' => $target_lots_to_buy,

                    'target_position_price' => $target_position_price,
                    'current_position_price' => 0,

                    'position_need_money' => $position_need_money,
                ];
            }

            $position_percentage_for_tasks = $positions_percentage;

            uasort($position_percentage_for_tasks, function ($a, $b) {
                return ($b['target_percentage'] - $b['current_percentage']) <=> ($a['target_percentage'] - $a['current_percentage']);
            });

            $shares_task = [];

            foreach ($position_percentage_for_tasks as $ticker => $value) {
                if (($value['target_lots_to_buy'] ?? 0) > 0) {
                    $shares_task[$ticker] = $value['target_quantity'];
                }
            }

            if ($shares_task) {
                if (count($shares_task) > 6) {
                    $shares_task = array_slice($shares_task, 0, 5, true);
                }

                echo 'Сформировано и подготовлено задание на покупку акций: ' . PHP_EOL . PHP_EOL;

                printf("%-10s | %10s",
                    'TICKER', 'TARGET'
                );

                echo PHP_EOL;

                printf("=======================" . PHP_EOL);

                foreach ($shares_task as $ticker => $target) {
                    $this->stdout(
                        mb_sprintf("%-10s | %10s",
                            $ticker,
                            $target
                        ),
                        Console::FG_CYAN
                    );

                    echo PHP_EOL;
                }
                printf("=======================" . PHP_EOL . PHP_EOL);
            } else {
                echo 'Активных подготовленных заданий на покупку акций пока нет' . PHP_EOL . PHP_EOL;
            }

            Yii::$app->cache->set(static::cacheKeyStrategySharesTask($strategy_alias), $shares_task, 20 * 60 * 60);
            Yii::$app->cache->set(static::cacheKeyStrategySharesPercentage($strategy_alias), $positions_percentage, 20 * 60 * 60);
        } catch (Throwable $e) {
            echo 'Ошибка: ' . $e->getMessage() . PHP_EOL;

            Log::error('Error on action ' . __FUNCTION__ . ': ' . $e->getMessage(), static::MAIN_LOG_TARGET);
        }

        return [$positions_percentage, $shares_task, $strategy_need_money];
    }

    /**
     * Метод расчета соответствия облигаций портфеля и задания стратегии
     *
     * @param string $strategy_alias Алиас стратегии
     *
     * @return array Массив вида <code>[(array) $positions_percentage, (array) $shares_task, (float) $strategy_need_money];</code>
     */
    protected function calculateBondsState(string $strategy_alias): array
    {
        $all_manage_strategies = Yii::$app->params['strategies']['manage'] ?? [];
        $selected_strategy = $all_manage_strategies[$strategy_alias] ?? [];
        $strategy_quantity = $selected_strategy['bonds'] ?? [];

        $positions_quantity = [];
        $bonds_task = [];
        $strategy_need_money = 0;

        try {
            $account = $selected_strategy['account'] ?? null;
            $account = TIAccount::create($account);

            $portfolio = TIServices::portfolio($account->profile);
            $instruments = TIServices::instruments($account->profile);
            $marketdata = TIServices::marketdata($account->profile);

            /**
             * @var PortfolioResponse $response - Получаем ответ, содержащий информацию о портфеле
             */
            $response = $portfolio->getPortfolio($account->accountId);

            $positions = ArrayHelper::repeatedFieldToArray($response->getPositions());

            /** @var PortfolioPosition $position */
            foreach ($positions as $position) {
                if ($position->getInstrumentType() === 'bond') {
                    if (!array_key_exists($position->getTicker(), $strategy_quantity)) {
                        continue;
                    }

                    $instrument = $instruments->bondByFigi($position->getFigi());

                    $current_price = Price::createFromMoneyValue($position->getCurrentPrice());

                    $current_quantity = Quantity::createFromQuotation($position->getQuantity());
                    $target_quantity = $strategy_quantity[$position->getTicker()] ?? 0;

                    $current_position_price = $current_price->asDecimal() * $current_quantity->asDecimal();
                    $target_position_price = $current_price->asDecimal() * $target_quantity;

                    $target_quantity_to_buy = (int) max($target_quantity - $current_quantity->asDecimal(), 0);

                    $position_need_money = $target_quantity_to_buy * $current_price->asDecimal();
                    $strategy_need_money += $position_need_money;

                    $positions_quantity[$position->getTicker()] = [
                        'name' => $instrument->getName(),

                        'current_price' => $current_price->asDecimal(),

                        'target_quantity' => $target_quantity,
                        'current_quantity' => $current_quantity->asDecimal(),

                        'target_quantity_to_buy' => $target_quantity_to_buy,

                        'target_position_price' => $target_position_price,
                        'current_position_price' => $current_position_price,

                        'position_need_money' => $position_need_money,
                    ];

                    unset($strategy_quantity[$position->getTicker()]);
                }
            }

            uasort($positions_quantity, function ($a, $b) {
                return $b['current_position_price'] <=> $a['current_position_price'];
            });

            arsort($strategy_quantity);

            foreach ($strategy_quantity as $ticker => $quantity) {
                $instrument = $instruments->bondByTicker($ticker);
                $top_prices = $marketdata->getOrderbookTopPrices($instrument);

                $current_price = $top_prices['ask'] ?? null;
                $current_price = $current_price ? QuotationHelper::toCurrency($current_price, $instrument) : null;

                $target_quantity = $quantity;
                $target_quantity_to_buy = (int) $target_quantity;

                $target_position_price = $position_need_money = $current_price ? $target_quantity_to_buy * $current_price : 0;
                $strategy_need_money += $position_need_money;

                $positions_quantity[$instrument->getTicker()] = [
                    'name' => $instrument->getName(),

                    'current_price' => $current_price ?: 0,

                    'target_quantity' => $target_quantity,
                    'current_quantity' => 0,

                    'target_quantity_to_buy' => $target_quantity_to_buy,

                    'target_position_price' => $target_position_price,
                    'current_position_price' => 0,

                    'position_need_money' => $position_need_money,
                ];
            }

            $bonds_task = [];

            foreach ($positions_quantity as $ticker => $value) {
                if (($value['target_quantity_to_buy'] ?? 0) > 0) {
                    $bonds_task[$ticker] = $value['target_quantity'];
                }
            }

            if ($bonds_task) {
                echo 'Задание на покупку облигаций сейчас выглядит так: ' . PHP_EOL . PHP_EOL;

                printf("%-16s | %10s",
                    'TICKER', 'TARGET'
                );

                echo PHP_EOL;

                printf("=============================" . PHP_EOL);

                foreach ($bonds_task as $ticker => $target) {
                    $this->stdout(
                        mb_sprintf("%-16s | %10s",
                            $ticker,
                            $target
                        ),
                        Console::FG_CYAN
                    );

                    echo PHP_EOL;
                }
                printf("=============================" . PHP_EOL . PHP_EOL);
            } else {
                echo 'Активных подготовленных заданий на покупку облигаций пока нет' . PHP_EOL . PHP_EOL;
            }
        } catch (Throwable $e) {
            echo 'Ошибка: ' . $e->getMessage() . PHP_EOL;

            Log::error('Error on action ' . __FUNCTION__ . ': ' . $e->getMessage(), static::MAIN_LOG_TARGET);
        }

        return [$positions_quantity, $bonds_task, $strategy_need_money];
    }

    /**
     * Подбирает доступные для покупки инструменты из задания.
     *
     * @param TIAccount $account Брокерский счёт стратегии
     * @param string $type Тип инструмента, <code>bond</code> или <code>share</code>
     * @param array<string, int> $buy_settings Целевое количество бумаг по тикерам
     *
     * @return array<string, array{instrument: Bond|Share, limit: int}> Инструменты и целевое количество бумаг по тикерам
     *
     * @throws InstrumentNotFoundException
     * @throws Exception
     */
    protected static function prepareTaskInstruments(TIAccount $account, string $type, array $buy_settings): array
    {
        $tinkoff_instruments = TIServices::instruments($account->profile);

        echo 'Base task to buy bonds: ' . Log::logSerialize($buy_settings) . PHP_EOL;

        $tasks = [];

        foreach ($buy_settings as $ticker => $limit) {
            $instrument = null;

            switch ($type) {
                case 'bond':
                    $instrument = $tinkoff_instruments->bondByTicker($ticker);

                    break;
                case 'share':
                    $instrument = $tinkoff_instruments->shareByTicker($ticker);

                    break;
            }


            if (!$instrument) {
                echo 'INSTRUMENTS CHECK ' . $ticker . ' -> Not found' . PHP_EOL;

                continue;
            }

            if (!InstrumentsHelper::isReadyToTrade($instrument, true, true, true, false)) {
                echo 'INSTRUMENTS CHECK ' . $ticker . ' -> Buy not available' . PHP_EOL;

                continue;
            }

            $tasks[$ticker] = [
                'instrument' => $instrument,
                'limit' => $limit,
            ];
        }

        return $tasks;
    }

    /**
     * Вычисляет остаток цели в лотах по фактическим позициям.
     *
     * @param TIAccount $account Брокерский счёт стратегии
     * @param string $type Тип инструмента
     * @param array<string, array{instrument: Bond|Share, limit: int}> $tasks Целевые количества по инструментам
     *
     * @return array<string, array{instrument: Bond|Share, limit: int, remaining_lots: int}> Задания с положительным остатком в лотах
     *
     * @throws Throwable
     */
    protected static function remainingBuyTasks(TIAccount $account, string $type, array $tasks): array
    {
        $quantities = [];

        foreach (TIServices::portfolio($account->profile)->getPortfolioPositions($account->accountId) as $position) {
            $quantities[$position->getFigi()] = QuotationHelper::toDecimal($position->getQuantity());
        }

        $cache_prefix = $type === 'bond' ? 'BOND_BUY_ENOUGH_' : 'SHARE_BUY_ENOUGH_';

        foreach ($tasks as $ticker => $task) {
            $instrument = $task['instrument'];
            $figi = $instrument->getFigi();
            $quantity = $quantities[$figi] ?? 0;
            $target = (int) $task['limit'];
            $lot_size = $instrument->getLot();
            $remaining_lots = $lot_size > 0 ? (int) floor(($target - $quantity) / $lot_size) : 0;

            if ($remaining_lots > 0) {
                $tasks[$ticker]['remaining_lots'] = $remaining_lots;

                continue;
            }

            unset($tasks[$ticker]);

            if ($target > 0 && $quantity >= $target) {
                $key = $cache_prefix . $account->accountId . '_' . $figi;

                if (Yii::$app->cache->get($key) !== $target) {
                    Yii::$app->cache->set($key, $target, 12 * 60 * 60);
                    TelegramBot::notifyTelegram(
                        $account->accountId,
                        'Задача по покупке [[' . $ticker . ']] завершена. В портфеле ' . $quantity . ' шт.'
                    );
                }
            }
        }

        return $tasks;
    }

    /**
     * Оставляет задания по инструментам без активных заявок на счёте.
     *
     * @param array<string, array{instrument: Bond|Share, limit: int}> $tasks Задания по тикерам
     * @param OrderState[] $active_orders Активные заявки брокера
     *
     * @return array<string, array{instrument: Bond|Share, limit: int}> Задания, по которым можно выставить покупку
     */
    protected static function tasksWithoutActiveOrders(array $tasks, array $active_orders): array
    {
        $active_figis = [];

        foreach ($active_orders as $order) {
            $active_figis[$order->getFigi()] = true;
        }

        return array_filter($tasks, static function (array $task) use ($active_figis): bool {
            return !isset($active_figis[$task['instrument']->getFigi()]);
        });
    }

    /**
     * Подбирает наиболее старую заявку стратегии с лимитом ниже текущего ask.
     *
     * Сумма, которая может освободиться при отмене, оценивается по неисполненным лотам этой заявки.
     *
     * @param TIAccount $account Брокерский счёт стратегии
     * @param array<string, array{instrument: Bond|Share, limit: int, remaining_lots: int}> $tasks Задания с активными заявками
     * @param OrderState[] $active_orders Активные заявки брокера
     * @param array $owned_orders Записи активных заявок стратегии от старых к новым
     * @param float $cash Свободные рубли на счёте
     * @param Etf|null $money_etf Денежный фонд
     * @param float $etf_price Оценка стоимости одного пая фонда за вычетом комиссии
     * @param float $etf_quantity Количество паёв в портфеле
     *
     * @return array{ticker: string, order: array}|null Заявка для отмены и тикер для повторной покупки
     *
     * @throws Throwable
     */
    protected static function findOrderToReprice(
        TIAccount $account,
        array $tasks,
        array $active_orders,
        array $owned_orders,
        float $cash,
        ?Etf $money_etf,
        float $etf_price,
        float $etf_quantity
    ): ?array
    {
        $tickers = [];

        foreach ($tasks as $ticker => $task) {
            $tickers[$task['instrument']->getFigi()] = $ticker;
        }

        $orders_by_id = [];
        $order_count = [];

        foreach ($active_orders as $order) {
            $figi = $order->getFigi();
            $orders_by_id[$order->getOrderId()] = $order;
            $order_count[$figi] = ($order_count[$figi] ?? 0) + 1;
        }

        foreach ($owned_orders as $record) {
            $order = $orders_by_id[$record['order_id']];
            $figi = $order->getFigi();

            if (!isset($tickers[$figi]) || $order_count[$figi] !== 1
                || $order->getDirection() !== OrderDirection::ORDER_DIRECTION_BUY
                || $order->getOrderType() !== OrderType::ORDER_TYPE_LIMIT) {
                continue;
            }

            $limit_price = $order->getInitialSecurityPrice();
            $remaining_lots = (int) $order->getLotsRequested() - (int) $order->getLotsExecuted();

            if (!$limit_price || QuotationHelper::toInteger($limit_price) <= 0 || $remaining_lots <= 0) {
                continue;
            }

            $ticker = $tickers[$figi];
            $instrument = $tasks[$ticker]['instrument'];
            $reserved = $remaining_lots * static::buyLotCost($instrument, QuotationHelper::toDecimal($limit_price));
            [$purchase] = static::findPurchase(
                $account,
                [$tasks[$ticker]],
                false,
                $cash + $reserved,
                $money_etf,
                $etf_price,
                $etf_quantity
            );

            if ($purchase && QuotationHelper::toInteger($limit_price) < QuotationHelper::toInteger($purchase['price'])) {
                return ['ticker' => $ticker, 'order' => $record];
            }
        }

        return null;
    }

    /**
     * Подбирает одну покупку, предпочитая инструменты, доступные за свободные рубли.
     *
     * Цена заявки указывается в валюте расчётов. Для облигаций котировка стакана переводится из пунктов.
     *
     * @param TIAccount $account Брокерский счёт стратегии
     * @param array<string, array{instrument: Bond|Share, limit: int, remaining_lots: int}> $tasks Задания с остатком в лотах
     * @param bool $economy_buy Признак покупки по лучшему bid плюс шаг цены
     * @param float $cash Свободные рубли на счёте
     * @param Etf|null $money_etf Денежный фонд
     * @param float $etf_price Оценка стоимости одного пая фонда за вычетом комиссии
     * @param float $etf_quantity Количество паёв в портфеле
     *
     * @return array{0: array{instrument: Bond|Share, limit: int, price: Quotation, lots: int, etf_lots: int}|null, 1: bool} Покупка и признак нехватки средств
     *
     * @throws Throwable
     */
    protected static function findPurchase(
        TIAccount $account,
        array $tasks,
        bool $economy_buy,
        float $cash,
        ?Etf $money_etf,
        float $etf_price,
        float $etf_quantity
    ): array
    {
        $marketdata = TIServices::marketdata($account->profile);
        $etf_lot_size = $money_etf?->getLot() ?: 1;
        $etf_lot_proceeds = $etf_price * $etf_lot_size / (1.02 * (1 + static::COMMISSION));
        $etf_lots_available = (int) floor($etf_quantity / $etf_lot_size);
        $available_money = $cash + $etf_lots_available * $etf_lot_proceeds;
        $needs_money = false;
        $etf_purchase = null;

        shuffle($tasks);

        foreach ($tasks as $task) {
            $instrument = $task['instrument'];
            $quotes = $marketdata->getOrderbookTopPrices($instrument, false);
            $ask = $quotes['ask'] ?? null;
            $bid = $quotes['bid'] ?? null;
            $price_step = $instrument->getMinPriceIncrement();

            if (!$ask || ($economy_buy && !$bid) || !$price_step || QuotationHelper::toInteger($price_step) <= 0) {
                continue;
            }

            $quote = $economy_buy
                ? QuotationHelper::toDecimal($bid) + QuotationHelper::toDecimal($price_step)
                : $ask;
            $unit_price = QuotationHelper::toCurrency($quote, $instrument);
            $price = QuotationHelper::toQuotation($unit_price);

            if ($unit_price <= 0 || !QuotationHelper::isPriceValid($price, $instrument)) {
                continue;
            }

            $lot_cost = static::buyLotCost($instrument, $unit_price);
            $buy_lots = min($task['remaining_lots'], (int) floor($available_money / $lot_cost));

            if ($buy_lots <= 0) {
                $needs_money = true;
                continue;
            }

            $cash_shortfall = $buy_lots * $lot_cost - $cash;
            $etf_lots = $cash_shortfall > 0 && $etf_lot_proceeds > 0
                ? min($etf_lots_available, (int) ceil($cash_shortfall / $etf_lot_proceeds))
                : 0;
            $purchase = [
                'instrument' => $instrument,
                'limit' => $task['limit'],
                'price' => $price,
                'lots' => $buy_lots,
                'etf_lots' => $etf_lots,
            ];

            if ($cash >= $lot_cost) {
                return [$purchase, false];
            }

            $etf_purchase ??= $purchase;
        }

        return [$etf_purchase, $needs_money];
    }

    /**
     * Рассчитывает стоимость покупки лота с комиссией и НКД облигации.
     *
     * @param Bond|Share $instrument Покупаемый инструмент
     * @param float $unit_price Цена одной бумаги в валюте расчётов
     *
     * @return float Оценка полной стоимости одного лота
     */
    protected static function buyLotCost(Bond|Share $instrument, float $unit_price): float
    {
        $aci = $instrument instanceof Bond ? $instrument->getAciValue() : null;

        return ($unit_price * (1 + static::COMMISSION) + ($aci ? QuotationHelper::toDecimal($aci) : 0)) * $instrument->getLot();
    }

    /**
     * Получает список активных заявок брокера по счёту.
     *
     * @param TIAccount $account Брокерский счёт стратегии
     *
     * @return OrderState[] Активные заявки по брокерскому счёту
     *
     * @throws Exception
     */
    protected static function getActiveOrders(TIAccount $account): array
    {
        $client = TIServices::apiClient($account->profile)->ordersServiceClient;
        $request = (new GetOrdersRequest())->setAccountId($account->accountId);

        /** @var GetOrdersResponse|null $response Ответ брокера со списком активных заявок */
        [$response, $status] = $client->GetOrders($request)->wait();
        static::processRequestStatus($status, true);

        if (!$response) {
            throw new Exception('GetOrders returned an empty response');
        }

        return ArrayHelper::repeatedFieldToArray($response->getOrders());
    }

    /**
     * Сохраняет принятую брокером заявку на покупку в Redis.
     *
     * @param TIAccount $account Брокерский счёт стратегии
     * @param string $strategy_alias Алиас стратегии
     * @param string $mode Ветка стратегии
     * @param string $type Тип инструмента
     * @param Bond|Share $instrument Инструмент заявки
     * @param int $lots Количество выставленных лотов
     * @param string $order_id Биржевой идентификатор
     *
     * @throws Exception
     */
    protected static function rememberBuyOrder(
        TIAccount $account,
        string $strategy_alias,
        string $mode,
        string $type,
        Bond|Share $instrument,
        int $lots,
        string $order_id
    ): void
    {
        $record = [
            'account_id' => $account->accountId,
            'strategy_alias' => $strategy_alias,
            'mode' => $mode,
            'instrument_type' => $type,
            'figi' => $instrument->getFigi(),
            'lots' => $lots,
            'order_id' => $order_id,
            'placed_at' => microtime(true),
        ];

        $registry_key = static::buyOrderRegistryKey($account, $strategy_alias);
        $order_key = $registry_key . ':' . $order_id;
        $index = Yii::$app->cache->get($registry_key) ?: [];
        $index[$order_key] = $order_id;

        // Индекс сохраняется первым, чтобы следующая итерация могла убрать запись при сбое записи заявки.
        if (!Yii::$app->cache->set($registry_key, $index, static::ORDER_REGISTRY_TTL_SECONDS)
            || !Yii::$app->cache->set($order_key, $record, static::ORDER_REGISTRY_TTL_SECONDS)) {
            throw new Exception('Could not register accepted buy order ' . $order_id);
        }
    }

    /**
     * Удаляет из реестра отсутствующие в списке брокера заявки и сортирует оставшиеся по времени выставления.
     *
     * @param TIAccount $account Брокерский счёт стратегии
     * @param string $strategy_alias Алиас стратегии
     * @param OrderState[] $active_orders Активные заявки по счёту из GetOrders
     *
     * @return array Активные заявки стратегии от старых к новым
     */
    protected static function syncBuyOrderRegistry(TIAccount $account, string $strategy_alias, array $active_orders): array
    {
        $registry_key = static::buyOrderRegistryKey($account, $strategy_alias);
        $index = Yii::$app->cache->get($registry_key) ?: [];

        if (!$index) {
            return [];
        }

        $active_ids = [];

        foreach ($active_orders as $order) {
            $active_ids[$order->getOrderId()] = true;
        }

        $registered_orders = [];
        $remaining_index = [];
        $index_ttl = 0;

        foreach (Yii::$app->cache->multiGet(array_keys($index)) as $key => $record) {
            $order_id = $index[$key];

            if (isset($active_ids[$order_id]) && is_array($record)) {
                $registered_orders[] = $record;
                $remaining_index[$key] = $order_id;
                $index_ttl = max($index_ttl, (int) ceil($record['placed_at'] + static::ORDER_REGISTRY_TTL_SECONDS - microtime(true)));
            } else {
                Yii::$app->cache->delete($key);
            }
        }

        if ($remaining_index !== $index) {
            if ($remaining_index) {
                Yii::$app->cache->set($registry_key, $remaining_index, max(1, $index_ttl));
            } else {
                Yii::$app->cache->delete($registry_key);
            }
        }

        usort($registered_orders, static function (array $left, array $right): int {
            return [$left['placed_at'], $left['order_id']] <=> [$right['placed_at'], $right['order_id']];
        });

        return $registered_orders;
    }

    /**
     * Возвращает ключ индекса заявок конкретной стратегии на брокерском счёте.
     *
     * @param TIAccount $account Брокерский счёт стратегии
     * @param string $strategy_alias Алиас стратегии
     *
     * @return string Ключ кеша Redis
     */
    protected static function buyOrderRegistryKey(TIAccount $account, string $strategy_alias): string
    {
        return 'rebalance:buy-orders:' . $account->accountId . ':' . hash('sha256', $strategy_alias);
    }

    /**
     * Получение ключа кеша, где хранится задание для покупки акций
     *
     * @param string $strategy_alias Имя-алиас стратегии
     *
     * @return string Ключ кеша
     */
    protected static function cacheKeyStrategySharesTask(string $strategy_alias): string
    {
        return 'shares_task@strategy:' . $strategy_alias;
    }

    /**
     * Получение ключа кеша, где хранится задание для покупки акций
     *
     * @param string $strategy_alias Имя-алиас стратегии
     *
     * @return string Ключ кеша
     */
    protected static function cacheKeyStrategySharesPercentage(string $strategy_alias): string
    {
        return 'shares_percentage@strategy:' . $strategy_alias;
    }

    /**
     * Получение ключа кеша, где хранится режим работы стратегии
     *
     * @param string $strategy_alias Имя-алиас стратегии
     *
     * @return string Ключ кеша
     */
    protected static function cacheKeyPortfolioSharesLimit(string $strategy_alias): string
    {
        return 'portfolio_shares_limit@strategy:' . $strategy_alias;
    }

    /**
     * Получение ключа кеша, где хранится режим работы стратегии
     *
     * @param string $strategy_alias Имя-алиас стратегии
     *
     * @return string Ключ кеша
     */
    protected static function cacheKeyRebalanceMode(string $strategy_alias): string
    {
        return 'rebalance_mode@strategy:' . $strategy_alias;
    }

    /**
     * Получение ключа кеша, где хранится флаг форсировать пересчет задания на покупку акций в рамках стратегии
     *
     * @param string $strategy_alias Имя-алиас стратегии
     *
     * @return string Ключ кеша
     */
    protected static function cacheKeyForceRecalculateShareTask(string $strategy_alias): string
    {
        return 'force_recalculate_shares_task@strategy:' . $strategy_alias;
    }

    /**
     * Установка значения флага необходимости форсировано пересчитать задание на покупку акций
     *
     * @param string $strategy_alias Алиас стратегии
     * @param bool $force Устанавливаемое значение флага необходимости форсировано пересчитать задание на покупку акций
     */
    public static function setForceRecalculateSharesTaskFlag(string $strategy_alias, bool $force = true): void
    {
        Yii::$app->cache->set(static::cacheKeyForceRecalculateShareTask($strategy_alias), $force ? 1 : 0, 60 * 60);
    }

    /**
     * Установка значения флага необходимости форсировано пересчитать задание на покупку акций по всем стратегиям аккаунта
     *
     * @param string $account Алиас или идентификатор аккаунта
     * @throws Exception
     */
    public static function forceRecalculateSharesTask(string $account): void
    {
        $account = TIAccount::create($account);

        $all_manage_strategies = Yii::$app->params['strategies']['manage'] ?? [];

        foreach ($all_manage_strategies as $strategy_alias => $strategy) {
            if ($strategy['active'] ?? false) {
                if ($account->accountId === TIAccount::create($strategy['account'])->accountId) {
                    if (!empty($strategy['shares'])) {
                        static::setForceRecalculateSharesTaskFlag($strategy_alias);
                    }
                }
            }
        }
    }

    /**
     * Получение флага необходимости форсировано пересчитать задание на покупку акций
     *
     * @param string $strategy_alias Алиас стратегии
     *
     * @return bool Флага необходимости форсировано пересчитать задание на покупку акций
     */
    protected static function getForceRecalculateSharesTask(string $strategy_alias): bool
    {
        return (bool) Yii::$app->cache->get(static::cacheKeyForceRecalculateShareTask($strategy_alias));
    }

    /**
     * Получение флагов режима работы стратегии
     *
     * @return array Массив содержащий флаги <code>[$economy_buy, $force_buy]</code>
     *
     * @throws Exception
     */
    protected static function strategyWorkType(): array
    {
        $economy_buy = static::isValidTradingPeriod(
            static::ECONOMY_STRATEGY_WORK_HOURS['start']['h'],
            static::ECONOMY_STRATEGY_WORK_HOURS['start']['m'],
            static::ECONOMY_STRATEGY_WORK_HOURS['end']['h'],
            static::ECONOMY_STRATEGY_WORK_HOURS['end']['m']
        );

        $force_buy = static::isValidTradingPeriod(
            static::FORCE_STRATEGY_WORK_HOURS['start']['h'],
            static::FORCE_STRATEGY_WORK_HOURS['start']['m'],
            static::FORCE_STRATEGY_WORK_HOURS['end']['h'],
            static::FORCE_STRATEGY_WORK_HOURS['end']['m']
        );

        return [$economy_buy, $force_buy];
    }
}

/**
 * @param $format
 * @param ...$args
 *
 * @return string
 */
function mb_sprintf($format, ...$args): string
{
    $params = $args;

    $callback = function ($length) use (&$params) {
        $value = array_shift($params);
        return strlen($value) - mb_strlen($value) + $length[0];
    };

    $format = preg_replace_callback('/(?<=%|%-)\d+(?=s)/', $callback, $format);

    return sprintf($format, ...$args);
}
