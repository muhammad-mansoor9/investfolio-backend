<?php

namespace App\Billing\Paddle;

// Paddle-Signature header: "ts=1671552777;h1=…". h1 is an HMAC-SHA256 of "ts:raw body" with the endpoint's
// secret; it may repeat while a secret is being rotated.
class WebhookSignature
{
    // Older deliveries are refused, so a captured request cannot be replayed later.
    public const TOLERANCE_SECONDS = 300;

    public static function verify(string $rawBody, ?string $header, string $secret, ?int $now = null): bool
    {
        if ($secret === '' || ! $header) {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(';', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 'ts') {
                $timestamp = $value;
            } elseif ($key === 'h1') {
                $signatures[] = $value;
            }
        }

        if (! ctype_digit((string) $timestamp) || ! $signatures || abs(($now ?? time()) - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}:{$rawBody}", $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    // For tests and local tools: a valid header for $rawBody.
    public static function sign(string $rawBody, string $secret, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return "ts={$timestamp};h1=".hash_hmac('sha256', "{$timestamp}:{$rawBody}", $secret);
    }
}
