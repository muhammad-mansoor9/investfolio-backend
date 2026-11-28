<?php

use App\Auth\AuthenticationHooks;
use App\Models\User;

// Shared Authentication module (package mansoor/laravel-shared; see its docs/authentication.md). Only this file and
// App\Auth\AuthenticationHooks are Investfolio's.
return [
    'user_model' => User::class,

    'hooks' => AuthenticationHooks::class,

    // The Next.js app (psx-react): links in emails point here.
    'frontend_url' => rtrim((string) env('FRONTEND_URL', 'http://localhost:3000'), '/'),

    // Pages of the Next.js app, relative to frontend_url ({token} and {email} are URL-encoded).
    'urls' => [
        'reset_password' => '/auth/reset-password?token={token}&email={email}',
        'forgot_password' => '/auth/reset-password',
    ],

    // Ways to sign in (any combination): email_password, phone_password, phone_otp, google. Phone methods need the
    // phone / phone_verified_at columns and auth_otp_codes (schema.sql, upgrade-phone-auth.sql) and an SMS driver.
    'methods' => [
        'email_password' => true,
        'phone_password' => false,
        'phone_otp' => false,
        'google' => true,
    ],

    'passwords' => [
        'broker' => 'users',
        'min' => 8,
        // Refuses passwords found in known breaches (Have I Been Pwned range API).
        'uncompromised' => true,
        'tell_google_only' => false,
        // Forgot password: link (email to /auth/reset-password) and/or code (6-digit email code, for mobile apps).
        // Accounts with a verified number can also reset by SMS when phone_password is on.
        'reset_via' => ['link'],
    ],

    'phone' => [
        'column' => 'phone',
        'default_country_code' => env('AUTH_PHONE_COUNTRY_CODE', '92'),
        'otp_signup' => true,
        'require_verified' => true,
    ],

    // One-time codes (SMS, and email codes for password resets).
    'otp' => [
        'table' => 'auth_otp_codes',
        'connection' => null,
        'length' => 6,
        'minutes' => 10,
        'resend_seconds' => 60,
        'max_tries' => 5,
        'max_per_hour' => 5,
    ],

    // SMS: twilio, log (development), array (tests), or a custom driver ('class' => an Mansoor\Shared\Authentication\Sms\SmsSender).
    'sms' => [
        'driver' => env('AUTH_SMS_DRIVER', 'log'),
        'drivers' => [
            'twilio' => [
                'sid' => env('TWILIO_ACCOUNT_SID'),
                'token' => env('TWILIO_AUTH_TOKEN'),
                'from' => env('TWILIO_FROM'),
                'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID'),
            ],
            'log' => [],
            'array' => [],
        ],
    ],

    // The account API for token clients (mobile apps): /api/auth/v1/*. Its psx-mobile tokens carry the web ability,
    // so a mobile app can use the rest of the API like the website. Off: the website uses AuthController.
    'api' => [
        'enabled' => (bool) env('AUTH_API_ENABLED', false),
        'prefix' => 'api/auth/v1',
        'middleware' => ['api'],
        'auth_middleware' => ['auth:sanctum', 'abilities:web', 'active'],
    ],

    // none | code | link. A signed link to GET /api/auth/email/verify/{id}/{hash}; verification only gates checkout
    // (App\Billing\PaddleHooks::beforeCheckout).
    'verification' => [
        'mode' => 'link',
        'link_route' => 'auth.email.verify',
        'link_minutes' => 60,
    ],

    'google' => [
        // The website uses the redirect flow (Socialite, config services.google). Client tokens (the account API's
        // POST google) are accepted from these client ids: a mobile app's Android / iOS ids (comma-separated).
        'client_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('GOOGLE_CLIENT_IDS_MOBILE', ''))))),
        'take_over_unverified' => true,
        'cookie' => 'google_oauth_state',
        'cookie_path' => '/api/auth/google',
    ],

    // The auth routes keep their own throttle:N,1 values (routes/api.php).
    'throttle' => [
        'login_per_minute' => 10,
        'login_per_hour_per_email' => 20,
        'login_per_minute_per_ip' => 30,
        'password_per_minute' => 5,
        'verify_per_minute' => 10,
        'otp_per_minute_per_ip' => 5,
        'otp_per_hour_per_ip' => 20,
    ],

    'mail' => [
        'app_name' => env('MAIL_APP_NAME', 'Investfolio'),
        'support_email' => env('SUPPORT_EMAIL'),
        'password_changed' => false,
        'subjects' => [],
        'views' => [],
    ],
];
