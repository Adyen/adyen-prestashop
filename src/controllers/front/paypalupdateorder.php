<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

use Adyen\Core\BusinessLogic\CheckoutAPI\CheckoutAPI;
use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Amount;
use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Currency;
use Adyen\Core\Infrastructure\Logger\LogContextData;
use Adyen\Core\Infrastructure\Logger\Logger;
use Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException;
use Adyen\Core\Infrastructure\ServiceRegister;
use AdyenPayment\Classes\Bootstrap;
use AdyenPayment\Classes\Services\Integration\CustomerService;
use AdyenPayment\Classes\Utility\AdyenPrestaShopUtility;
use AdyenPayment\Controllers\PaymentController;
use Currency as PrestaCurrency;

/**
 * Class AdyenOfficialPayPalUpdateOrderModuleFrontController
 */
class AdyenOfficialPayPalUpdateOrderModuleFrontController extends PaymentController
{
    /** @var string File name for translation contextualization */
    public const FILE_NAME = 'AdyenOfficialPayPalUpdateOrderModuleFrontController';

    /**
     * @throws RepositoryClassException
     */
    public function __construct()
    {
        parent::__construct();

        Bootstrap::init();
    }

    /**
     * @return void
     *
     * @throws Exception
     */
    public function postProcess()
    {
        $requestData = Tools::getAllValues();

        Logger::logDebug(
            'Received paypalupdateorder request',
            'Integration',
            [new LogContextData('request', json_encode($requestData))]
        );

        $amount = $this->getConfigForNewAddress($requestData);

        $response = CheckoutAPI::get()
            ->paymentRequest((string) Context::getContext()->shop->id)->paypalUpdateOrder(
                [
                    'amount' => $amount,
                    'paymentData' => $requestData['paymentData'],
                    'pspReference' => $requestData['pspReference'],
                ]
            );

        if ($response->getStatus() === 'success') {
            AdyenPrestaShopUtility::dieJsonArray(['paymentData' => $response->getPaymentData()]);
        }
    }

    private function getConfigForNewAddress($data)
    {
        $shippingAddress = $data['shippingAddress'];
        $countryCode = $shippingAddress['countryCode'];
        /** @var CustomerService $customerService */
        $customerService = ServiceRegister::getService(CustomerService::class);
        if (!$customerService->verifyIfCountryNotRestricted($countryCode, (int) $this->context->language->id)) {
            AdyenPrestaShopUtility::die400(['message' => 'Invalid country code']);
        }

        $cart = $this->addProductsToCart();

        $countryId = Country::getByIso($countryCode);
        $address = new Address();
        $address->country = $countryCode;
        $address->city = $shippingAddress['city'];
        $address->address1 = 'Street';
        $address->postcode = $shippingAddress['postalCode'];
        $address->alias = 'Home';
        $address->lastname = 'Doe';
        $address->firstname = 'John';
        $address->phone = '1234567890';
        $address->id_customer = 0;
        $address->id_country = $countryId;
        $address->save();
        $cart->id_address_delivery = $address->id;
        $cart->update();

        $total = $cart->getOrderTotal();
        $currency = new PrestaCurrency($cart->id_currency);
        $cart->delete();
        $address->delete();

        return Amount::fromFloat($total, Currency::fromIsoCode($currency->iso_code));
    }

    /**
     * Copies the products of the shopper's session cart into a temporary cart, so the amount is never taken
     * from request parameters and the session cart's own delivery address stays unchanged.
     *
     * @return Cart
     *
     * @throws PrestaShopException
     */
    private function addProductsToCart(): Cart
    {
        $sessionCart = $this->context->cart;
        $products = Validate::isLoadedObject($sessionCart) ? $sessionCart->getProducts() : [];

        if (empty($products)) {
            AdyenPrestaShopUtility::die400(['message' => 'Cart is empty.']);
        }

        $cart = $this->createEmptyCart((int) $sessionCart->id_currency, (int) $sessionCart->id_lang);

        foreach ($products as $product) {
            $cart->updateQty(
                (int) $product['cart_quantity'],
                (int) $product['id_product'],
                (int) $product['id_product_attribute'],
                (int) ($product['id_customization'] ?? 0)
            );
        }

        return $cart;
    }

    /**
     * @param int $currencyId
     * @param int $langId
     *
     * @return Cart
     *
     * @throws PrestaShopException
     */
    private function createEmptyCart(int $currencyId, int $langId): Cart
    {
        $cart = new Cart();
        $cart->id_currency = $currencyId;
        $cart->id_lang = $langId;
        $cart->save();

        return $cart;
    }
}
