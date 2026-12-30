<?php

namespace AdyenPayment\Tests\Services;

use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Amount;
use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Currency;
use Adyen\Core\BusinessLogic\Domain\GeneralSettings\Models\CaptureType;
use Adyen\Core\BusinessLogic\Domain\TransactionHistory\Models\HistoryItem;
use Adyen\Core\BusinessLogic\Domain\TransactionHistory\Models\TransactionHistory;
use Adyen\Core\BusinessLogic\Domain\TransactionHistory\Repositories\TransactionHistoryRepository;
use Adyen\Core\BusinessLogic\Domain\Webhook\Models\Webhook;
use Adyen\Core\BusinessLogic\Domain\Webhook\Services\OrderStatusProvider;
use Adyen\Webhook\EventCodes;
use Adyen\Webhook\PaymentStates;
use AdyenPayment\Classes\Bootstrap;
use AdyenPayment\Classes\Services\AdyenOrderStatusMapping;
use AdyenPayment\Classes\Services\Integration\OrderService;
use AdyenPayment\Classes\Version\Contract\VersionHandler;
use PHPUnit\Framework\TestCase;

/**
 * Class OrderServiceTest
 *
 * Every test runs in a database transaction that is rolled back at the end.
 */
class OrderServiceTest extends TestCase
{
    private const ORDER_TOTAL = 100.0;

    /**
     * @var \Order
     */
    private $order;

    /**
     * @var Currency
     */
    private $currency;

    /**
     * @var int
     */
    private $errorStateId;

    /**
     * @var int
     */
    private $paidStateId;

    /**
     * @var int
     */
    private $inProgressStateId;

    /**
     * {@inheritdoc}
     */
    public function setUp(): void
    {
        parent::setUp();
        Bootstrap::init();
        \Configuration::set('PS_MAIL_METHOD', 3);
        \Db::getInstance()->execute('START TRANSACTION');

        $this->errorStateId = (int) \Configuration::get('PS_OS_ERROR');
        $this->paidStateId = (int) \Configuration::get('PS_OS_PAYMENT');
        $this->inProgressStateId = (int) \Configuration::get('PS_OS_PREPARATION');
        $this->resetDefaultMapping();
        $this->order = $this->createOrder($this->inProgressStateId);
    }

    /**
     * {@inheritdoc}
     */
    public function tearDown(): void
    {
        \Db::getInstance()->execute('ROLLBACK');
        \Configuration::set('PS_OS_ERROR', $this->errorStateId);
        \Cache::clean('*');
        $this->resetDefaultMapping();
        parent::tearDown();
    }

    public function testFullyPaidOrderGetsPaidStatus(): void
    {
        $this->handle(EventCodes::AUTHORISATION, 10000);

        self::assertSame($this->paidStateId, $this->currentState());
    }

    public function testOverpaidOrderGetsPaidStatus(): void
    {
        $this->handle(EventCodes::AUTHORISATION, 10500);

        self::assertSame($this->paidStateId, $this->currentState());
    }

    /**
     * @dataProvider authorisationEvents
     */
    public function testUnderpaidOrderIsMovedToFailedStatus(string $eventCode): void
    {
        $this->handle($eventCode, 1000);

        self::assertSame($this->errorStateId, $this->currentState());
        self::assertSame(0, $this->paymentsCount());
    }

    public function authorisationEvents(): array
    {
        return [[EventCodes::AUTHORISATION], [EventCodes::ORDER_CLOSED]];
    }

    public function testUnderpaidOrderStaysInPaymentError(): void
    {
        $this->setCurrentState($this->errorStateId);
        $this->handle(EventCodes::ORDER_CLOSED, 1000);

        self::assertSame($this->errorStateId, $this->currentState());
    }

    public function testUnderpaidOrderStaysInRenamedPaymentError(): void
    {
        \Db::getInstance()->update(
            'order_state_lang',
            ['name' => 'Betaalfout'],
            'id_order_state = ' . $this->errorStateId
        );
        $this->setCurrentState($this->errorStateId);
        $this->handle(EventCodes::CAPTURE, 1000);

        self::assertSame($this->errorStateId, $this->currentState());
    }

    public function testUnderpaidOrderInNotLogableStatusIsMovedToFailedStatus(): void
    {
        $this->setCurrentState((int) \Configuration::get('PS_OS_BANKWIRE'));
        $this->handle(EventCodes::AUTHORISATION, 1000);

        self::assertSame($this->errorStateId, $this->currentState());
    }

    public function testUnderpaidOrderIsMovedToMappedFailedStatus(): void
    {
        $canceledStateId = (int) \Configuration::get('PS_OS_CANCELED');
        $this->handle(EventCodes::AUTHORISATION, 1000, [], $canceledStateId);

        self::assertSame($canceledStateId, $this->currentState());
    }

    public function testPaymentErrorIsRecognizedWhenFailedIsMappedToOtherStatus(): void
    {
        $this->setCurrentState($this->errorStateId);
        $this->handle(EventCodes::CAPTURE, 1000, [], (int) \Configuration::get('PS_OS_CANCELED'));

        self::assertSame($this->errorStateId, $this->currentState());
    }

