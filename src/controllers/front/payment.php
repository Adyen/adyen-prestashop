<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

use Adyen\Core\BusinessLogic\CheckoutAPI\CheckoutAPI;
use Adyen\Core\BusinessLogic\CheckoutAPI\PartialPayment\Request\StartPartialTransactionsRequest;
use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Exceptions\InvalidPaymentMethodCodeException;
use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Amount;
use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Currency;
use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\PaymentMethodCode;
use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\ShopperReference;
use Adyen\Core\Infrastructure\Logger\Logger;
use Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException;
use Adyen\Core\Infrastructure\ServiceRegister;
use AdyenPayment\Classes\Bootstrap;
use AdyenPayment\Classes\Services\Integration\CustomerService;
use AdyenPayment\Classes\Services\PayPalGuestExpressCheckoutService;
use AdyenPayment\Classes\Utility\AdyenPrestaShopUtility;
use AdyenPayment\Classes\Utility\SessionService;
use AdyenPayment\Classes\Utility\Url;
use AdyenPayment\Controllers\PaymentController;
use Currency as PrestaCurrency;

/**
 * Class AdyenOfficialPaymentModuleFrontController
 */
class AdyenOfficialPaymentModuleFrontController extends PaymentController
{
    /** @var string File name for translation contextualization */
    public const FILE_NAME = 'AdyenOfficialPaymentModuleFrontController';

    /**
     * @throws RepositoryClassException
     */
    public function __construct()
    {
        parent::__construct();

        Bootstrap::init();
    }

    /**
     * @throws PrestaShopException
     */
    public function initContent()
    {
        parent::initContent();

        if ($this->isHummigbirdTheme()) {
            $this->setTemplate('module:adyenofficial/views/templates/front/adyen-additional-details-hummingbird.tpl');

            return;
        }

        $this->setTemplate('module:adyenofficial/views/templates/front/adyen-additional-details.tpl');
    }

