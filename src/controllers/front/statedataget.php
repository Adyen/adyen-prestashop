<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

use Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException;
use AdyenPayment\Classes\Bootstrap;
use AdyenPayment\Classes\Utility\AdyenPrestaShopUtility;
use AdyenPayment\Classes\Utility\SessionService;

/**
 * Class AdyenOfficialStateDataGetModuleFrontController
 */
class AdyenOfficialStateDataGetModuleFrontController extends ModuleFrontController
{
    /** @var string File name for translation contextualization */
    public const FILE_NAME = 'AdyenOfficialStateDataGetModuleFrontController';

    /** @var string[] Session keys that the storefront reads and writes through the state data endpoints */
    private const ALLOWED_KEYS = ['stateData', 'giftCardsData'];

    /**
     * @throws RepositoryClassException
     */
    public function __construct()
    {
        parent::__construct();

        Bootstrap::init();
    }

    public function postProcess()
    {
        $token = (string) Tools::getValue('token');
        $expectedToken = (string) Tools::getToken(false);

        if (!hash_equals(strtolower($expectedToken), strtolower($token))) {
            AdyenPrestaShopUtility::die403(['message' => 'Invalid token.']);
        }

        $key = Tools::getValue('key');

        if (!in_array($key, self::ALLOWED_KEYS, true)) {
            AdyenPrestaShopUtility::die400(['message' => 'Invalid request.']);
        }

        $result = SessionService::get($key, false);

        if (!$result) {
            AdyenPrestaShopUtility::dieJsonArray([]);
        }

        AdyenPrestaShopUtility::dieJsonArray([$key => $result]);
    }
}
