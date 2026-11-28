<?php

namespace App\Authentication\Google;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

// A Google token sent by a client: an ID token (Google Identity Services on a website) or an OAuth access token
// (chrome.identity in an extension, "ya29." prefix). Google's tokeninfo endpoint checks the signature, expiry and
// issuer; this class only accepts tokens issued to one of config('authentication.google.client_ids').
class GoogleTokenVerifier
{
    private const TOKENINFO = 'https://oauth2.googleapis.com/tokeninfo';

    private const USERINFO = 'https://www.googleapis.com/oauth2/v3/userinfo';

    // Null when the token is invalid, expired, or meant for another app. The email may still be unverified:
    // GoogleAccounts refuses that.
    public function verify(string $token): ?GoogleIdentity
    {
        $clientIds = array_values(array_filter((array) config('authentication.google.client_ids', [])));

        if (! $clientIds) {
            Log::error('Google sign-in is not configured: authentication.google.client_ids is empty');

            return null;
        }

        try {
            $claims = str_starts_with($token, 'ya29.') ? $this->accessTokenClaims($token) : $this->idTokenClaims($token);
        } catch (Throwable $e) {
            Log::warning('Google token verification failed', ['error' => $e->getMessage()]);

            return null;
        }

        if (! $claims || empty($claims['sub']) || empty($claims['email'])) {
            return null;
        }

        if (! in_array($claims['aud'] ?? null, $clientIds, true) && ! in_array($claims['azp'] ?? null, $clientIds, true)) {
            Log::warning('Google token issued to another client', ['aud' => $claims['aud'] ?? null, 'azp' => $claims['azp'] ?? null]);

            return null;
        }

        return new GoogleIdentity(
            id: (string) $claims['sub'],
            email: mb_strtolower(trim((string) $claims['email'])),
            emailVerified: filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN),
            name: $claims['name'] ?? null,
            givenName: $claims['given_name'] ?? null,
            familyName: $claims['family_name'] ?? null,
            avatar: $claims['picture'] ?? null,
        );
    }

    protected function idTokenClaims(string $token): ?array
    {
        $response = Http::timeout(10)->get(self::TOKENINFO, ['id_token' => $token]);

        if (! $response->successful()) {
            return null;
        }

        $claims = $response->json();

        // tokeninfo checks the signature and expiry; the issuer is checked here as well.
        if (! in_array($claims['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true)) {
            return null;
        }

        return $claims;
    }

    // tokeninfo for the audience, scopes and email; userinfo for the name and picture.
    protected function accessTokenClaims(string $token): ?array
    {
        $info = Http::timeout(10)->get(self::TOKENINFO, ['access_token' => $token]);

        if (! $info->successful()) {
            return null;
        }

        $claims = $info->json();
        $profile = Http::timeout(10)->withToken($token)->get(self::USERINFO);

        if ($profile->successful()) {
            $claims += array_intersect_key($profile->json() ?? [], array_flip(['name', 'given_name', 'family_name', 'picture']));
        }

        return $claims;
    }
}
