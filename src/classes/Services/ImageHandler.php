<?php

namespace AdyenPayment\Classes\Services;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Class ImageHandler
 */
class ImageHandler
{
    private const ADYEN_PAYMENT_IMAGE_DIRECTORY = _PS_IMG_DIR_ . 'adyen/';

    /** @var string[] Image types that the back office upload fields accept */
    private const ALLOWED_MIME_TYPES = ['image/png', 'image/jpeg', 'image/svg+xml', 'image/svg'];

    /**
     * Saves image in directory. If saving is successful returns true.
     *
     * @param string $file
     * @param string $fileName
     * @param string $storeId
     *
     * @return bool
     */
    public static function saveImage(string $file, string $fileName, string $storeId): bool
    {
        if (!self::isValidPathPart($fileName, $storeId) || !self::isAllowedImage($file)) {
            return false;
        }

        if (!file_exists(self::ADYEN_PAYMENT_IMAGE_DIRECTORY)) {
            mkdir(self::ADYEN_PAYMENT_IMAGE_DIRECTORY);
        }

        if (!file_exists(self::ADYEN_PAYMENT_IMAGE_DIRECTORY . $storeId)) {
            mkdir(self::ADYEN_PAYMENT_IMAGE_DIRECTORY . $storeId);
        }

        return move_uploaded_file($file, self::ADYEN_PAYMENT_IMAGE_DIRECTORY . $storeId . '/' . $fileName . '.png');
    }

    /**
     * Returns image url.
     *
     * @param string $fileName
     * @param string $storeId
     *
     * @return string
     */
    public static function getImageUrl(string $fileName, string $storeId): string
    {
        $shop = new \Shop((int) $storeId);

        return $shop->getBaseUrl() . '/img/adyen/' . $storeId . '/' . $fileName . '.png';
    }

    /**
     * Removes image from directory.
     *
     * @param string $fileName
     * @param string $storeId
     *
     * @return void
     */
    public static function removeImage(string $fileName, string $storeId): void
    {
        if (!self::isValidPathPart($fileName, $storeId)) {
            return;
        }

        if (file_exists(self::ADYEN_PAYMENT_IMAGE_DIRECTORY . $storeId . '/' . $fileName . '.png')) {
            unlink(self::ADYEN_PAYMENT_IMAGE_DIRECTORY . $storeId . '/' . $fileName . '.png');
        }
    }

    /**
     * Removes directory for specific store if.
     *
     * @param string $storeId
     *
     * @return void
     */
    public static function removeDirectoryForStore(string $storeId): void
    {
        if (!ctype_digit($storeId)) {
            return;
        }

        if (file_exists(self::ADYEN_PAYMENT_IMAGE_DIRECTORY . $storeId)) {
            rmdir(self::ADYEN_PAYMENT_IMAGE_DIRECTORY . $storeId);
        }
    }

    /**
     * Removes adyen image directory.
     *
     * @return void
     */
    public static function removeAdyenDirectory(): void
    {
        if (file_exists(self::ADYEN_PAYMENT_IMAGE_DIRECTORY)) {
            rmdir(self::ADYEN_PAYMENT_IMAGE_DIRECTORY);
        }
    }

    /**
     * Store and file names become path segments, so they may not contain separators or dots.
     *
     * @param string $fileName
     * @param string $storeId
     *
     * @return bool
     */
    private static function isValidPathPart(string $fileName, string $storeId): bool
    {
        return ctype_digit($storeId) && preg_match('/^[A-Za-z0-9_-]+$/', $fileName) === 1;
    }

    /**
     * @param string $file
     *
     * @return bool
     */
    private static function isAllowedImage(string $file): bool
    {
        if (!is_uploaded_file($file) || !function_exists('mime_content_type')) {
            return false;
        }

        return in_array(mime_content_type($file), self::ALLOWED_MIME_TYPES, true);
    }
}
