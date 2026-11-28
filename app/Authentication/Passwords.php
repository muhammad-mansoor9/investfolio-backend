<?php

namespace App\Authentication;

use App\Authentication\Notifications\PasswordChanged;
use App\Authentication\Notifications\ResetPasswordCode;
use App\Authentication\Otp\OneTimeCodes;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

// Forgot / reset / change password. Three ways to recover an account, each enabled per app:
// - link: an email with a link to the web app's reset page (Laravel's password broker, table password_reset_tokens:
//   bcrypt-hashed tokens, auth.passwords.<broker>.expire minutes, one email per <throttle> seconds per address);
// - code: an email with a 6-digit code typed into the app (config authentication.passwords.reset_via has 'code');
// - sms: a text with a 6-digit code, for accounts with a verified number (method phone_password).
//
// "Forgot" never tells whether an email or number has an account: it always succeeds and sends after the response.
// "Reset" fails the same way for an unknown account, an account that may not reset, and a wrong or expired token/code.
class Passwords
{
    public function __construct(
        private Accounts $accounts,
        private AuthenticationHooks $hooks,
        private OneTimeCodes $codes,
        private PhoneAuth $phones,
    ) {}

    // One "forgot password" for an email or a phone number. $via for emails: 'link' or 'code' (default: link when
    // enabled). Throws AuthFailure method_disabled (no matching way is enabled) | verification_wait (codes asked too
    // often; the same for every address) | invalid_phone.
    public function forgot(mixed $identifier, ?string $via = null, ?string $ip = null): void
    {
        if (Phones::looksLikePhone($identifier)) {
            if (! Methods::smsReset()) {
                throw AuthFailure::methodDisabled();
            }

            $this->phones->requestCode($identifier, 'reset_password', null, $ip);

            return;
        }

        $via ??= Methods::emailResetVia('link') ? 'link' : 'code';

        if (! Methods::emailResetVia($via)) {
            throw AuthFailure::methodDisabled();
        }

        $via === 'code' ? $this->sendResetCode($identifier, $ip) : $this->sendResetLink($identifier);
    }

    public function sendResetLink(mixed $email): void
    {
        $user = $this->accounts->findByEmail($email);

        if (! $user || ! $this->hooks->canResetPassword($user)) {
            return;
        }

        // After the response, so known and unknown emails take equally long to answer. A throttled request (one
        // email per address per minute) is dropped silently for the same reason.
        $this->afterResponse(function () use ($user) {
            try {
                $this->broker()->sendResetLink(['email' => $user->email]);
            } catch (Throwable $e) {
                Log::error('Password reset email failed', ['user_id' => $user->getKey(), 'error' => $e->getMessage()]);
            }
        });
    }

    // A 6-digit code by email (for apps without a reset page). The cooldown applies to every address.
    public function sendResetCode(mixed $email, ?string $ip = null): void
    {
        $email = Accounts::normalizeEmail($email);

        if (! is_string($email) || $email === '') {
            return;
        }

        $this->codes->throttle($email, 'reset_password');
        $user = $this->accounts->findByEmail($email);

        if (! $user || ! $this->hooks->canResetPassword($user)) {
            return;
        }

        // The code is made after the response too, so a known address is not slower to answer.
        $this->afterResponse(function () use ($user, $email, $ip) {
            try {
                $user->notifyNow(new ResetPasswordCode($this->codes->issue('email', $email, 'reset_password', $ip)));
            } catch (Throwable $e) {
                Log::error('Password reset code email failed', ['user_id' => $user->getKey(), 'error' => $e->getMessage()]);
            }
        });
    }

    // Reset with the emailed link's token. Throws AuthFailure invalid_reset_token for every kind of failure. On
    // success the password is set, the reset also proves the address (email_verified_at), every other session and
    // token ends, and PasswordReset fires.
    public function reset(mixed $email, string $token, string $password, ?string $ip = null): Model
    {
        $user = $this->accounts->findByEmail($email);

        if (! $user || ! $this->hooks->canResetPassword($user)) {
            throw AuthFailure::resetInvalid();
        }

        $done = null;
        $status = $this->broker()->reset(
            ['email' => $user->email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password],
            function (Model $user, string $password) use (&$done) {
                $this->complete($user, $password, provesEmail: true);
                $done = $user;
            }
        );

        if ($status !== Password::PASSWORD_RESET || ! $done) {
            throw AuthFailure::resetInvalid();
        }

        $this->notifyChanged($done, $ip);

        return $done;
    }

