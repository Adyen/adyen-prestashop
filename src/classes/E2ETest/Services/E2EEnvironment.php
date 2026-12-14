<?php

namespace AdyenPayment\Classes\E2ETest\Services;

/**
 * Gate for the E2E test front controller.
 *
 * The test controller exposes an HMAC signing oracle and an unauthenticated seed endpoint, so it
 * must answer only inside the E2E test environment. The build script removes the controller from
 * the release archive; this gate is the second line of defence for any install that ships the
 * source tree. The controller stays silent unless ADYEN_E2E_ENABLED is set to exactly "1", a value
 * no production shop defines.
 */
class E2EEnvironment
{
    public const ENV_VARIABLE = 'ADYEN_E2E_ENABLED';

    /**
     * Returns true only when the E2E environment variable is set to the exact value "1".
     *
     * @return bool
     */
    public static function isEnabled(): bool
    {
        return getenv(self::ENV_VARIABLE) === '1';
    }
}
