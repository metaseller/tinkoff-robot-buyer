<?php

use app\commands\BaseController;
use app\models\TIServices;
use Grpc\UnaryCall;
use Metaseller\TinkoffInvestApi2\helpers\QuotationHelper;
use Metaseller\TinkoffInvestApi2\providers\InstrumentsProvider;
use Metaseller\TinkoffInvestApi2\providers\MarketDataProvider;
use Metaseller\TinkoffInvestApi2\TinkoffClientsFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tinkoff\Invest\V1\Bond;
use Tinkoff\Invest\V1\MoneyValue;
use Tinkoff\Invest\V1\OrderDirection;
use Tinkoff\Invest\V1\OrdersServiceClient;
use Tinkoff\Invest\V1\PostOrderRequest;
use Tinkoff\Invest\V1\PostOrderResponse;
use Tinkoff\Invest\V1\SecurityTradingStatus;

/**
 * Проверяет цену лимитной заявки на облигацию в запросе брокеру.
 *
 * @see \app\commands\BaseController
 */
final class OrderRegressionTest extends TestCase
{
    /**
     * Возвращает сценарии покупки и продажи по стакану или по заданному лимиту.
     *
     * @return array<string, array{bool, float|null, float}> Направление, заданная цена и ожидаемая цена заявки
     */
    public static function bondOrders(): array
    {
        return [
            'buy ask converted to currency' => [true, null, 952.5],
            'sell bid in percent' => [false, null, 94.75],
            'buy explicit limit in currency' => [true, 955.0, 955.0],
            'sell explicit percent' => [false, 94.5, 94.5],
        ];
    }

    /**
     * Проверяет лимит, переданный в PostOrder.
     *
     * @dataProvider bondOrders
     *
     * @param bool $buy Признак покупки
     * @param float|null $limit Цена, заданная явно
     * @param float $expected Ожидаемая цена в запросе
     */
    #[DataProvider('bondOrders')]
    public function testBondOrderSendsExpectedLimitPrice(bool $buy, ?float $limit, float $expected): void
    {
        $nominal = (new MoneyValue())
            ->setUnits(1000)
            ->setCurrency('rub')
        ;
        $instrument = (new Bond())
            ->setTicker('TEST')
            ->setFigi('TEST-FIGI')
            ->setLot(1)
            ->setNominal($nominal)
            ->setMinPriceIncrement(QuotationHelper::toQuotation(0.01))
            ->setTradingStatus(SecurityTradingStatus::SECURITY_TRADING_STATUS_NORMAL_TRADING)
            ->setApiTradeAvailableFlag(true)
            ->setBuyAvailableFlag(true)
            ->setSellAvailableFlag(true)
        ;
        $instruments = $this->createMock(InstrumentsProvider::class);
        $instruments->expects(self::once())->method('bondByTicker')->willReturn($instrument);
        $market = $this->createMock(MarketDataProvider::class);
        $market->expects(self::once())->method('getOrderbookTopPrices')->willReturn([
            'ask' => QuotationHelper::toQuotation(95.25),
            'bid' => QuotationHelper::toQuotation(94.75),
        ]);
        $call = $this->getMockBuilder(UnaryCall::class)->disableOriginalConstructor()->onlyMethods(['wait'])->getMock();
        $call->expects(self::once())->method('wait')->willReturn([
            (new PostOrderResponse())->setOrderId('offline-order-id'), (object) ['code' => 0],
        ]);
        $orders = $this->getMockBuilder(OrdersServiceClient::class)->disableOriginalConstructor()->onlyMethods(['PostOrder'])->getMock();
        $orders->expects(self::once())->method('PostOrder')->with(self::callback(
            static function (PostOrderRequest $request) use ($expected, $buy): bool {
                self::assertSame($expected, QuotationHelper::toDecimal($request->getPrice()));
                self::assertSame('123456', $request->getAccountId());
                self::assertSame(2, $request->getQuantity());
                self::assertSame($buy ? OrderDirection::ORDER_DIRECTION_BUY : OrderDirection::ORDER_DIRECTION_SELL, $request->getDirection());
                self::assertSame(32, strlen($request->getOrderId()));
                return true;
            }
        ))->willReturn($call);
        $factory = $this->getMockBuilder(TinkoffClientsFactory::class)->disableOriginalConstructor()->onlyMethods(['getOrdersServiceClient'])->getMock();
        $factory->expects(self::once())->method('getOrdersServiceClient')->willReturn($orders);
        (new ReflectionProperty(TIServices::class, '_api_clients'))->setValue(null, ['test' => $factory]);
        (new ReflectionProperty(TIServices::class, '_providers'))->setValue(null, ['test' => [
            'instruments' => $instruments, 'marketdata' => $market,
        ]]);
        ob_start();
        try {
            (new ManualOrderProbe('offline-order', Yii::$app))->executeOrder($buy, $limit);
        } finally {
            ob_end_clean();
            (new ReflectionProperty(TIServices::class, '_api_clients'))->setValue(null, []);
            (new ReflectionProperty(TIServices::class, '_providers'))->setValue(null, []);
        }
    }
}

/**
 * Вызывает обработчик ручной покупки или продажи в тесте.
 */
final class ManualOrderProbe extends BaseController
{
    /**
     * Выставляет тестовую лимитную заявку по заданному направлению.
     *
     * @param bool $buy Признак покупки
     * @param float|null $price Лимит цены, если задан
     */
    public function executeOrder(bool $buy, ?float $price): void
    {
        if ($buy) {
            $this->buyTaskLogic('test-account', 'bond', 'TEST', 2, $price);
        } else {
            $this->sellTaskLogic('test-account', 'bond', 'TEST', 2, $price);
        }
    }
}
