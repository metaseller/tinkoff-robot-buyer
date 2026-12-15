<?php

use app\commands\RebalanceController;
use app\models\TIAccount;
use app\models\TIServices;
use Grpc\UnaryCall;
use Metaseller\TinkoffInvestApi2\dto\Price;
use Metaseller\TinkoffInvestApi2\helpers\QuotationHelper;
use Metaseller\TinkoffInvestApi2\providers\InstrumentsProvider;
use Metaseller\TinkoffInvestApi2\providers\MarketDataProvider;
use Metaseller\TinkoffInvestApi2\providers\PortfolioProvider;
use Metaseller\TinkoffInvestApi2\TinkoffClientsFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tinkoff\Invest\V1\Bond;
use Tinkoff\Invest\V1\CancelOrderRequest;
use Tinkoff\Invest\V1\CancelOrderResponse;
use Tinkoff\Invest\V1\Etf;
use Tinkoff\Invest\V1\GetOrdersResponse;
use Tinkoff\Invest\V1\MoneyValue;
use Tinkoff\Invest\V1\OrderDirection;
use Tinkoff\Invest\V1\OrderExecutionReportStatus;
use Tinkoff\Invest\V1\OrdersServiceClient;
use Tinkoff\Invest\V1\OrderState;
use Tinkoff\Invest\V1\OrderType;
use Tinkoff\Invest\V1\PortfolioPosition;
use Tinkoff\Invest\V1\PortfolioResponse;
use Tinkoff\Invest\V1\PostOrderRequest;
use Tinkoff\Invest\V1\PostOrderResponse;
use Tinkoff\Invest\V1\SecurityTradingStatus;
use Tinkoff\Invest\V1\Share;
use yii\caching\ArrayCache;

/**
 * Проверяет управление активными заявками и лимит докупки бумаг.
 *
 * @see \app\commands\RebalanceController
 */
final class RebalanceOrdersTest extends TestCase
{
    /**
     * Возвращает сценарии переключения между акциями и облигациями.
     *
     * @return array<string, array{string, string, string, string, float, float}> Ветки, типы бумаг, котировка и цена заявки
     */
    public static function modeChanges(): array
    {
        return [
            'bonds to shares' => ['bonds', 'bond', 'shares', 'share', 500.0, 500.0],
            'shares to bonds' => ['shares', 'share', 'bonds', 'bond', 50.0, 500.0],
        ];
    }

    /**
     * Возвращает сценарии докупки акций до целевой позиции в 10 бумаг.
     *
     * @return array<string, array{int|null, int, float, bool, list<array{string, int}>}> Исполнение активной заявки, позиция, средства, покупка B и ожидаемые заявки
     */
    public static function shareTargetCases(): array
    {
        return [
            'initial buy fits only three shares' => [null, 0, 350.0, false, [['LIMIT-FIGI-A', 3]]],
            'active three-share order blocks a duplicate' => [0, 0, 2001.0, false, []],
            'partially filled active order blocks a duplicate' => [1, 1, 2001.0, false, []],
            'partial fill then cancellation leaves nine shares' => [1, 1, 10.0, true, [['LIMIT-FIGI-B', 1], ['LIMIT-FIGI-A', 9]]],
            'full fill leaves seven shares' => [null, 3, 2001.0, false, [['LIMIT-FIGI-A', 7]]],
            'cancellation without a fill leaves ten shares' => [null, 0, 2001.0, false, [['LIMIT-FIGI-A', 10]]],
        ];
    }

    /**
     * Возвращает варианты переоценки лимитной заявки в форсированном окне.
     *
     * @return array<string, array{string, bool, int, bool, bool, int}> Тип инструмента, принадлежность, цена, статус после отмены, ожидаемая отмена и объём новой заявки
     */
    public static function forceRepricingCases(): array
    {
        return [
            'stale own share order is cancelled and replaced' => ['share', true, 100, false, true, 8],
            'stale own bond order is replaced using the settlement currency' => ['bond', true, 100, false, true, 8],
            'order still active after cancellation is not duplicated' => ['share', true, 100, true, true, 0],
            'order already at the ask keeps its place' => ['share', true, 102, false, false, 0],
            'manual order stays active' => ['share', false, 100, false, false, 0],
        ];
    }

