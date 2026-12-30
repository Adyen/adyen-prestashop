<?php

namespace AdyenPayment\Classes\Services\Integration;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Adyen\Core\BusinessLogic\AdminAPI\AdminAPI;
use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Exceptions\InvalidCurrencyCode;
use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Amount;
use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Currency as AdyenCurrency;
use Adyen\Core\BusinessLogic\Domain\Integration\Order\OrderService as OrderServiceInterface;
use Adyen\Core\BusinessLogic\Domain\TransactionHistory\Repositories\TransactionHistoryRepository;
use Adyen\Core\BusinessLogic\Domain\Webhook\Models\Webhook;
use Adyen\Core\BusinessLogic\Domain\Webhook\Services\OrderStatusProvider;
use Adyen\Core\Infrastructure\Logger\Logger;
use Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException;
use Adyen\Core\Infrastructure\Utility\TimeProvider;
use Adyen\Webhook\EventCodes;
use Adyen\Webhook\PaymentStates;
use AdyenPayment\Classes\Services\RefundHandler;
use AdyenPayment\Classes\Version\Contract\VersionHandler;
use PrestaShop\PrestaShop\Adapter\Entity\Currency;

/**
 * Class OrderService.
 */
class OrderService implements OrderServiceInterface
{
    /**
     * @var TransactionHistoryRepository
     */
    private $transactionHistoryRepository;

    /**
     * @var VersionHandler
     */
    private $versionHandler;

    /**
     * @var OrderStatusProvider
     */
    private $orderStatusProvider;

    /**
     * @param TransactionHistoryRepository $transactionLogRepository
     * @param VersionHandler $versionHandler
     * @param OrderStatusProvider $orderStatusProvider
     */
    public function __construct(TransactionHistoryRepository $transactionLogRepository, VersionHandler $versionHandler, OrderStatusProvider $orderStatusProvider)
    {
        $this->transactionHistoryRepository = $transactionLogRepository;
        $this->versionHandler = $versionHandler;
        $this->orderStatusProvider = $orderStatusProvider;
    }

    /**
     * @param string $merchantReference
     *
     * @return bool
     */
    public function cartExists(string $merchantReference): bool
    {
        $cart = new \Cart((int) $merchantReference);

        return \Validate::isLoadedObject($cart) && $cart->id;
    }

    /**
     * @param string $merchantReference
     *
     * @return bool
     *
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     * @throws \Exception
     */
    public function orderExists(string $merchantReference): bool
    {
        $cart = new \Cart((int) $merchantReference);
        $idOrder = (int) $this->getIdByCartId((int) $merchantReference);
        $order = new \Order($idOrder);

        if (!$cart->orderExists()
            || !$this->transactionHistoryRepository->getTransactionHistory($merchantReference)) {
            throw new \Exception('Order with cart ID: ' . $merchantReference . ' still not created.');
        }

        if (!isset($order->current_state) || (int) $order->current_state === 0) {
            $orderCreationTime = new \DateTime($order->date_add);
            $now = TimeProvider::getInstance()->getCurrentLocalTime();
            $passedTimeSinceOrderCreation = $now->getTimestamp() - $orderCreationTime->getTimestamp();
            throw new \Exception('Order with cart ID:' . $merchantReference . ' can not be updated, because order is still not initialized. Order is not in initial state after ' . $passedTimeSinceOrderCreation . ' seconds since its creation.');
        }

        if ($order->module !== 'adyenofficial') {
            return false;
        }

        return true;
    }

    /**
     * @param Webhook $webhook
     * @param string $statusId
     *
     * @return void
     *
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     * @throws InvalidCurrencyCode
     * @throws RepositoryClassException
     * @throws \Exception
     */
    public function updateOrderStatus(Webhook $webhook, string $statusId): void
    {
        $idOrder = (int) $this->getIdByCartId((int) $webhook->getMerchantReference());

        if (!$idOrder) {
            throw new \Exception('Order for cart id: ' . $webhook->getMerchantReference() . ' could not be found.');
        }
        $order = new \Order($idOrder);
        $this->setTimezone($order->id_shop);

        if (!$this->isPaidAmountValid($webhook, $order)) {
            return;
        }

        if ((int) $statusId && (int) $statusId !== (int) $order->current_state) {
            $this->changeOrderState($idOrder, (int) $statusId);
        }

        if ($webhook->getEventCode() === EventCodes::REFUND && $webhook->isSuccess()) {
            RefundHandler::handleAdyenSuccessRefund($order, $webhook->getAmount()->getPriceInCurrencyUnits());
        }

        if ($webhook->getEventCode() === EventCodes::REFUND && !$webhook->isSuccess()) {
            RefundHandler::handleAdyenFailRefund($order, $webhook->getAmount()->getPriceInCurrencyUnits());
        }
    }

