<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

use Adyen\Core\BusinessLogic\CheckoutAPI\CheckoutAPI;
use Adyen\Core\BusinessLogic\Domain\Connection\Exceptions\ConnectionSettingsNotFountException;
use Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException;
use AdyenPayment\Classes\Bootstrap;
use AdyenPayment\Classes\Utility\AdyenPrestaShopUtility;

/**
 * Class AdyenOfficialAdyenDonationsModuleFrontController
 */
class AdyenOfficialAdyenDonationsConfigModuleFrontController extends ModuleFrontController
{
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
     * @throws ConnectionSettingsNotFountException
     * @throws Exception
     */
    public function postProcess(): void
    {
        $merchantReference = Tools::getValue('merchantReference');
        $key = Tools::getValue('key');
        $module = Tools::getValue('module');
        $orderId = Order::getIdByCartId((int) $merchantReference);
        $cart = new Cart($merchantReference);
        $order = new Order((int) $orderId);

        if (!$merchantReference || !$key || !$module) {
            AdyenPrestaShopUtility::die400(
                ['message' => 'There are request parameters missing.']
            );
        }

        if ($module !== $order->module) {
            AdyenPrestaShopUtility::die400(
                ['message' => 'Module does not match the requested orders module.']
            );
        }

        if ($key !== $order->secure_key) {
            AdyenPrestaShopUtility::die400(
                ['message' => 'Key does not match the requested orders secure key.']
            );
        }

        $currency = new Currency($cart->id_currency);
        $currencyFactor = $currency->conversion_rate;

        $result = CheckoutAPI::get()
            ->donation((string) Context::getContext()->shop->id)
            ->getDonationSettings($merchantReference, (string) (empty($currencyFactor) ? 1 : $currencyFactor));

        $config = $result->toArray();
        if (!$result->isSuccessful() || empty($config)) {
            AdyenPrestaShopUtility::dieJson($result);
        }

        // Adyen Web v6 requires the country code when the checkout instance is created.
        $config['countryCode'] = $this->getCountryCode($order);
        $config['locale'] = Context::getContext()->getTranslator()->getLocale();

        AdyenPrestaShopUtility::dieJsonArray($config);
    }

    /**
     * Returns the ISO code of the order invoice address country, with the shop context country as a fallback.
     *
     * @param Order $order
     *
     * @return string
     */
    private function getCountryCode(Order $order): string
    {
        $address = new Address((int) $order->id_address_invoice);
        $isoCode = $address->id_country ? Country::getIsoById((int) $address->id_country) : '';

        return $isoCode ?: (string) Context::getContext()->country->iso_code;
    }
}