    /**
     * Возвращает варианты пополнения свободных средств после продажи фонда.
     *
     * @return array<string, array{float, int}> Рубли после продажи фонда и объём покупки акции
     */
    public static function fundingAfterEtfSale(): array
    {
        return [
            'fresh ask and only enough cash for one lot' => [205.0, 1],
            'sale has not freed any cash yet' => [0.0, 0],
        ];
    }

    /**
     * Проверяет переоценку собственной заявки с учётом новых сделок и оставшихся активных заявок.
     *
     * @dataProvider forceRepricingCases
     *
     * @param string $type Тип инструмента
     * @param bool $owned Принадлежность заявки стратегии
     * @param int $order_price Активная цена в валюте расчётов
     * @param bool $still_active Заявка видна в GetOrders после запроса на отмену
     * @param bool $cancelled Нужна отмена старой заявки
     * @param int $expected_lots Количество лотов в новой заявке
     */
    #[DataProvider('forceRepricingCases')]
    public function testForceWindowRepricesOnlyStaleOwnOrders(
        string $type,
        bool $owned,
        int $order_price,
        bool $still_active,
        bool $cancelled,
        int $expected_lots
    ): void
    {
        $account = TIAccount::create('test-account');
        $strategy = 'force-repricing';
        $mode = $type === 'bond' ? RebalanceController::MODE_AUTO_BUY_BONDS : RebalanceController::MODE_AUTO_BUY_SHARES;
        $instrument = $this->buyableInstrument('A', $type);
        $order_id = 'force-old-order';
        $cancelled_by_broker = false;
        $active_order = (new OrderState())
            ->setOrderId($order_id)
            ->setFigi($instrument->getFigi())
            ->setLotsRequested(3)
            ->setLotsExecuted(1)
            ->setDirection(OrderDirection::ORDER_DIRECTION_BUY)
            ->setOrderType(OrderType::ORDER_TYPE_LIMIT)
            ->setInitialSecurityPrice((new MoneyValue())->setUnits($order_price)->setCurrency('rub'))
            ->setExecutionReportStatus(OrderExecutionReportStatus::EXECUTION_REPORT_STATUS_PARTIALLYFILL)
        ;

        $instruments = $this->createStub(InstrumentsProvider::class);
        $instruments->method($type . 'ByTicker')->willReturn($instrument);
        $market = $this->createStub(MarketDataProvider::class);
        $market->method('getOrderbookTopPrices')->willReturnCallback(
            static function (Bond|Share $item) use (&$cancelled_by_broker): array {
                $ask = $cancelled_by_broker ? 103 : 102;

                return ['ask' => QuotationHelper::toQuotation($item instanceof Bond ? $ask / 10 : $ask)];
            }
        );
        $portfolio = $this->createStub(PortfolioProvider::class);
        $portfolio->method('getPortfolioMoney')->willReturnCallback(
            static function () use (&$cancelled_by_broker): array {
                return ['rub' => ['available' => Price::createFromDecimal($cancelled_by_broker ? 950 : 850)]];
            }
        );
        $portfolio->method('getPortfolioPositions')->willReturnCallback(
            static function () use ($instrument, &$cancelled_by_broker): array {
                $position = (new PortfolioPosition())
                    ->setFigi($instrument->getFigi())
                    ->setQuantity(QuotationHelper::toQuotation($cancelled_by_broker ? 2 : 1))
                ;

                return [$position];
            }
        );

        $orders = $this->getMockBuilder(OrdersServiceClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['GetOrders', 'CancelOrder', 'PostOrder'])
            ->getMock()
        ;
        $orders->expects($cancelled ? static::exactly(2) : static::once())
            ->method('GetOrders')
            ->willReturnCallback(function () use (&$cancelled_by_broker, $still_active, $active_order): UnaryCall {
                $active_orders = !$cancelled_by_broker || $still_active ? [$active_order] : [];

                return $this->brokerCall((new GetOrdersResponse())->setOrders($active_orders));
            })
        ;
        $orders->expects($cancelled ? static::once() : static::never())
            ->method('CancelOrder')
            ->willReturnCallback(function (CancelOrderRequest $request) use ($order_id, &$cancelled_by_broker): UnaryCall {
                static::assertSame($order_id, $request->getOrderId());
                $cancelled_by_broker = true;

                return $this->brokerCall(new CancelOrderResponse());
            })
        ;
        $orders->expects($expected_lots > 0 ? static::once() : static::never())
            ->method('PostOrder')
            ->willReturnCallback(function (PostOrderRequest $request) use ($instrument, $expected_lots): UnaryCall {
                static::assertSame($instrument->getFigi(), $request->getInstrumentId());
                static::assertSame($expected_lots, $request->getQuantity());
                static::assertSame(103.0, QuotationHelper::toDecimal($request->getPrice()));

                return $this->brokerCall($this->acceptedOrder('force-new-order'));
            })
        ;

        $cache = Yii::$app->cache;
        $cache->flush();

        try {
            if ($owned) {
                $remember_order = new ReflectionMethod(RebalanceController::class, 'rememberBuyOrder');
                $remember_order->invoke(null, $account, $strategy, $mode, $type, $instrument, 3, $order_id);
            }

            $this->withBroker($orders, $instruments, $market, $portfolio, static function (RebalanceOrderProbe $controller) use (
                $account,
                $strategy,
                $mode,
                $type,
                $cancelled
            ): void {
                $controller->buy($account, $strategy, $mode, $type, ['A' => 10], true);

                static::assertSame((int) $cancelled, $controller->pauses);
            });
        } finally {
            $cache->flush();
        }
    }