    public function testPaymentErrorIsUsedWhenFailedIsMappedToPaidStatus(): void
    {
        $this->handle(EventCodes::AUTHORISATION, 1000, [], $this->paidStateId);

        self::assertSame($this->errorStateId, $this->currentState());
    }

    public function testStatusIsNotChangedWhenFailedStatusDoesNotExist(): void
    {
        \Configuration::set('PS_OS_ERROR', 0);
        $this->handle(EventCodes::AUTHORISATION, 1000, [], 0);

        self::assertSame($this->inProgressStateId, $this->currentState());
    }

    public function testPartialPaymentsAreSummed(): void
    {
        $history = [$this->authorisation('GIFT', 4000), $this->authorisation('CARD', 6000)];
        $this->handle(EventCodes::AUTHORISATION, 6000, $history);

        self::assertSame($this->paidStateId, $this->currentState());
    }

    public function testPartialPaymentsReleaseOrderFromPaymentError(): void
    {
        $this->setCurrentState($this->errorStateId);
        $history = [$this->authorisation('GIFT', 4000), $this->authorisation('CARD', 6000)];
        $this->handle(EventCodes::CAPTURE, 6000, $history);

        self::assertSame($this->paidStateId, $this->currentState());
    }

    public function testFailedAndCancelledAuthorisationsAreNotCounted(): void
    {
        $history = new TransactionHistory(
            (string) $this->order->id_cart,
            CaptureType::immediate(),
            0,
            $this->currency,
            null,
            [
                $this->authorisation('CANCELLED', 5000),
                $this->authorisation('FAILED', 5000, false),
                $this->authorisation('CARD', 5000),
            ]
        );
        $history->setAuthorizationPspReferences(['CARD']);
        $this->service($history, $this->errorStateId)
            ->updateOrderStatus($this->webhook(EventCodes::AUTHORISATION, 5000), (string) $this->paidStateId);

        self::assertSame($this->errorStateId, $this->currentState());
    }

    public function testPartialCaptureOfRegularOrderIsNotBlocked(): void
    {
        $this->handle(EventCodes::CAPTURE, 1000);

        self::assertSame($this->paidStateId, $this->currentState());
    }

    /**
     * @dataProvider authorisationEvents
     */
    public function testPaidOrderEditedByMerchantIsNotMovedToFailedStatus(string $eventCode): void
    {
        $this->setCurrentState($this->paidStateId);
        $this->handle($eventCode, 1000);

        self::assertSame($this->paidStateId, $this->currentState());
    }

    public function testCancellationIsNotChecked(): void
    {
        $this->setCurrentState($this->errorStateId);
        $canceledStateId = (int) \Configuration::get('PS_OS_CANCELED');
        $this->service($this->history([]), $this->errorStateId)
            ->updateOrderStatus($this->webhook(EventCodes::CANCELLATION, 1000), (string) $canceledStateId);

        self::assertSame($canceledStateId, $this->currentState());
    }

    public function testDefaultMappingWhenEnglishIsNotFirstLanguage(): void
    {
        $this->moveEnglishTo('en');
        $map = AdyenOrderStatusMapping::getDefaultOrderStatusMap();

        self::assertSame($this->paidStateId, (int) $map[PaymentStates::STATE_PAID]);
        self::assertSame($this->errorStateId, (int) $map[PaymentStates::STATE_FAILED]);
    }

    public function testDefaultFailedStatusWithoutEnglish(): void
    {
        \Db::getInstance()->update('order_state_lang', ['name' => 'Betaalfout'], 'id_order_state = ' . $this->errorStateId);
        $map = AdyenOrderStatusMapping::getDefaultOrderStatusMap();

        self::assertSame($this->errorStateId, (int) $map[PaymentStates::STATE_FAILED]);
    }

    /**
     * Adds a new language that takes over the English ISO code, while the first language gets other status names.
     */
    private function moveEnglishTo(string $isoCode): void
    {
        $db = \Db::getInstance();
        $table = _DB_PREFIX_ . 'order_state_lang';
        $englishId = (int) \Language::getIdByIso($isoCode, true);
        $newId = 1 + (int) $db->getValue('SELECT MAX(id_lang) FROM ' . _DB_PREFIX_ . 'lang');

        $db->execute(
            'INSERT INTO ' . $table . ' (id_order_state, id_lang, name, template) '
            . 'SELECT id_order_state, ' . $newId . ', name, template FROM ' . $table . ' WHERE id_lang = ' . $englishId
        );
        $db->execute('UPDATE ' . $table . ' SET name = CONCAT("NL ", name) WHERE id_lang = ' . $englishId);
        $db->execute('UPDATE ' . _DB_PREFIX_ . 'lang SET iso_code = "xx" WHERE id_lang = ' . $englishId);
        $db->insert('lang', [
            'id_lang' => $newId,
            'name' => 'English',
            'active' => 1,
            'iso_code' => $isoCode,
            'language_code' => 'en-us',
            'locale' => 'en-US',
            'date_format_lite' => 'm/d/Y',
            'date_format_full' => 'm/d/Y H:i:s',
            'is_rtl' => 0,
        ]);
        \Cache::clean('*');
    }