    // Reset with a code sent by email or SMS to $identifier. Throws AuthFailure invalid_reset_code for every kind of
    // failure (unknown account, wrong, used or expired code, too many tries).
    public function resetWithCode(mixed $identifier, mixed $code, string $password, ?string $ip = null): Model
    {
        $byPhone = Phones::looksLikePhone($identifier);
        $destination = $byPhone ? Phones::normalize($identifier) : Accounts::normalizeEmail($identifier);
        $user = $byPhone ? $this->accounts->findByPhone($destination) : $this->accounts->findByEmail($destination);

        if (! is_string($destination) || $destination === '') {
            throw AuthFailure::resetCodeInvalid();
        }

        try {
            // Consumed even for an unknown account, so tries count the same everywhere.
            $this->codes->consume($destination, 'reset_password', $code);
        } catch (AuthFailure) {
            throw AuthFailure::resetCodeInvalid();
        }

        if (! $user || ! $this->hooks->canResetPassword($user) || ($byPhone && ! Methods::smsReset())) {
            throw AuthFailure::resetCodeInvalid();
        }

        $this->complete($user, $password, provesEmail: ! $byPhone);
        $this->notifyChanged($user, $ip);

        return $user;
    }

    // A signed-in user sets a new password. The current one is required when the account has one (a Google-only
    // or phone-code account adds its first password without it). Other sessions and tokens end, and any reset link
    // still out stops working; $keepSessionId stays signed in.
    public function change(Model $user, ?string $currentPassword, string $password, ?string $keepSessionId = null, ?string $ip = null): void
    {
        if ($user->password !== null && ($currentPassword === null || ! Hash::check($currentPassword, $user->password))) {
            throw AuthFailure::currentPassword();
        }

        $this->setPassword($user, $password);
        $this->forgetResetLinks($user);
        $this->hooks->signOutEverywhere($user, false, $keepSessionId);
        $this->notifyChanged($user, $ip);
    }

    private function complete(Model $user, string $password, bool $provesEmail): void
    {
        // Whoever registered an unverified address may not be its owner: their integration tokens go too.
        $wasUnverified = $provesEmail && $user->email_verified_at === null;

        if ($wasUnverified) {
            Accounts::forgetPhone($user);
        }

        $this->setPassword($user, $password, $wasUnverified ? ['email_verified_at' => now()] : []);
        $this->forgetResetLinks($user);
        $this->hooks->signOutEverywhere($user, $wasUnverified);
        event(new PasswordReset($user));

        if ($wasUnverified) {
            $this->hooks->emailVerified($user);
        }
    }

    private function setPassword(Model $user, string $password, array $extra = []): void
    {
        // Hashed here: a 'hashed' cast leaves an existing hash alone, and models without that cast need it.
        $user->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)] + $extra)->save();
    }

    private function forgetResetLinks(Model $user): void
    {
        $broker = $this->broker();

        if ($user->email && method_exists($broker, 'deleteToken')) {
            try {
                $broker->deleteToken($user);
            } catch (Throwable $e) {
                Log::warning('Could not delete password reset tokens', ['user_id' => $user->getKey(), 'error' => $e->getMessage()]);
            }
        }
    }

    private function notifyChanged(Model $user, ?string $ip): void
    {
        if (! config('authentication.mail.password_changed', false) || ! $user->email) {
            return;
        }

        try {
            $user->notify(new PasswordChanged($ip));
        } catch (Throwable $e) {
            Log::error('Password changed email failed', ['user_id' => $user->getKey(), 'error' => $e->getMessage()]);
        }
    }

    private function afterResponse(callable $job): void
    {
        AfterResponse::run($job);
    }

    private function broker(): PasswordBroker
    {
        return Password::broker(config('authentication.passwords.broker'));
    }
}
