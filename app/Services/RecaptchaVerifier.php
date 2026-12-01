<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Verifies a reCAPTCHA v2 token with Google and sorts the answer into one of
 * four results. The visitor's IP address is never sent, and a token is never
 * retried because Google accepts each one once.
 */
class RecaptchaVerifier
{
    public const VERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    public const MISSING = 'missing';

    public const VALID = 'valid';

    public const INVALID = 'invalid';

    public const UNAVAILABLE = 'unavailable';

    /**
     * Error codes that describe the visitor's token. Every other code is a
     * fault on our side or Google's.
     */
    private const TOKEN_ERROR_CODES = [
        'missing-input-response',
        'invalid-input-response',
        'timeout-or-duplicate',
    ];

    /**
     * Turn the configured value into a mode. Unset means `enforce` in
     * production and `off` everywhere else. A value that is set but not
     * recognised means `enforce`, so a typo cannot switch the protection off.
     */
    public static function mode(mixed $value, mixed $environment = null): string
    {
        $mode = strtolower(trim((string) $value));

        if ($mode === '') {
            return $environment === 'production' ? 'enforce' : 'off';
        }

        return in_array($mode, ['off', 'report'], true) ? $mode : 'enforce';
    }

    public function verify(mixed $token): string
    {
        if ($token === null) {
            return self::MISSING;
        }

        if (! is_string($token) || $token === '') {
            return self::INVALID;
        }

        if ((string) config('captcha.secret') === '' || config('auth.signup.captcha_hostnames') === []) {
            return $this->unavailable('not_configured');
        }

        try {
            $response = Http::asForm()
                ->connectTimeout(2)
                ->timeout(5)
                ->post(self::VERIFY_URL, [
                    'secret' => (string) config('captcha.secret'),
                    'response' => $token,
                ]);
        } catch (ConnectionException) {
            return $this->unavailable('connection');
        }

        $body = $response->json();

        if (! $response->ok() || ! is_array($body) || ! is_bool($body['success'] ?? null)) {
            return $this->unavailable('bad_reply');
        }

        $errorCodes = array_filter((array) ($body['error-codes'] ?? []), 'is_string');
        $faults = array_diff($errorCodes, self::TOKEN_ERROR_CODES);

        if ($faults !== []) {
            return $this->unavailable(implode(',', $faults));
        }

        if ($errorCodes !== []) {
            return self::INVALID;
        }

        if ($body['success'] !== true) {
            return $this->unavailable('no_reason');
        }

        return $this->isAllowedHostname($body['hostname'] ?? null) ? self::VALID : self::INVALID;
    }

    private function isAllowedHostname(mixed $hostname): bool
    {
        $allowed = array_map('strtolower', (array) config('auth.signup.captcha_hostnames'));

        return is_string($hostname) && in_array(strtolower($hostname), $allowed, true);
    }

    private function unavailable(string $reason): string
    {
        Log::warning('recaptcha.unavailable', ['reason' => $reason]);

        return self::UNAVAILABLE;
    }
}
