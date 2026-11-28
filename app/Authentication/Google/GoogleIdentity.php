<?php

namespace App\Authentication\Google;

// Who Google says signed in. $email is lowercased.
class GoogleIdentity
{
    public function __construct(
        public readonly string $id,
        public readonly string $email,
        public readonly bool $emailVerified,
        public readonly ?string $name = null,
        public readonly ?string $givenName = null,
        public readonly ?string $familyName = null,
        public readonly ?string $avatar = null,
    ) {}

    // [first, last] from Google's names, else the email's local part; each cut to $max characters.
    public function splitName(int $max = 60): array
    {
        $parts = preg_split('/\s+/', trim((string) $this->name), 2) ?: [];
        $first = $this->givenName ?: (($parts[0] ?? '') ?: strstr($this->email, '@', true));
        $last = $this->givenName ? (string) $this->familyName : ($parts[1] ?? '');

        return [mb_substr((string) $first, 0, $max), mb_substr($last, 0, $max)];
    }

    // The full name, else the email's local part.
    public function displayName(int $max = 150): string
    {
        return mb_substr(trim((string) $this->name) ?: (string) strstr($this->email, '@', true), 0, $max);
    }
}