    /**
     * Проверяет новый лимит и количество лотов после продажи денежного фонда.
     *
     * @dataProvider fundingAfterEtfSale
     *
     * @param float $cash_after_sale Свободные рубли после паузы
     * @param int $expected_lots Ожидаемый объём покупки акции
     */
    #[DataProvider('fundingAfterEtfSale')]
    public function testForceBuyReadsFreshAskAndCashAfterEtfSale(float $cash_after_sale, int $expected_lots): void
    {
        $account = TIAccount::create('test-account');
        $share = $this->buyableInstrument('A');
        $etf = (new Etf())
            ->setTicker('PARK')
            ->setFigi('FORCE-FIGI-ETF')
            ->setLot(1)
            ->setMinPriceIncrement(QuotationHelper::toQuotation(0.01))
            ->setTradingStatus(SecurityTradingStatus::SECURITY_TRADING_STATUS_NORMAL_TRADING)
            ->setApiTradeAvailableFlag(true)
            ->setSellAvailableFlag(true)
        ;
        $sale_sent = false;
        $instruments = $this->createStub(InstrumentsProvider::class);
        $instruments->method('shareByTicker')->willReturn($share);
        $instruments->method('etfByTicker')->willReturn($etf);

        $market = $this->createStub(MarketDataProvider::class);
        $market->method('getOrderbookTopPrices')->willReturnCallback(
            static function (Share|Etf $instrument) use (&$sale_sent): array {
                return $instrument instanceof Etf
                    ? ['bid' => QuotationHelper::toQuotation(360)]
                    : ['ask' => QuotationHelper::toQuotation($sale_sent ? 110 : 100)];
            }
        );
        $portfolio = $this->createStub(PortfolioProvider::class);
        $portfolio->method('getPortfolioMoney')->willReturnCallback(
            static function () use (&$sale_sent, $cash_after_sale): array {
                return ['rub' => ['available' => Price::createFromDecimal($sale_sent ? $cash_after_sale : 0)]];
            }
        );
        $portfolio->method('getPortfolioPositions')->willReturn([]);
        $etf_position = (new PortfolioPosition())
            ->setFigi($etf->getFigi())
            ->setQuantity(QuotationHelper::toQuotation(1))
            ->setCurrentPrice((new MoneyValue())->setUnits(360)->setCurrency('rub'))
        ;
        $portfolio->method('getPortfolio')->willReturn((new PortfolioResponse())->setPositions([$etf_position]));

        $orders = $this->getMockBuilder(OrdersServiceClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['GetOrders', 'CancelOrder', 'PostOrder'])
            ->getMock()
        ;
        $orders->expects(static::once())->method('GetOrders')->willReturn($this->brokerCall(new GetOrdersResponse()));
        $orders->expects(static::never())->method('CancelOrder');
        $submitted = [];
        $orders->expects(static::exactly($expected_lots > 0 ? 2 : 1))
            ->method('PostOrder')
            ->willReturnCallback(function (PostOrderRequest $request) use (&$sale_sent, &$submitted): UnaryCall {
                $submitted[] = [$request->getInstrumentId(), $request->getDirection(), $request->getQuantity(), QuotationHelper::toDecimal($request->getPrice())];

                if ($request->getDirection() === OrderDirection::ORDER_DIRECTION_SELL) {
                    $sale_sent = true;
                }

                return $this->brokerCall($this->acceptedOrder('funding-order-' . count($submitted)));
            })
        ;

        $expected = [[$etf->getFigi(), OrderDirection::ORDER_DIRECTION_SELL, 1, 360.0]];

        if ($expected_lots > 0) {
            $expected[] = [$share->getFigi(), OrderDirection::ORDER_DIRECTION_BUY, $expected_lots, 110.0];
        }

        $cache = Yii::$app->cache;
        $cache->flush();

        try {
            $this->withBroker($orders, $instruments, $market, $portfolio, static function (RebalanceOrderProbe $controller) use (
                $account,
                $expected,
                &$submitted
            ): void {
                $controller->buy($account, 'force-etf', RebalanceController::MODE_AUTO_BUY_SHARES, 'share', ['A' => 3], true, 'PARK');

                static::assertSame(1, $controller->pauses);
                static::assertSame($expected, $submitted);
            });
        } finally {
            $cache->flush();
        }
    }

