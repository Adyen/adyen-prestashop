<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

use Adyen\Core\BusinessLogic\AdminAPI\AdminAPI;
use Adyen\Core\BusinessLogic\AdminAPI\PaymentLink\Request\CreatePaymentLinkRequest;
use Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Exceptions\InvalidCurrencyCode;
use Adyen\Core\BusinessLogic\Domain\TransactionHistory\Exceptions\InvalidMerchantReferenceException;
use AdyenPayment\Classes\Utility\AdyenPrestaShopUtility;
use AdyenPayment\Classes\Utility\SessionService;
use Currency as PrestaCurrency;

require_once rtrim(_PS_MODULE_DIR_, '/') . '/adyenofficial/vendor/autoload.php';

/**
 * Class AdyenPaymentLinkController
 */
class AdyenPaymentLinkController extends AdyenBaseController
{
    /**
     * @return void
     *
     * @throws InvalidMerchantReferenceException
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws InvalidCurrencyCode
     */
    public function displayAjaxGeneratePaymentLink(): void
    {
        $orderId = Tools::getValue('orderId');
        $captureAmount = Tools::getValue('amount');
        $order = new Order($orderId);
        $currency = new PrestaCurrency($order->id_currency);

        $response = AdminAPI::get()->paymentLink((string) $order->id_shop)->createPaymentLink(
            new CreatePaymentLinkRequest(!empty($captureAmount) ? $captureAmount : $order->getOrdersTotalPaid(), $currency->iso_code, (string) $order->id_cart)
        );

        if (!$response->isSuccessful()) {
            SessionService::set(
                'errorMessage',
                $this->module->l('Payment link generation failed. Reason: ') . ($response->toArray()['errorMessage'] ?? '')
            );
            AdyenPrestaShopUtility::dieJson($response);
        }

        SessionService::set(
            'successMessage',
            $this->module->l('Payment link successfully generated.')
        );

        AdyenPrestaShopUtility::dieJson($response);
    }

    /**
     * Called from the back office order page, so the order edit right is required instead of module configuration.
     *
     * @return void
     */
    protected function authorizeRequest(): void
    {
        $this->authorizeOrderEdit();
    }
}
