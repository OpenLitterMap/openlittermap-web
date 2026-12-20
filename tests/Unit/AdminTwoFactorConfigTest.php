<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class AdminTwoFactorConfigTest extends TestCase
{
    #[TestWith(['production', null, true])]
    #[TestWith(['production', 'false', true])]
    #[TestWith([null, 'false', true])]
    #[TestWith(['local', null, false])]
    #[TestWith(['local', 'false', false])]
    #[TestWith(['local', 'true', true])]
    #[TestWith(['local', 'typo', true])]
    #[TestWith(['staging', null, true])]
    #[TestWith(['staging', 'false', false])]
    #[TestWith(['testing', '0', true])]
    public function test_enforcement_by_environment(?string $environment, ?string $override, bool $expected): void
    {
        // Isolate both values from PHPUnit and the developer's shell.
        $server = $_SERVER;
        $env = $_ENV;
        $original = [];

        try {
            foreach (['APP_ENV' => $environment, 'ADMIN_2FA_ENFORCED' => $override] as $key => $value) {
                $original[$key] = getenv($key);
                unset($_SERVER[$key], $_ENV[$key]);
                putenv($key);
                if ($value !== null) {
                    $_SERVER[$key] = $value;
                }
            }

            $config = require __DIR__.'/../../config/auth.php';
            $this->assertSame($expected, $config['admin_two_factor']['enforced']);
        } finally {
            $_SERVER = $server;
            $_ENV = $env;
            foreach ($original as $key => $value) {
                putenv($value === false ? $key : $key.'='.$value);
            }
        }
    }
}