    /**
     * @param string $merchantReference
     *
     * @return string
     */
    public function getOrderCurrency(string $merchantReference): string
    {
        $cart = new \Cart((int) $merchantReference);

        return (new Currency($cart->id_currency))->iso_code;
    }

    /**
     * @param string $merchantReference
     *
     * @return string
     */
    public function getOrderUrl(string $merchantReference): string
    {
        return $this->versionHandler->getOrderUrl($merchantReference);
    }

    /**
     * @param Webhook $webhook
     *
     * @return void
     *
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     */
    public function updateOrderPayment(Webhook $webhook): void
    {
        $idOrder = (int) $this->getIdByCartId((int) $webhook->getMerchantReference());

        if (!$idOrder) {
            return;
        }

        $order = new \Order($idOrder);
        $adyenModule = \Module::getInstanceByName('adyenofficial');

        if ($order->module !== $adyenModule->name) {
            $order->module = $adyenModule->name;
            $order->payment = $adyenModule->displayName;

            $order->update();
        }
    }

    /**
     * @param string $merchantReference
     *
     * @return Amount
     *
     * @throws InvalidCurrencyCode
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     */
    public function getOrderAmount(string $merchantReference): Amount
    {
        $idOrder = (int) $this->getIdByCartId((int) $merchantReference);
        $order = new \Order($idOrder);
        $currency = new Currency($order->id_currency);

        return Amount::fromFloat((float) $order->getOrdersTotalPaid(),
            AdyenCurrency::fromIsoCode($currency->iso_code));
    }

    /**
     * @param Webhook $webhook
     *
     * @return bool
     *
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     */
    public function createOrderFromWebhook(Webhook $webhook): bool
    {
        $cart = new \Cart((int) $webhook->getMerchantReference());

        if ($cart->orderExists()) {
            return true;
        }

        $orderStatusMap = AdminAPI::get()->orderMappings((string) $cart->id_shop)->getOrderStatusMap();
        if (!$orderStatusMap->isSuccessful()) {
            return false;
        }

        $inProgressPaymentId = $orderStatusMap->toArray()['inProgress'];
        /** @var \AdyenOfficial $module */
        $module = \Module::getInstanceByName('adyenofficial');

        try {
            $success = $module->validateOrder(
                $cart->id,
                (int) $inProgressPaymentId,
                $webhook->getAmount()->getPriceInCurrencyUnits(),
                $module->displayName,
                null,
                [],
                null,
                true,
                $cart->secure_key
            );
        } catch (\Exception $e) {
            Logger::logError('Adyen plugin failed to create order with cart id: ' .
                $webhook->getMerchantReference() . ' ,from webhook. Exception' . $e->getMessage()
            );

            $success = false;
        }

        return $success;
    }

    /**
     * Checks the paid amount before the order status is changed. An order that is not fully paid is moved to the
     * status mapped to failed payments.
     *
     * @param Webhook $webhook
     * @param \Order $order
     *
     * @return bool
     *
     * @throws \Exception
     */
    private function isPaidAmountValid(Webhook $webhook, \Order $order): bool
    {
        if (in_array($webhook->getEventCode(), [EventCodes::REFUND, EventCodes::CANCELLATION], true)) {
            return true;
        }

        $orderAmount = $this->getOrderAmount($webhook->getMerchantReference());
        $webhookValue = $webhook->getAmount()->getCurrency()->equal($orderAmount->getCurrency()) ?
            $webhook->getAmount()->getValue() : 0;
        $authorizedValue = $this->getAuthorizedValue($webhook->getMerchantReference(), $orderAmount->getCurrency());
        $underpaidStateIds = $this->getUnderpaidStateIds($order);

        if (in_array((int) $order->current_state, $underpaidStateIds, true)) {
            return in_array($orderAmount->getValue(), [$webhookValue, $authorizedValue], true);
        }

        // The amount was already covered when the order got the paid status, so a difference comes from a later change
        // of the order in the back office.
        if ((int) $order->current_state === (int) $this->orderStatusProvider->getOrderStatus(PaymentStates::STATE_PAID)) {
            return true;
        }

        // Later events can have a different amount, for example a partial capture or an order edited by the merchant.
        if (!$webhook->isSuccess()
            || !in_array($webhook->getEventCode(), [EventCodes::AUTHORISATION, EventCodes::ORDER_CLOSED], true)
            || max($webhookValue, $authorizedValue) >= $orderAmount->getValue()
        ) {
            return true;
        }

        $message = 'Paid amount does not cover the total of the order with ID: ' . $order->id . '.';
        $failedStateId = $this->getNotPaidStateId($underpaidStateIds);

        if (!$failedStateId) {
            Logger::logError($message . ' Status for failed payments is not available.', 'Integration');

            return false;
        }

        Logger::logWarning($message, 'Integration');
        $this->changeOrderState((int) $order->id, $failedStateId);

        return false;
    }