    /**
     * Проверяет количество бумаг, переданных брокеру при докупке до цели.
     *
     * @dataProvider shareTargetCases
     *
     * @param int|null $active_fills Исполненные бумаги в активной заявке A, если она есть
     * @param int $held_shares Акции A в портфеле
     * @param float $cash Свободные рубли перед первым циклом
     * @param bool $buy_other_share Снять остаток заявки A для покупки B и запустить следующий цикл
     * @param list<array{string, int}> $expected_orders Ожидаемые FIGI и количество лотов в запросах PostOrder
     */
    #[DataProvider('shareTargetCases')]
    public function testShareTargetAccountsForActiveOrdersAndExecutedShares(
        ?int $active_fills,
        int $held_shares,
        float $cash,
        bool $buy_other_share,
        array $expected_orders
    ): void
    {
        $account = TIAccount::create('test-account');
        $strategy = 'share-target-cap';
        $mode = RebalanceController::MODE_AUTO_BUY_SHARES;
        $share_a = $this->buyableInstrument('A');
        $share_b = $this->buyableInstrument('B');
        $instruments = $this->createStub(InstrumentsProvider::class);
        $instruments->method('shareByTicker')->willReturnCallback(
            static fn (string $ticker): Share => ['A' => $share_a, 'B' => $share_b][$ticker]
        );

        $market = $this->createStub(MarketDataProvider::class);
        $market->method('getOrderbookTopPrices')->willReturn([
            'ask' => QuotationHelper::toQuotation(100.01),
            'bid' => QuotationHelper::toQuotation(99.99),
        ]);

        $portfolio = $this->createStub(PortfolioProvider::class);
        $portfolio->method('getPortfolioMoney')->willReturnCallback(static function () use (&$cash): array {
            return ['rub' => ['available' => Price::createFromDecimal($cash)]];
        });
        $position = (new PortfolioPosition())
            ->setFigi($share_a->getFigi())
            ->setQuantity(QuotationHelper::toQuotation($held_shares))
        ;
        $portfolio->method('getPortfolioPositions')->willReturn($held_shares > 0 ? [$position] : []);

        $active_orders = [];

        if (isset($active_fills)) {
            $active_orders[] = (new OrderState())
                ->setOrderId('limit-existing-a')
                ->setFigi($share_a->getFigi())
                ->setLotsRequested(3)
                ->setLotsExecuted($active_fills)
                ->setExecutionReportStatus($active_fills > 0
                    ? OrderExecutionReportStatus::EXECUTION_REPORT_STATUS_PARTIALLYFILL
                    : OrderExecutionReportStatus::EXECUTION_REPORT_STATUS_NEW)
            ;
        }

        $orders = $this->getMockBuilder(OrdersServiceClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['GetOrders', 'CancelOrder', 'PostOrder'])
            ->getMock()
        ;
        $snapshots = [$this->brokerCall((new GetOrdersResponse())->setOrders($active_orders))];

        if ($buy_other_share) {
            $order_b = (new OrderState())
                ->setOrderId('limit-new-1')
                ->setFigi($share_b->getFigi())
                ->setLotsRequested(1)
                ->setExecutionReportStatus(OrderExecutionReportStatus::EXECUTION_REPORT_STATUS_NEW)
            ;
            $snapshots[] = $this->brokerCall((new GetOrdersResponse())->setOrders([$order_b]));
        }

        $orders->expects(static::exactly(count($snapshots)))
            ->method('GetOrders')
            ->willReturnOnConsecutiveCalls(...$snapshots)
        ;

        if ($buy_other_share) {
            $orders->expects(static::once())
                ->method('CancelOrder')
                ->willReturnCallback(function (CancelOrderRequest $request) use (&$cash): UnaryCall {
                    static::assertSame('limit-existing-a', $request->getOrderId());
                    $cash = 2001.0;

                    return $this->brokerCall(new CancelOrderResponse());
                })
            ;
        } else {
            $orders->expects(static::never())->method('CancelOrder');
        }

        $posted_orders = [];

        if ($expected_orders) {
            $orders->expects(static::exactly(count($expected_orders)))
                ->method('PostOrder')
                ->willReturnCallback(function (PostOrderRequest $request) use (&$posted_orders): UnaryCall {
                    $posted_orders[] = [$request->getInstrumentId(), $request->getQuantity()];
                    $response = (new PostOrderResponse())
                        ->setOrderId('limit-new-' . count($posted_orders))
                        ->setExecutionReportStatus(OrderExecutionReportStatus::EXECUTION_REPORT_STATUS_NEW)
                    ;

                    return $this->brokerCall($response);
                })
            ;
        } else {
            $orders->expects(static::never())->method('PostOrder');
        }

        $cache = Yii::$app->cache;
        $cache->flush();

        try {
            if (isset($active_fills)) {
                $remember_order = new ReflectionMethod(RebalanceController::class, 'rememberBuyOrder');
                $remember_order->invoke(null, $account, $strategy, $mode, 'share', $share_a, 3, 'limit-existing-a');
            }

            $this->withBroker($orders, $instruments, $market, $portfolio, function (RebalanceOrderProbe $controller) use (
                $account,
                $strategy,
                $mode,
                $buy_other_share,
                $expected_orders,
                &$posted_orders
            ): void {
                $targets = $buy_other_share ? ['A' => 10, 'B' => 1] : ['A' => 10];
                $controller->buy($account, $strategy, $mode, 'share', $targets);

                if ($buy_other_share) {
                    static::assertSame([['LIMIT-FIGI-B', 1]], $posted_orders);
                    $controller->buy($account, $strategy, $mode, 'share', $targets);
                }

                static::assertSame($expected_orders, $posted_orders);
            });
        } finally {
            $cache->flush();
        }
    }

