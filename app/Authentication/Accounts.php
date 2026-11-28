<?php

namespace App\Authentication;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

// Finding accounts by email and checking passwords, the same way in every app:
// - emails are compared lowercased (older rows may hold mixed case; the unique index is case-sensitive);
// - a failed sign-in takes as long whether or not the account exists.
class Accounts
{
    // A hash of a random string with the app's own hashing cost (BCRYPT_ROUNDS…), checked when there is no account,
    // so "unknown email" is not faster than "wrong password". Made once per process.
    private static ?string $dummyHash = null;

    public function __construct(private AuthenticationHooks $hooks) {}

    public static function normalizeEmail(mixed $email): mixed
    {
        return is_string($email) ? mb_strtolower(trim($email)) : $email;
    }

    public function findByEmail(mixed $email): ?Model
    {
        if (! is_string($email) || trim($email) === '') {
            return null;
        }

        return $this->query()->whereRaw('lower(email) = ?', [self::normalizeEmail($email)])->first();
    }

    // $phone in any written form; normalized to E.164 first (config authentication.phone).
    public function findByPhone(mixed $phone): ?Model
    {
        $phone = Phones::normalize($phone);

        return $phone ? $this->query()->where(self::phoneColumn(), $phone)->first() : null;
    }

    public function phoneTaken(string $phone, mixed $exceptId = null): bool
    {
        return $this->query()->where(self::phoneColumn(), $phone)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
    }

    public static function phoneColumn(): string
    {
        return (string) config('authentication.phone.column', 'phone');
    }

    // An account taken back from whoever registered its unproven email (Google take-over, a reset by email) also loses
    // the number that person may have attached, or they could still sign in with a texted code. Not saved here.
    public static function forgetPhone(Model $user): void
    {
        if (array_key_exists(self::phoneColumn(), $user->getAttributes())) {
            $user->forceFill([self::phoneColumn() => null, 'phone_verified_at' => null]);
        }
    }

    public function findByGoogleId(string $googleId): ?Model
    {
        return $this->query()->where('google_id', $googleId)->first();
    }

    public function emailTaken(mixed $email, mixed $exceptId = null): bool
    {
        return is_string($email) && $this->query()
            ->whereRaw('lower(email) = ?', [self::normalizeEmail($email)])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
    }

    // Validation rule: the email belongs to no other account, whatever its case.
    public function uniqueEmailRule(mixed $exceptId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($exceptId) {
            if ($this->emailTaken($value, $exceptId)) {
                $fail('validation.unique')->translate();
            }
        };
    }

    // Rules for a new password (config authentication.passwords): a minimum length, optionally a check against
    // known breaches, and never more than bcrypt reads (72 bytes; multibyte characters count more than once).
    public static function passwordRules(): array
    {
        $rule = PasswordRule::min((int) config('authentication.passwords.min', 8));

        if (config('authentication.passwords.uncompromised', false)) {
            $rule = $rule->uncompromised();
        }

        return [$rule, function (string $attribute, mixed $value, Closure $fail) {
            if (is_string($value) && strlen($value) > 72) {
                $fail(__('The password must not be longer than 72 bytes.'));
            }
        }];
    }

    // Email + password sign-in. Returns the account, or throws AuthFailure:
    // invalid_credentials | password_not_set (only when config authentication.passwords.tell_google_only) | account_inactive.
    // The account is only reported inactive once its password has been proven.
    public function attempt(mixed $email, string $password): Model
    {
        return $this->check($this->findByEmail($email), $password);
    }

    // Phone + password sign-in (method phone_password). The number must have been verified by a code
    // (config authentication.phone.require_verified), so nobody signs in with a number they never proved.
    public function attemptPhone(mixed $phone, string $password): Model
    {
        $user = $this->findByPhone($phone);

        if ($user && config('authentication.phone.require_verified', true) && $user->phone_verified_at === null) {
            $user = null;
        }

        return $this->check($user, $password);
    }

    // One sign-in field for an email or a phone number, as each is enabled (methods email_password / phone_password).
    public function attemptIdentifier(mixed $identifier, string $password): Model
    {
        if (Phones::looksLikePhone($identifier)) {
            Methods::assert('phone_password');

            return $this->attemptPhone($identifier, $password);
        }

        Methods::assert('email_password');

        return $this->attempt($identifier, $password);
    }

    private function check(?Model $user, string $password): Model
    {
        $matches = Hash::check($password, $user?->password ?? (self::$dummyHash ??= Hash::make(Str::random(32))));

        if ($user && $user->password === null && config('authentication.passwords.tell_google_only', false) && $user->google_id) {
            throw AuthFailure::passwordNotSet(true);
        }

        if (! $user || $user->password === null || ! $matches) {
            throw AuthFailure::invalidCredentials();
        }

        if (! $this->hooks->isActive($user)) {
            throw AuthFailure::inactive();
        }

        return $user;
    }

    private function query()
    {
        $model = config('authentication.user_model');

        return $model::query();
    }
}
