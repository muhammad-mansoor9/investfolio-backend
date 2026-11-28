<?php

namespace App\Authentication\Verification;

use App\Authentication\AuthenticationHooks;
use App\Authentication\AuthFailure;
use App\Authentication\Notifications\VerifyEmailCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Throwable;

// Verification by a 6-digit emailed code (config authentication.verification.mode = code). Columns on the user:
// email_code (bcrypt of the code), email_code_expires, email_code_tries (smallint, default 0).
class EmailCodes
{
    public function __construct(private AuthenticationHooks $hooks) {}

    public static function minutes(): int
    {
        return (int) config('authentication.verification.code_minutes', 15);
    }

    // Sends a new code (replacing the previous one) right away, not queued: the user is waiting for it.
    // False when the email could not be sent (reported; the app offers to resend).
    public function send(Model $user): bool
    {
        $code = (string) random_int(100000, 999999);
        $user->forceFill([
            'email_code' => Hash::make($code),
            'email_code_expires' => now()->addMinutes(self::minutes()),
            'email_code_tries' => 0,
        ])->save();

        try {
            $user->notifyNow(new VerifyEmailCode($code));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    // Throws AuthFailure verification_wait (context retry_after) | verification_email_failed.
    public function resend(Model $user): void
    {
        $sentAt = $user->email_code_expires?->copy()->subMinutes(self::minutes());
        $wait = $sentAt ? (int) ceil((int) config('authentication.verification.resend_seconds', 60) - abs(now()->diffInSeconds($sentAt))) : 0;

        if ($wait > 0) {
            throw AuthFailure::verificationWait($wait);
        }

        if (! $this->send($user)) {
            throw AuthFailure::verificationEmailFailed();
        }
    }

    // Throws AuthFailure code_expired (also after too many tries) | code_invalid. Already verified: nothing to do.
    public function verify(Model $user, string $code): void
    {
        if ($user->email_verified_at !== null) {
            return;
        }

        // Every try is counted before the code is compared, in one conditional UPDATE: parallel guesses cannot all
        // read the same count and get past the limit.
        $counted = $user->email_code && ! $user->email_code_expires?->isPast()
            && $user->newQuery()->whereKey($user->getKey())
                ->where('email_code_tries', '<', (int) config('authentication.verification.max_tries', 5))
                ->increment('email_code_tries') > 0;

        if (! $counted) {
            throw AuthFailure::codeExpired();
        }

        if (! Hash::check(preg_replace('/\D/', '', $code), $user->email_code)) {
            throw AuthFailure::codeWrong();
        }

        $user->forceFill(['email_verified_at' => now(), 'email_code' => null, 'email_code_expires' => null, 'email_code_tries' => 0])->save();
        $this->hooks->emailVerified($user);
    }
}
