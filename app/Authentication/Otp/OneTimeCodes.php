<?php

namespace App\Authentication\Otp;

use App\Authentication\AuthFailure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

// Short numeric codes sent by SMS or email, each for one purpose (login, register, reset_password, verify_phone…)
// and one destination (an E.164 phone or a lowercased email). Table config('authentication.otp.table'):
// id, channel, destination, purpose, code_hash, attempts, expires_at, consumed_at, ip, created_at, updated_at.
//
// - Codes are stored as an HMAC (app key), never in clear; only the newest unused code of a destination + purpose works.
// - Every wrong try is counted before the comparison, in one conditional UPDATE (parallel guesses cannot pass the limit).
// - A code works once; it expires after otp.minutes.
// - Resend cooldown and hourly cap are kept in the rate limiter for the destination whether or not anything was sent,
//   so they never reveal whether a number or email has an account.
class OneTimeCodes
{
    // Throws AuthFailure verification_wait (context retry_after) when the destination asked too recently or too often.
    // Call it before deciding whether to send, so the answer is the same for known and unknown destinations.
    public function throttle(string $destination, string $purpose): void
    {
        $cooldownKey = "auth-otp:cooldown:{$purpose}:{$destination}";
        $hourKey = "auth-otp:hour:{$destination}";

        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            throw AuthFailure::verificationWait(max(1, RateLimiter::availableIn($cooldownKey)));
        }

        if (RateLimiter::tooManyAttempts($hourKey, (int) config('authentication.otp.max_per_hour', 5))) {
            throw AuthFailure::verificationWait(max(1, RateLimiter::availableIn($hourKey)));
        }

        RateLimiter::hit($cooldownKey, (int) config('authentication.otp.resend_seconds', 60));
        RateLimiter::hit($hourKey, 3600);
    }

    // A new code for $destination + $purpose (the older ones stop working). Returns the code to send.
    public function issue(string $channel, string $destination, string $purpose, ?string $ip = null): string
    {
        $length = max(4, min(8, (int) config('authentication.otp.length', 6)));
        $code = str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);

        $this->connection()->transaction(function () use ($channel, $destination, $purpose, $code, $ip) {
            $this->table()->where('destination', $destination)->where('purpose', $purpose)->whereNull('consumed_at')
                ->update(['consumed_at' => now(), 'updated_at' => now()]);

            $this->table()->insert([
                'channel' => $channel,
                'destination' => $destination,
                'purpose' => $purpose,
                'code_hash' => $this->hash($destination, $purpose, $code),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(self::minutes()),
                'ip' => $ip ? substr($ip, 0, 45) : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return $code;
    }

    // Uses the code. Throws AuthFailure code_expired (none, used, expired, or too many tries) | code_invalid.
    // $beforeUse runs once the code is proven, before it is marked used, and its result is returned: checks that
    // must not run for a wrong code (they could reveal an account), and that may fail (e.g. validation) without
    // costing the user their code.
    public function consume(string $destination, string $purpose, mixed $code, ?callable $beforeUse = null): mixed
    {
        $code = preg_replace('/\D/', '', (string) $code);
        $row = $this->table()->where('destination', $destination)->where('purpose', $purpose)->whereNull('consumed_at')
            ->orderByDesc('id')->first();

        if (! $row || Carbon::parse($row->expires_at)->isPast()) {
            throw AuthFailure::codeExpired();
        }

        $counted = $this->table()->where('id', $row->id)->whereNull('consumed_at')
            ->where('attempts', '<', (int) config('authentication.otp.max_tries', 5))
            ->increment('attempts');

        if (! $counted) {
            throw AuthFailure::codeExpired();
        }

        if ($code === '' || ! hash_equals($row->code_hash, $this->hash($destination, $purpose, $code))) {
            throw AuthFailure::codeWrong();
        }

        $result = $beforeUse ? $beforeUse() : null;

        // Once: a second request with the same code finds it consumed.
        if (! $this->table()->where('id', $row->id)->whereNull('consumed_at')->update(['consumed_at' => now(), 'updated_at' => now()])) {
            throw AuthFailure::codeExpired();
        }

        return $result;
    }

    // Deletes codes that expired more than a day ago (auth:prune-codes, daily).
    public function prune(): int
    {
        return $this->table()->where('expires_at', '<', now()->subDay())->delete();
    }

    public static function minutes(): int
    {
        return (int) config('authentication.otp.minutes', 10);
    }

    private function hash(string $destination, string $purpose, string $code): string
    {
        return hash_hmac('sha256', "{$purpose}|{$destination}|{$code}", (string) config('app.key'));
    }

    private function table()
    {
        return $this->connection()->table(config('authentication.otp.table', 'auth_otp_codes'));
    }

    private function connection()
    {
        return DB::connection(config('authentication.otp.connection'));
    }
}