    /**
     * Проверяет очистку реестра, порядок отмены и цену покупки у брокера.
     *
     * @dataProvider modeChanges
     *
     * @param string $previous_mode Прежняя ветка стратегии
     * @param string $previous_type Тип бумаги в прежней ветке
     * @param string $mode Текущая ветка стратегии
     * @param string $type Тип бумаги в текущей ветке
     * @param float $quote_price Целевая котировка по стакану
     * @param float $order_price Ожидаемая цена покупки в валюте расчётов
     */
    #[DataProvider('modeChanges')]
    public function testReleasesOldestOwnOrdersAndPrunesMissingOrders(
        string $previous_mode,
        string $previous_type,
        string $mode,
        string $type,
        float $quote_price,
        float $order_price
    ): void
    {
        $account = TIAccount::create('test-account');
        $strategy = 'test-strategy';
        $cache = Yii::$app->cache;

        $cache->flush();

        $registry_key_method = new ReflectionMethod(RebalanceController::class, 'buyOrderRegistryKey');
        $registry_key = $registry_key_method->invoke(null, $account, $strategy);
        $other_registry_key = $registry_key_method->invoke(null, $account, 'other-strategy');

        $index = [];

        foreach (['newest' => 5, 'second' => 10, 'oldest' => 15, 'filled' => 20] as $id => $age) {
            $key = $registry_key . ':' . $id;
            $index[$key] = $id;
            $cache->set($key, [
                'account_id' => $account->accountId,
                'strategy_alias' => $strategy,
                'mode' => $previous_mode,
                'instrument_type' => $previous_type,
                'figi' => 'FIGI-' . $id,
                'lots' => 5,
                'order_id' => $id,
                'placed_at' => microtime(true) - $age,
            ], 86400);
        }

        $cache->set($registry_key, $index, 86400);
        $cache->set($other_registry_key, [$other_registry_key . ':other' => 'other'], 86400);
        $cache->set($other_registry_key . ':other', ['order_id' => 'other'], 86400);

        $active_orders = [];

        foreach (['newest', 'other', 'manual', 'second', 'oldest'] as $id) {
            $active_orders[] = (new OrderState())
                ->setOrderId($id)
                ->setFigi('FIGI-' . $id)
                ->setLotsRequested(5)
                ->setLotsExecuted($id === 'oldest' ? 2 : 0)
                ->setExecutionReportStatus($id === 'oldest'
                    ? OrderExecutionReportStatus::EXECUTION_REPORT_STATUS_PARTIALLYFILL
                    : OrderExecutionReportStatus::EXECUTION_REPORT_STATUS_NEW)
            ;
        }

        $nominal = (new MoneyValue())
            ->setUnits(1000)
            ->setCurrency('rub')
        ;
        $instrument = $type === 'bond' ? (new Bond())->setNominal($nominal) : new Share();
        $instrument
            ->setTicker('TARGET')
            ->setFigi('TARGET-FIGI')
            ->setLot(1)
            ->setMinPriceIncrement(QuotationHelper::toQuotation(0.01))
            ->setTradingStatus(SecurityTradingStatus::SECURITY_TRADING_STATUS_NORMAL_TRADING)
            ->setApiTradeAvailableFlag(true)
            ->setBuyAvailableFlag(true)
        ;

        $instruments = $this->createMock(InstrumentsProvider::class);
        $instruments->expects(static::once())
            ->method($type . 'ByTicker')
            ->with('TARGET')
            ->willReturn($instrument)
        ;

        $market = $this->createMock(MarketDataProvider::class);
        $market->expects(static::exactly(3))
            ->method('getOrderbookTopPrices')
            ->willReturn([
                'ask' => QuotationHelper::toQuotation($quote_price + 0.01),
                'bid' => QuotationHelper::toQuotation($quote_price - 0.01),
            ])
        ;

        $cash = 100.0;
        $portfolio = $this->createMock(PortfolioProvider::class);
        $portfolio->expects(static::exactly(3))
            ->method('getPortfolioMoney')
            ->willReturnCallback(static function () use (&$cash): array {
                return ['rub' => ['available' => Price::createFromDecimal($cash)]];
            })
        ;
        $portfolio->expects(static::exactly(3))
            ->method('getPortfolioPositions')
            ->willReturn([])
        ;

        $cancelled = [];
        $orders = $this->getMockBuilder(OrdersServiceClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['GetOrders', 'CancelOrder', 'PostOrder'])
            ->getMock()
        ;
        $orders->expects(static::once())
            ->method('GetOrders')
            ->willReturn($this->brokerCall((new GetOrdersResponse())->setOrders($active_orders)))
        ;
        $orders->expects(static::exactly(2))
            ->method('CancelOrder')
            ->willReturnCallback(function (CancelOrderRequest $request) use (&$cancelled, &$cash): UnaryCall {
                $cancelled[] = $request->getOrderId();
                $cash += $request->getOrderId() === 'oldest' ? 100 : 400;

                return $this->brokerCall(new CancelOrderResponse());
            })
        ;
        $orders->expects(static::once())
            ->method('PostOrder')
            ->willReturnCallback(function (PostOrderRequest $request) use (&$cancelled, $order_price): UnaryCall {
                static::assertSame(['oldest', 'second'], $cancelled);
                static::assertSame('TARGET-FIGI', $request->getInstrumentId());
                static::assertSame(1, $request->getQuantity());
                static::assertSame($order_price, QuotationHelper::toDecimal($request->getPrice()));

                $response = (new PostOrderResponse())
                    ->setOrderId('new-order')
                    ->setExecutionReportStatus(OrderExecutionReportStatus::EXECUTION_REPORT_STATUS_NEW)
                ;

                return $this->brokerCall($response);
            })
        ;

        try {
            $this->withBroker($orders, $instruments, $market, $portfolio, static function (RebalanceOrderProbe $controller) use (
                $account,
                $strategy,
                $mode,
                $type,
                $cache,
                $registry_key,
                $other_registry_key
            ): void {
                $controller->buy($account, $strategy, $mode, $type, ['TARGET' => 1]);
                static::assertSame(2, $controller->pauses);
                static::assertFalse($cache->get($registry_key . ':filled'));
                static::assertArrayNotHasKey($registry_key . ':filled', $cache->get($registry_key));
                static::assertIsArray($cache->get($registry_key . ':newest'));
                static::assertIsArray($cache->get($other_registry_key . ':other'));

                $order_key = $registry_key . ':new-order';
                $record = $cache->get($order_key);
                $placed_at = $record['placed_at'];
                static::assertSame([
                    'account_id' => $account->accountId,
                    'strategy_alias' => $strategy,
                    'mode' => $mode,
                    'instrument_type' => $type,
                    'figi' => 'TARGET-FIGI',
                    'lots' => 1,
                    'order_id' => 'new-order',
                    'placed_at' => $placed_at,
                ], $record);
                $cached_values = (new ReflectionProperty(ArrayCache::class, '_cache'))->getValue($cache);
                static::assertEqualsWithDelta($placed_at + 86400, $cached_values[$cache->buildKey($order_key)][1], 1.0);
            });
        } finally {
            $cache->flush();
        }
    }

