<?php

namespace AdyenPayment\Tests\E2ETest;

use AdyenPayment\Classes\E2ETest\Services\E2EEnvironment;
use PHPUnit\Framework\TestCase;

class E2EEnvironmentTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv(E2EEnvironment::ENV_VARIABLE);
    }

    public function testDisabledWhenVariableIsMissing(): void
    {
        putenv(E2EEnvironment::ENV_VARIABLE);

        $this->assertFalse(E2EEnvironment::isEnabled());
    }

    public function testDisabledForAnyValueOtherThanOne(): void
    {
        foreach (['', '0', 'true', 'yes', ' 1'] as $value) {
            putenv(E2EEnvironment::ENV_VARIABLE . '=' . $value);

            $this->assertFalse(E2EEnvironment::isEnabled(), var_export($value, true));
        }
    }

    public function testEnabledWhenVariableIsOne(): void
    {
        putenv(E2EEnvironment::ENV_VARIABLE . '=1');

        $this->assertTrue(E2EEnvironment::isEnabled());
    }
}