    /**
     * @return void
     *
     * @throws Exception
     */
    public function postProcess()
    {
        $data = Tools::getAllValues();
        $additionalData = SessionService::get('stateData', true);
        $additionalData = is_array($additionalData) ? $additionalData : [];
        $giftCardsData = SessionService::get('giftCardsData', false);
        $giftCardsData = is_array($giftCardsData) ? $giftCardsData : [];

        $isAjax = $this->isAjaxRequest();
        $type = $isAjax ? ($additionalData['paymentMethod']['type'] ?? '') : ($data['adyen-type'] ?? '');

        if ($isAjax && $type === '') {
            AdyenPrestaShopUtility::die400(['message' => 'Payment method state data is missing.']);
        }

        if (!$isAjax) {
            $additionalData = $this->getStateDataForSelectedPaymentMethod($additionalData, $type, $data);
        }

        $data['adyen-additional-data'] = json_encode($additionalData);

        $cart = $this->context->cart;

        // FrontController::init replaces a cart that already has an order with an empty one, so a submit that arrives
        // after the first one created the order ends here.
        if (!$cart->nbProducts()) {
            $this->handleEmptyCart();
        }

        // A submit that arrives before the first one created the order waits for the session lock above, so the
        // order of the first submit exists by now.
        if ($cart->orderExists()) {
            $this->handleExistingOrder($cart);
        }

        $customer = $this->context->customer;

        $customerEmail = array_key_exists('adyenEmail', $data) ?
            str_replace(['"', "'"], '', $data['adyenEmail']) : '';
        /** @var CustomerService $customerService */
        $customerService = ServiceRegister::getService(CustomerService::class);
        if ($customerEmail !== '') {
            $customer = $customerService->createAndLoginCustomer($customerEmail, $data);
        } elseif (PaymentMethodCode::payPal()->equals($type)) {
            $payPalGuestExpressCheckoutService = new PayPalGuestExpressCheckoutService();
            $payPalGuestExpressCheckoutService
                ->startGuestPayPalPaymentTransaction($cart, $this->getOrderTotal($cart, $type), $data, $giftCardsData);
        }

        if (!$customer->id) {
            AdyenPrestaShopUtility::die400(['message' => 'Customer is undefined.']);
        }

        if (!empty($data['adyenBillingAddress'])) {
            $cart = $customerService->setCustomerAddresses($customer, $data, $cart);
        }

        if (count($cart->getAddressCollection()) === 0) {
            $this->handleNotSuccessfulPayment(self::FILE_NAME);
        }

        $currency = new PrestaCurrency($cart->id_currency);

        try {
            $partialTransactionsResponse = CheckoutAPI::get()->partialPaymentRequest((string) $cart->id_shop)
                ->startPartialTransactions(
                    new StartPartialTransactionsRequest(
                        (string) $cart->id,
                        Currency::fromIsoCode($currency->iso_code ?? 'EUR'),
                        Url::getFrontUrl(
                            'paymentredirect',
                            ['adyenMerchantReference' => $cart->id, 'adyenPaymentType' => $type]
                        ),
                        $this->getOrderTotal($cart, $type),
                        $type,
                        $giftCardsData,
                        $additionalData,
                        [],
                        $this->getShopperReferenceFromCart($cart)
                    )
                );

            if (!$partialTransactionsResponse->isSuccessful()) {
                $this->handleNotSuccessfulPayment(self::FILE_NAME, $this->getUnsuccessfulUrl());
            }

            $amount = Amount::fromFloat(
                $this->getOrderTotal($cart, $type),
                Currency::fromIsoCode($currency->iso_code ?? 'EUR')
            );

            if (!$partialTransactionsResponse->isAdditionalActionRequired()) {
                SessionService::get('giftCardsData');
                $this->handleSuccessfulPaymentWithoutAdditionalData($type, $cart, $amount);
            }

            $this->handleSuccessfulPaymentWithAdditionalData(
                $partialTransactionsResponse->getLatestTransactionResponse(),
                $type,
                $cart,
                $amount
            );

            $this->context->smarty->assign(
                [
                    'action' => json_encode($partialTransactionsResponse->getLatestTransactionResponse()->getAction()),
                    'paymentRedirectActionURL' => Url::getFrontUrl(
                        'paymentredirect',
                        ['adyenMerchantReference' => $cart->id, 'adyenPaymentType' => $type]
                    ),
                    'checkoutConfigUrl' => Url::getFrontUrl('paymentconfig'),
                    'checkoutUrl' => $this->context->link->getPageLink('order', $this->ssl, null),
                    'displayCancelButton' => $this->isCancelButtonSupported($type),
                ]
            );
        } catch (Throwable $e) {
            Logger::logError(
                'Adyen failed to create order from Cart with ID: ' . $cart->id . ' Reason: ' . $e->getMessage()
            );
            $message = $this->module->l('Your payment could not be processed, please resubmit order.', self::FILE_NAME);
            $this->errors[] = $message;
            $this->redirectWithNotifications(Context::getContext()->link->getPageLink('order'));
        }
    }

    /**
     * The session keeps the state data of the last component that saved it, which can belong to another payment
     * method or to a newly entered payment method of the same type as the selected stored one.
     *
     * @param array $stateData
     * @param string $type
     * @param array $data
     *
     * @return array
     */
    private function getStateDataForSelectedPaymentMethod(array $stateData, string $type, array $data): array
    {
        $selectedStoredId = !empty($data['adyen-stored-value']) ? (string) ($data['adyen-payment-method-id'] ?? '') : '';
        $stateDataStoredId = (string) ($stateData['paymentMethod']['storedPaymentMethodId'] ?? '');
        $isSameType = $this->isStateDataForPaymentMethod($stateData, $type);
        // Browser data is needed for 3D Secure and does not depend on the payment method that saved it.
        $browserData = array_intersect_key($stateData, array_flip(['browserInfo', 'origin', 'riskData']));

        if ($isSameType && $stateDataStoredId === $selectedStoredId) {
            return $stateData;
        }

        // Without payment method data the payment request is built from the selected payment method type.
        if ($selectedStoredId === '') {
            return $browserData;
        }

        // Stored payment methods other than cards do not save state data, so the selected stored method is used.
        return array_merge(
            $browserData,
            ['paymentMethod' => ['type' => $type, 'storedPaymentMethodId' => $selectedStoredId]]
        );
    }

