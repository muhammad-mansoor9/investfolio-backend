<?php

namespace App\Authentication;

// Phone numbers in E.164 (+923001234567), the form they are stored, compared and texted in.
// No country database: '+' or '00' numbers are taken as international; a national number (0300 1234567) needs
// config authentication.phone.default_country_code (e.g. '92'), whose trunk 0 is dropped.
class Phones
{
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $raw = trim((string) $value);

        if ($raw === '' || preg_match('/[^\d\s().+\-]/', $raw)) {
            return null;
        }

        $international = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $digits = preg_replace('/\D/', '', $raw);

        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        }

        if (! $international) {
            $country = preg_replace('/\D/', '', (string) config('authentication.phone.default_country_code'));

            if ($country === '') {
                return null;
            }

            $digits = $country.ltrim($digits, '0');
        }

        // E.164: a country code (no leading 0) and at most 15 digits in all.
        return preg_match('/^[1-9]\d{7,14}$/', $digits) ? '+'.$digits : null;
    }

    // Whether $identifier looks like a phone number rather than an email.
    public static function looksLikePhone(mixed $identifier): bool
    {
        return is_string($identifier) && ! str_contains($identifier, '@') && self::normalize($identifier) !== null;
    }

    // +92******4567, for messages that confirm where a code went.
    public static function mask(string $phone): string
    {
        return strlen($phone) <= 6 ? $phone : substr($phone, 0, 3).str_repeat('*', strlen($phone) - 7).substr($phone, -4);
    }
}
