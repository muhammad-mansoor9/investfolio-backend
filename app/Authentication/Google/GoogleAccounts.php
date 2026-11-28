<?php

namespace App\Authentication\Google;

use App\Authentication\Accounts;
use App\Authentication\AuthenticationHooks;
use App\Authentication\AuthFailure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

// The account a Google identity signs in to, the same rules in every app:
// - Google must have verified the email, or nothing is linked or created (email_not_verified);
// - found by google_id, else by email (any case); an account linked to another Google account is refused
//   (google_conflict) and a blocked one too (account_inactive), before anything changes;
// - linking an unverified account (config authentication.google.take_over_unverified): whoever registered the
//   address never proved it, and Google proves the owner, so that password and every session and token end first;
// - otherwise the app creates the account (AuthenticationHooks::createGoogleUser).
class GoogleAccounts
{
    public function __construct(private Accounts $accounts, private AuthenticationHooks $hooks) {}

    /** @return array{0: Model, 1: bool} the account, and whether it was created now */
    public function resolve(GoogleIdentity $google, array $context = []): array
    {
        if (! $google->emailVerified) {
            throw AuthFailure::googleEmailUnverified();
        }

        return DB::transaction(function () use ($google, $context) {
            $user = $this->accounts->findByGoogleId($google->id) ?? $this->accounts->findByEmail($google->email);

            if (! $user) {
                $user = $this->hooks->createGoogleUser($google, $context);
                $user->forceFill([
                    'google_id' => $user->google_id ?? $google->id,
                    'email_verified_at' => $user->email_verified_at ?? now(),
                ]);

                if ($user->isDirty()) {
                    $user->save();
                }

                return [$user, true];
            }

            if ($user->google_id !== null && $user->google_id !== $google->id) {
                throw AuthFailure::googleConflict();
            }

            if (! $this->hooks->isActive($user)) {
                throw AuthFailure::inactive();
            }

            // Only for this exact address: an account found by google_id may be waiting to verify a new email.
            $tookOver = $user->email_verified_at === null
                && config('authentication.google.take_over_unverified', true)
                && mb_strtolower((string) $user->email) === $google->email;

            if ($tookOver) {
                $this->hooks->signOutEverywhere($user, true);
                $user->forceFill(['password' => null]);
                Accounts::forgetPhone($user);
            }

            $user->forceFill(['google_id' => $google->id]);

            if ($user->email_verified_at === null && mb_strtolower((string) $user->email) === $google->email) {
                $user->forceFill(['email_verified_at' => now()]);
            }

            $this->hooks->linkGoogle($user, $google, $tookOver);
            $user->save();

            return [$user, false];
        });
    }
}