    private function handle(string $eventCode, int $amount, array $history = [], ?int $failedStateId = null): void
    {
        $this->service($this->history($history), $failedStateId ?? $this->errorStateId)
            ->updateOrderStatus($this->webhook($eventCode, $amount), (string) $this->paidStateId);
    }

    private function service(TransactionHistory $history, int $failedStateId): OrderService
    {
        $repository = $this->createMock(TransactionHistoryRepository::class);
        $repository->method('getTransactionHistory')->willReturn($history);
        $statusProvider = $this->createMock(OrderStatusProvider::class);
        $statusProvider->method('getOrderStatus')->willReturnCallback(function (string $state) use ($failedStateId) {
            return (string) ($state === PaymentStates::STATE_PAID ? $this->paidStateId : $failedStateId);
        });

        return new OrderService($repository, $this->createMock(VersionHandler::class), $statusProvider);
    }

    private function history(array $items): TransactionHistory
    {
        return new TransactionHistory(
            (string) $this->order->id_cart,
            CaptureType::immediate(),
            0,
            $this->currency,
            null,
            $items
        );
    }

    private function authorisation(string $pspReference, int $amount, bool $success = true): HistoryItem
    {
        return new HistoryItem(
            $pspReference,
            (string) $this->order->id_cart,
            EventCodes::AUTHORISATION,
            $success ? PaymentStates::STATE_PAID : PaymentStates::STATE_FAILED,
            '2026-01-01T00:00:00+00:00',
            $success,
            Amount::fromInt($amount, $this->currency),
            'visa',
            0,
            false
        );
    }

    private function webhook(string $eventCode, int $amount): Webhook
    {
        return new Webhook(
            Amount::fromInt($amount, $this->currency),
            $eventCode,
            '2026-01-01T00:00:00+00:00',
            '',
            'merchant',
            (string) $this->order->id_cart,
            'WEBHOOK',
            'visa',
            '',
            true,
            '',
            0,
            false,
            []
        );
    }

    private function createOrder(int $stateId): \Order
    {
        $db = \Db::getInstance();
        $address = $db->getRow('SELECT id_address, id_customer FROM ' . _DB_PREFIX_ . 'address WHERE id_customer > 0');
        $currency = new \Currency((int) \Configuration::get('PS_CURRENCY_DEFAULT'));
        \Context::getContext()->currency = $currency;
        $this->currency = Currency::fromIsoCode($currency->iso_code);

        $cart = new \Cart();
        $cart->id_currency = $currency->id;
        $cart->id_lang = (int) \Configuration::get('PS_LANG_DEFAULT');
        $cart->id_customer = (int) $address['id_customer'];
        $cart->id_address_delivery = $cart->id_address_invoice = (int) $address['id_address'];
        $cart->id_shop = 1;
        $cart->id_shop_group = 1;
        $cart->add();

        $order = new \Order();
        $order->id_cart = $cart->id;
        $order->id_currency = $cart->id_currency;
        $order->id_lang = $cart->id_lang;
        $order->id_customer = $cart->id_customer;
        $order->id_address_delivery = $cart->id_address_delivery;
        $order->id_address_invoice = $cart->id_address_invoice;
        $order->id_carrier = 0;
        $order->id_shop = 1;
        $order->id_shop_group = 1;
        $order->reference = \Order::generateReference();
        $order->secure_key = str_repeat('a', 32);
        $order->payment = 'Adyen';
        $order->module = 'adyenofficial';
        $order->conversion_rate = 1;
        $order->current_state = $stateId;
        $order->total_paid = $order->total_paid_tax_incl = $order->total_paid_tax_excl = self::ORDER_TOTAL;
        $order->total_products = $order->total_products_wt = self::ORDER_TOTAL;
        $order->total_paid_real = 0;
        $order->add();

        return $order;
    }

    private function setCurrentState(int $stateId): void
    {
        \Db::getInstance()->update('orders', ['current_state' => $stateId], 'id_order = ' . (int) $this->order->id);
        \Cache::clean('*');
    }

    private function currentState(): int
    {
        return (int) \Db::getInstance()->getValue(
            'SELECT current_state FROM ' . _DB_PREFIX_ . 'orders WHERE id_order = ' . (int) $this->order->id,
            false
        );
    }

    private function paymentsCount(): int
    {
        return (int) \Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM ' . _DB_PREFIX_ . 'order_payment WHERE order_reference = "'
            . pSQL($this->order->reference) . '"',
            false
        );
    }

    private function resetDefaultMapping(): void
    {
        AdyenOrderStatusMapping::$statusMap = null;
        AdyenOrderStatusMapping::$prestaMap = null;
    }
}