    /**
     * Подставляет ответы брокера и восстанавливает провайдеры после сценария.
     *
     * @param OrdersServiceClient $orders Клиент для операций с заявками
     * @param InstrumentsProvider $instruments Справочник инструментов
     * @param MarketDataProvider $market Источник котировок
     * @param PortfolioProvider $portfolio Источник позиций и средств
     * @param callable(RebalanceOrderProbe): void $scenario Сценарий проверки
     */
    protected function withBroker(
        OrdersServiceClient $orders,
        InstrumentsProvider $instruments,
        MarketDataProvider $market,
        PortfolioProvider $portfolio,
        callable $scenario
    ): void
    {
        $factory = $this->getMockBuilder(TinkoffClientsFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrdersServiceClient'])
            ->getMock()
        ;
        $factory->expects(static::atLeastOnce())
            ->method('getOrdersServiceClient')
            ->willReturn($orders)
        ;

        $clients = new ReflectionProperty(TIServices::class, '_api_clients');
        $providers = new ReflectionProperty(TIServices::class, '_providers');
        $previous_clients = $clients->getValue();
        $previous_providers = $providers->getValue();

        $clients->setValue(null, ['test' => $factory]);
        $providers->setValue(null, ['test' => [
            'instruments' => $instruments,
            'marketdata' => $market,
            'portfolio' => $portfolio,
        ]]);

        ob_start();

        try {
            $scenario(new RebalanceOrderProbe('rebalance-test', Yii::$app));
        } finally {
            ob_end_clean();
            $clients->setValue(null, $previous_clients);
            $providers->setValue(null, $previous_providers);
        }
    }

    /**
     * Создаёт доступный к покупке инструмент с лотом в одну бумагу.
     *
     * @param string $ticker Тикер тестового инструмента
     * @param string $type Тип инструмента
     *
     * @return Bond|Share Инструмент с уникальным FIGI
     */
    protected function buyableInstrument(string $ticker, string $type = 'share'): Bond|Share
    {
        $nominal = (new MoneyValue())
            ->setUnits(1000)
            ->setCurrency('rub')
        ;
        $instrument = $type === 'bond' ? (new Bond())->setNominal($nominal) : new Share();

        return $instrument
            ->setTicker($ticker)
            ->setFigi('LIMIT-FIGI-' . $ticker)
            ->setLot(1)
            ->setMinPriceIncrement(QuotationHelper::toQuotation(0.01))
            ->setTradingStatus(SecurityTradingStatus::SECURITY_TRADING_STATUS_NORMAL_TRADING)
            ->setApiTradeAvailableFlag(true)
            ->setBuyAvailableFlag(true)
        ;
    }

    /**
     * Возвращает ответ брокера об успешном выставлении заявки.
     *
     * @param string $order_id Биржевой идентификатор
     *
     * @return PostOrderResponse Ответ об активной заявке
     */
    protected function acceptedOrder(string $order_id): PostOrderResponse
    {
        return (new PostOrderResponse())
            ->setOrderId($order_id)
            ->setExecutionReportStatus(OrderExecutionReportStatus::EXECUTION_REPORT_STATUS_NEW)
        ;
    }

    /**
     * Возвращает имитацию успешного RPC брокера с заданным ответом.
     *
     * @param object $response Ответ брокера
     *
     * @return UnaryCall Вызов с подготовленным результатом
     */
    protected function brokerCall(object $response): UnaryCall
    {
        $call = $this->getMockBuilder(UnaryCall::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['wait'])
            ->getMock()
        ;
        $call->expects(static::once())
            ->method('wait')
            ->willReturn([$response, (object) ['code' => 0]])
        ;

        return $call;
    }
}

/**
 * Запускает торговую итерацию с фиксированным окном и без реального ожидания.
 */
final class RebalanceOrderProbe extends RebalanceController
{
    /**
     * @var int Количество пауз после операций брокера
     */
    public int $pauses = 0;

