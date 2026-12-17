<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

use Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException;
use AdyenPayment\Classes\Bootstrap;
use AdyenPayment\Classes\Utility\AdyenPrestaShopUtility;
use AdyenPayment\Classes\Utility\SessionService;

/**
 * Class AdyenOfficialStateDataModuleFrontController
 */
class AdyenOfficialStateDataModuleFrontController extends ModuleFrontController
{
    /** @var string File name for translation contextualization */
    public const FILE_NAME = 'AdyenOfficialStateDataModuleFrontController';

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

    /**
     * @return void
     *
     * @throws Exception
     */
    public function postProcess(): void
    {
        $token = (string) Tools::getValue('token');
        $expectedToken = (string) Tools::getToken(false);

        if (!hash_equals(strtolower($expectedToken), strtolower($token))) {
            AdyenPrestaShopUtility::die403(['message' => 'Invalid token.']);
        }

        $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
        if (stripos($contentType, 'application/json') !== 0) {
            AdyenPrestaShopUtility::die400(['message' => 'Invalid content type.']);
        }

        $payload = Tools::file_get_contents('php://input');
        $data = json_decode($payload, true);

        if (!is_array($data)) {
            AdyenPrestaShopUtility::die400(['message' => 'Invalid request.']);
        }

        foreach ($data as $key => $item) {
            if (!in_array($key, self::ALLOWED_KEYS, true) || !is_string($item)) {
                AdyenPrestaShopUtility::die400(['message' => 'Invalid request.']);
            }
        }

        foreach ($data as $key => $item) {
            SessionService::set($key, json_decode($item, true));
        }

        AdyenPrestaShopUtility::dieJsonArray([]);
    }
}
