<?php

namespace AdyenPayment\Classes\Utility;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Class CookieService
 */
class SessionService
{
    /**
     * @param string $key
     * @param mixed $value
     *
     * @return void
     */
    public static function set(string $key, $value)
    {
        self::startSession();

        $_SESSION[$key] = $value;
    }

    /**
     * @param string $key
     * @param bool $delete
     *
     * @return mixed
     */
    public static function get(string $key, bool $delete = true)
    {
        $result = '';

        self::startSession();

        if (isset($_SESSION[$key])) {
            $result = $_SESSION[$key];

            if ($delete) {
                unset($_SESSION[$key]);
            }
        }

        return $result;
    }

    /**
     * Starts the native session with a cookie that scripts cannot read, that is sent only over HTTPS on secure
     * shops and not on cross-site subrequests, and with an ID that only the server can create.
     *
     * @return void
     */
    private static function startSession(): void
    {
        if (!empty(session_id())) {
            return;
        }

        ini_set('session.use_strict_mode', '1');

        $params = session_get_cookie_params();
        $secure = \Tools::usingSecureMode();

        if (PHP_VERSION_ID >= 70300) {
            session_set_cookie_params([
                'lifetime' => $params['lifetime'],
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        } else {
            // PHP 7.2 has no SameSite parameter; the path suffix is the documented way to add it.
            session_set_cookie_params(
                $params['lifetime'],
                $params['path'] . '; samesite=Lax',
                $params['domain'],
                $secure,
                true
            );
        }

        session_start();
    }
}