    /**
     * @var bool Признак форсированного окна в текущем сценарии
     */
    protected static bool $forceBuy = false;

    /**
     * Запускает один цикл по заданным целевым позициям.
     *
     * @param TIAccount $account Тестовый брокерский счёт
     * @param string $strategy Алиас тестовой стратегии
     * @param string $mode Ветка стратегии
     * @param string $type Тип инструмента
     * @param array<string, int> $targets Целевое количество бумаг по тикерам
     * @param bool $force_buy Признак форсированного окна
     * @param string|null $parking_ticker Тикер денежного фонда
     */
    public function buy(
        TIAccount $account,
        string $strategy,
        string $mode,
        string $type,
        array $targets,
        bool $force_buy = false,
        ?string $parking_ticker = null
    ): void
    {
        static::$forceBuy = $force_buy;

        try {
            $this->processBuyIteration($account, $strategy, $mode, $type, $targets, $parking_ticker);
        } finally {
            static::$forceBuy = false;
        }
    }

    /**
     * @inheritDoc
     */
    protected function waitForOrderSettlement(): void
    {
        ++$this->pauses;
    }

    /**
     * @inheritDoc
     */
    protected static function strategyWorkType(): array
    {
        return [!static::$forceBuy, static::$forceBuy];
    }
}
