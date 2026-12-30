<?php

namespace AdyenPayment\Classes\Services;

if (!defined('_PS_VERSION_')) {
    exit;
}

use PrestaShop\PrestaShop\Adapter\Entity\PhpEncryption;

/**
 * Class Encryptor
 */
class Encryptor
{
    /**
     * Encrypts authorization data.
     *
     * @param string $data
     *
     * @return string
     */
    public static function encryptData(string $data): string
    {
        $path = _PS_ROOT_DIR_ . '/app/config/parameters.php';
        // The file returns an array. require_once would return true if the file is already loaded.
        $config = require $path; // NOSONAR
        $newCookieKey = $config['parameters']['new_cookie_key'];

        return (new PhpEncryption($newCookieKey))->encrypt($data);
    }

    /**
     * Decrypts authorization data.
     *
     * @param string $data
     *
     * @return string
     *
     * @throws \Exception
     */
    public static function decryptData(string $data): string
    {
        $path = _PS_ROOT_DIR_ . '/app/config/parameters.php';
        // The file returns an array. require_once would return true if the file is already loaded.
        $config = require $path; // NOSONAR
        $newCookieKey = $config['parameters']['new_cookie_key'];

        return (new PhpEncryption($newCookieKey))->decrypt($data);
    }
}