    /**
     * Returns the first status that is not a paid one, or 0 if there is none. PrestaShop registers a payment for the
     * missing amount when an order gets a paid status.
     *
     * @param int[] $stateIds
     *
     * @return int
     */
    private function getNotPaidStateId(array $stateIds): int
    {
        $notPaidStateIds = array_filter($stateIds, static function (int $stateId) {
            return !(new \OrderState($stateId))->paid;
        });

        return (int) reset($notPaidStateIds);
    }

    /**
     * Returns the sum of all successful authorisations that are not cancelled, in minor units.
     *
     * TransactionHistory::getAuthorizedAmount is not used because it starts from the last authorisation and skips the
     * previous ones of a partial payment.
     *
     * @param string $merchantReference
     * @param AdyenCurrency $currency
     *
     * @return int
     */
    private function getAuthorizedValue(string $merchantReference, AdyenCurrency $currency): int
    {
        $transactionHistory = $this->transactionHistoryRepository->getTransactionHistory($merchantReference);
        if (!$transactionHistory) {
            return 0;
        }

        $references = $transactionHistory->getAuthorizationPspReferences();
        $items = $transactionHistory->collection()
            ->filterAllByEventCode(EventCodes::AUTHORISATION)
            ->filterAllByStatus(true)
            ->getAll();

        $value = 0;
        foreach ($items as $item) {
            if ($item->getAmount()->getCurrency()->equal($currency)
                && (!$references || in_array($item->getPspReference(), $references, true))
            ) {
                $value += $item->getAmount()->getValue();
            }
        }

        return $value;
    }

    /**
     * Returns IDs of the statuses of an order that is not fully paid: the one mapped to failed payments and the one
     * PrestaShop sets when the order is created.
     *
     * @param \Order $order
     *
     * @return int[]
     *
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     */
    private function getUnderpaidStateIds(\Order $order): array
    {
        $stateIds = [
            (int) $this->orderStatusProvider->getOrderStatus(PaymentStates::STATE_FAILED),
            (int) \Configuration::get('PS_OS_ERROR', null, null, $order->id_shop),
        ];

        return array_values(array_unique(array_filter($stateIds, static function (int $stateId) {
            return $stateId > 0 && \Validate::isLoadedObject(new \OrderState($stateId));
        })));
    }

    /**
     * @param int $idOrder
     * @param int $statusId
     *
     * @return void
     *
     * @throws \Exception
     */
    private function changeOrderState(int $idOrder, int $statusId): void
    {
        $history = new \OrderHistory();
        $history->id_order = $idOrder;
        $history->id_employee = 0;
        $history->changeIdOrderState($statusId, $idOrder, true);
        $history->add();
        $updatedState = $this->getOrderCurrentState($idOrder);
        if ((int) $updatedState !== $statusId) {
            throw new \Exception('Order status update failed for order with ID: ' . $idOrder . '. Adyen tried to change order state id to ' . $statusId . ' but PrestaShop API failed to update order to desired status. ');
        }
    }

    /**
     * This function must be used for fetching order id from cart because PrestaShop function: Order::getByCartId won't
     * work for multistore.
     *
     * @param int $cartId
     *
     * @return false|string|null
     *
     * @throws \PrestaShopException
     */
    private function getIdByCartId(int $cartId)
    {
        return \Db::getInstance()->getValue(
            '
                                 SELECT `id_order`
                                 FROM `' . _DB_PREFIX_ . "orders`
                                 WHERE `id_cart` = '" . $cartId . "'
                                 "
        );
    }

    /**
     * Gets current order status for order with id provided as parameter.
     *
     * @param int $orderId
     *
     * @return false|string|null
     *
     * @throws \PrestaShopException
     */
    private function getOrderCurrentState(int $orderId)
    {
        return \Db::getInstance()->getValue(
            '
                                 SELECT `current_state`
                                 FROM `' . _DB_PREFIX_ . "orders`
                                 WHERE `id_order` = '" . $orderId . "'
                                 "
        );
    }

    /**
     * @param int $storeId
     *
     * @return void
     */
    private function setTimezone(int $storeId): void
    {
        $shop = new \Shop($storeId);

        @date_default_timezone_set(
            \Configuration::get(
                'PS_TIMEZONE',
                null,
                $shop->id_shop_group,
                $shop->id,
                \Configuration::get('PS_TIMEZONE')
            )
        );
    }
}
