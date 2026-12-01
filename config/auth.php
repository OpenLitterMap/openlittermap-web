<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option controls the default authentication "guard" and password
    | reset options for your application. You may change these defaults
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => 'web',
        'passwords' => 'users',
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | here which uses session storage and the Eloquent user provider.
    |
    | All authentication drivers have a user provider. This defines how the
    | users are actually retrieved out of your database or other storage
    | mechanisms used by this application to persist your user's data.
    |
    | Supported: "session", "token"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        'api' => [
            'driver' => 'sanctum',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication drivers have a user provider. This defines how the
    | users are actually retrieved out of your database or other storage
    | mechanisms used by this application to persist your user's data.
    |
    | If you have multiple user tables or models you may configure multiple
    | sources which represent each model / table. These sources may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => App\Models\Users\User::class,
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | You may specify multiple password reset configurations if you have more
    | than one user table or model in the application and you want to have
    | separate password reset settings based on the specific user types.
    |
    | The expire time is the number of minutes that the reset token should be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => 'password_resets',
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the amount of seconds before a password confirmation
    | times out and the user is prompted to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => 10800,

    /*
    |--------------------------------------------------------------------------
    | Signup Abuse Protection
    |--------------------------------------------------------------------------
    |
    | Registration is refused when the User-Agent header matches this regular
    | expression. The default matches desktop browsers from the 2000s, which
    | cannot run the app and were used by the automated signups logged in
    | November 2026. Set the env value to an empty string to switch it off.
    |
    | captcha_mode: "off" ignores the reCAPTCHA token, "report" verifies and
    | logs it without refusing anyone, "enforce" refuses any signup without a
    | valid token. Unset means "enforce" in production and "off" elsewhere.
    | An unrecognised value is treated as "enforce".
    | captcha_hostnames lists the sites a token may come from.
    |
    */

    'signup' => [
        'blocked_user_agents' => env(
            'SIGNUP_BLOCKED_USER_AGENTS',
            '/\((Windows|X11|Macintosh); U;|Gecko\/200\d|MSIE [1-9]\.|MSIE 10\.|AOL \d/i'
        ),

        'captcha_mode' => \App\Services\RecaptchaVerifier::mode(env('SIGNUP_CAPTCHA_MODE'), env('APP_ENV')),

        'captcha_hostnames' => array_values(array_filter(array_map('trim', explode(
            ',',
            (string) env('SIGNUP_CAPTCHA_HOSTNAMES', parse_url((string) env('APP_URL', ''), PHP_URL_HOST) ?: '')
        )))),
    ],

];