    /**
     * The cart that has the order is no longer known here, so the shopper is not sent to its order confirmation.
     *
     * @return void
     */
    private function handleEmptyCart()
    {
        if ($this->isAjaxRequest()) {
            AdyenPrestaShopUtility::die400(['message' => 'Cart is empty.']);
        }

        // The order history is available only to registered customers.
        Tools::redirect($this->context->link->getPageLink(
            $this->context->customer->isLogged() ? 'history' : 'index',
            true
        ));
    }

    /**
     * @param Cart $cart
     *
     * @return void
     */
    private function handleExistingOrder(Cart $cart)
    {
        if ($this->isAjaxRequest()) {
            AdyenPrestaShopUtility::die400(['message' => 'Order for this cart already exists.']);
        }

        Tools::redirect($this->context->link->getPageLink(
            'order-confirmation',
            true,
            null,
            [
                'id_cart' => (int) $cart->id,
                'id_module' => (int) $this->module->id,
                'id_order' => (int) Order::getIdByCartId((int) $cart->id),
                'key' => $cart->secure_key,
            ]
        ));
    }

    /**
     * @param array $stateData
     * @param string $type
     *
     * @return bool
     */
    private function isStateDataForPaymentMethod(array $stateData, string $type): bool
    {
        $stateDataType = $stateData['paymentMethod']['type'] ?? '';

        if ($stateDataType === '' || $type === '' || $stateDataType === $type) {
            return true;
        }

        $googlePayCodes = [(string) PaymentMethodCode::googlePay(), (string) PaymentMethodCode::payWithGoogle()];
        if (in_array($stateDataType, $googlePayCodes, true) && in_array($type, $googlePayCodes, true)) {
            return true;
        }

        // The gift card component sends the generic giftcard type for every gift card brand.
        return PaymentMethodCode::isGiftCard($stateDataType) && PaymentMethodCode::isGiftCard($type);
    }

    /**
     * @return string
     */
    private function getUnsuccessfulUrl(): string
    {
        $currentUrl = $_SERVER['HTTP_REFERER'];
        if (strpos($currentUrl, 'cart') !== false) {
            return Context::getContext()->link->getPageLink('cart') . '?action=show';
        }

        return '';
    }

    /**
     * @param Cart $cart
     *
     * @return ShopperReference|null
     */
    private function getShopperReferenceFromCart(Cart $cart): ?ShopperReference
    {
        $customer = new Customer($cart->id_customer);

        if (!$customer) {
            return null;
        }

        $shop = Shop::getShop(Context::getContext()->shop->id);

        return ShopperReference::parse($shop['domain'] . '_' . Context::getContext()->shop->id . '_' . $customer->id);
    }

    /**
     * @param string $methodCode
     *
     * @return bool
     *
     * @throws InvalidPaymentMethodCodeException
     */
    private function isCancelButtonSupported(string $methodCode): bool
    {
        $method = PaymentMethodCode::parse($methodCode);

        $supportsCancelButton = [
            PaymentMethodCode::blik(),
            PaymentMethodCode::weChatPay(),
            PaymentMethodCode::mbWay(),
            PaymentMethodCode::bcmcMobile(),
        ];

        foreach ($supportsCancelButton as $supportedMethod) {
            if ($method->equals($supportedMethod)) {
                return true;
            }
        }

        return false;
    }
}
