<?php

namespace AdyenPayment\Classes\Utility;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Adyen Web SDK version and Subresource Integrity hashes.
 *
 * When bumping VERSION, take both hashes from the "Updating to this version" section of the
 * Adyen release notes: https://docs.adyen.com/online-payments/release-notes
 */
final class WebSdk
{
    public const VERSION = '6.48.1';
    public const BASE_URL = 'https://checkoutshopper-live.adyen.com/checkoutshopper/sdk/';
    public const JS_INTEGRITY = 'sha384-41eBIOFomPpNNd9/d6EZz1ZvAILhml5RLiBbIGbl4+NgjPnU2lRVa67pjNIcmE+5';
    public const CSS_INTEGRITY = 'sha384-A4AEWC3x15wmwFZrgP/8OLBdlkQxLvZ++t42WrSn3CJG5is+XRIuP6sUTpZ4KySP';

    /**
     * Returns the URL of the Web SDK script.
     *
     * @return string
     */
    public static function jsUrl(): string
    {
        return self::BASE_URL . self::VERSION . '/adyen.js';
    }

    /**
     * Returns the URL of the Web SDK stylesheet.
     *
     * @return string
     */
    public static function cssUrl(): string
    {
        return self::BASE_URL . self::VERSION . '/adyen.css';
    }
}
