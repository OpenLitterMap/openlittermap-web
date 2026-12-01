<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RecaptchaVerifier
{
    public const VERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    public function accepts(mixed $token): bool
    {
        if (! is_string($token) || $token === '') {
            return false;
        }

        $secret = config('captcha.secret');
        $hosts = config('auth.signup.captcha_hostnames');
        if (empty($secret) || empty($hosts)) {
            $this->unavailable('not_configured');
        }

        try {
            $response = Http::asForm()->connectTimeout(2)->timeout(5)->post(self::VERIFY_URL, [
                'secret' => $secret,
                'response' => $token,
            ]);
        } catch (ConnectionException) {
            $this->unavailable('connection');
        }

        $success = $response->json('success');
        $errors = $response->json('error-codes', []);
        if (! $response->ok() || ! is_bool($success) || ! is_array($errors)) {
            $this->unavailable('bad_reply');
        }

        // Google can return success alongside a quota error. Check errors first.
        foreach ($errors as $error) {
            if (! in_array($error, ['invalid-input-response', 'missing-input-response', 'timeout-or-duplicate'], true)) {
                $this->unavailable(is_string($error) ? $error : 'bad_reply');
            }
        }
        if ($errors !== []) {
            return false;
        }
        if (! $success) {
            $this->unavailable('no_reason');
        }

        $host = $response->json('hostname');
        return is_string($host) && in_array(strtolower($host), array_map('strtolower', $hosts), true);
    }

    private function unavailable(string $reason): never
    {
        Log::warning('recaptcha.unavailable', ['reason' => $reason]);
        $message = 'We could not verify you right now. Please try again in a moment.';

        throw new HttpResponseException(response()->json(['message' => $message, 'errors' => ['general' => [$message]]], 503));
    }
}
