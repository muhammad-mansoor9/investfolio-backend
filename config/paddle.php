<?php

use App\Billing\PaddleHooks;
use App\Models\User;

// Paddle Billing (app/Billing/Paddle, the same in every app). Only `hooks` and `webhook_path` differ per app.
return [
    // sandbox | production: must match the API key, the client-side token and the webhook secret.
    'environment' => env('PADDLE_ENVIRONMENT', 'sandbox'),

    'api_key' => env('PADDLE_API_KEY'),

    // Paddle.js client-side token (public, sent to the browser).
    'client_token' => env('PADDLE_CLIENT_TOKEN'),

    // Secret key of the notification destination; without it every webhook is refused.
    'webhook_secret' => env('PADDLE_WEBHOOK_SECRET'),

    // Past-due subscriptions keep access this long after their period ends while Paddle retries the payment.
    'grace_hours' => (int) env('PADDLE_GRACE_HOURS', 72),

    'webhook_path' => 'api/paddle/webhook',

    'user_model' => User::class,

    'hooks' => PaddleHooks::class,
];
