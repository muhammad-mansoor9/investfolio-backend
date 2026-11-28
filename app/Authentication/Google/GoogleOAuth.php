<?php

namespace App\Authentication\Google;

use App\Authentication\AuthFailure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Throwable;

// "Continue with Google" as a full-page redirect (needs laravel/socialite; apps that only verify client tokens
// never call this). Stateless: the anti-forgery state, plus whatever the app wants back after Google (a referral
// code, a locale…), travels in a short-lived httpOnly cookie, not in the session.
class GoogleOAuth
{
    public function redirect(Request $request, array $context = []): RedirectResponse
    {
        $state = Str::random(40);

        return Socialite::driver('google')->stateless()->with(['state' => $state])->redirect()
            ->withCookie($this->cookie($request, json_encode(['state' => $state] + $context), 10));
    }

    // Who signed in, plus the context given to redirect(). Throws AuthFailure invalid_state | google_failed.
    // The cookie is single-use: attach forgetCookie() to whatever response follows.
    public function callback(Request $request): array
    {
        $context = json_decode((string) $request->cookie(config('authentication.google.cookie')), true);
        $state = $request->query('state');

        if (! is_array($context) || ! is_string($state) || ! hash_equals((string) ($context['state'] ?? ''), $state)) {
            Log::warning('Google sign-in failed: missing or mismatched state');

            throw AuthFailure::googleState();
        }

        try {
            $google = Socialite::driver('google')->stateless()->user();
        } catch (Throwable $e) {
            // A wrong client secret or a redirect URI mismatch ends up here.
            Log::warning('Google sign-in failed: '.class_basename($e).': '.$e->getMessage());

            throw AuthFailure::googleFailed();
        }

        $email = mb_strtolower(trim((string) $google->getEmail()));

        if ($email === '' || ! $google->getId()) {
            throw AuthFailure::googleFailed();
        }

        $raw = is_array($google->user ?? null) ? $google->user : [];

        $identity = new GoogleIdentity(
            id: (string) $google->getId(),
            email: $email,
            emailVerified: filter_var(Arr::get($raw, 'email_verified', Arr::get($raw, 'verified_email', false)), FILTER_VALIDATE_BOOLEAN),
            name: $google->getName(),
            givenName: Arr::get($raw, 'given_name'),
            familyName: Arr::get($raw, 'family_name'),
            avatar: $google->getAvatar(),
        );

        return [$identity, Arr::except($context, 'state')];
    }

    public function forgetCookie(Request $request): Cookie
    {
        return $this->cookie($request, '', -2628000);
    }

    private function cookie(Request $request, string $value, int $minutes): Cookie
    {
        return cookie(
            config('authentication.google.cookie'),
            $value,
            $minutes,
            config('authentication.google.cookie_path', '/'),
            null,
            $request->isSecure(),
            true,
            false,
            'lax',
        );
    }
}
