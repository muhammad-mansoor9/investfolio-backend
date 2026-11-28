<?php

namespace App\Authentication;

// Which ways of signing in an app offers (config authentication.methods; any combination):
// email_password, phone_password, phone_otp, google. And how forgotten passwords are recovered
// (config authentication.passwords.reset_via: link and/or code by email; sms comes with a phone method).
class Methods
{
    public const ALL = ['email_password', 'phone_password', 'phone_otp', 'google'];

    public static function enabled(string $method): bool
    {
        return (bool) (config('authentication.methods', [])[$method] ?? false);
    }

    /** @return list<string> */
    public static function list(): array
    {
        return array_values(array_filter(self::ALL, fn ($method) => self::enabled($method)));
    }

    public static function phone(): bool
    {
        return self::enabled('phone_password') || self::enabled('phone_otp');
    }

    // 'link' (email link to the web app) and/or 'code' (6-digit code by email, for apps without a web page).
    public static function emailResetVia(string $via): bool
    {
        return in_array($via, (array) config('authentication.passwords.reset_via', ['link']), true);
    }

    // Forgot password by SMS: accounts that sign in with a phone and a password.
    public static function smsReset(): bool
    {
        return self::enabled('phone_password');
    }

    public static function assert(string $method): void
    {
        if (! self::enabled($method)) {
            throw AuthFailure::methodDisabled();
        }
    }
}
