<?php

namespace App\Auth;

use App\Http\Controllers\API\AuthController;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Laravel\Sanctum\PersonalAccessToken;
use Mansoor\Shared\Authentication\Accounts;
use Mansoor\Shared\Authentication\AuthenticationHooks as Hooks;
use Mansoor\Shared\Authentication\Google\GoogleIdentity;

// Investfolio's side of the shared Authentication module (package mansoor/laravel-shared): Sanctum web tokens (psx-web) next
// to MCP connection tokens (mcp:*), a single name column, image and provider.
class AuthenticationHooks implements Hooks
{
    // Tokens issued by the account API (config authentication.api) to mobile apps.
    public const MOBILE_TOKEN = 'psx-mobile';

    public function isActive(Model $user): bool
    {
        return (bool) $user->is_active;
    }

    // Google-only accounts may add a password through "forgot password".
    public function canResetPassword(Model $user): bool
    {
        return true;
    }

    public function createGoogleUser(GoogleIdentity $google, array $context): Model
    {
        return User::create([
            'name'              => $google->displayName(150),
            'email'             => $google->email,
            'google_id'         => $google->id,
            'provider'          => 'google',
            'image'             => $google->avatar,
            'is_active'         => true,
            'email_verified_at' => now(),
        ]);
    }

    // The account keeps its picture; an account left without a password signs in with Google from now on.
    public function linkGoogle(Model $user, GoogleIdentity $google, bool $tookOver): void
    {
        $user->forceFill([
            'image'    => $user->image ?: $google->avatar,
            'provider' => $user->provider && $user->password !== null ? $user->provider : 'google',
        ]);
    }

    // Web and mobile sessions are psx-web / psx-mobile tokens. MCP connections stay unless whoever held an
    // unverified account made them.
    public function signOutEverywhere(Model $user, bool $includingIntegrations, ?string $keepSessionId = null): void
    {
        $includingIntegrations
            ? $user->tokens()->delete()
            : $user->tokens()->whereIn('name', [AuthController::WEB_TOKEN, self::MOBILE_TOKEN])->delete();
    }

    public function emailVerified(Model $user): void {}

    public function mailData(Model $user): array
    {
        return [];
    }

    public function mail(string $type, MailMessage $message, Model $user, array $data): MailMessage
    {
        return $message;
    }

    public function sms(string $purpose, string $message, string $phone, array $data): string
    {
        return $message;
    }

    // ---- Account API (config authentication.api; off until a mobile app needs it) ----

    // users.email is NOT NULL here, so phone sign-ups give an email too.
    public function registrationRules(string $method): array
    {
        return array_merge(
            ['name' => [$method === 'phone_otp' ? 'nullable' : 'required', 'string', 'max:150']],
            $method === 'email_password' ? [] : ['email' => ['required', 'email', 'max:255', app(Accounts::class)->uniqueEmailRule()]],
        );
    }

    public function createUser(array $data, string $method): Model
    {
        $email = Accounts::normalizeEmail($data['email'] ?? null);
        $user = new User;
        $user->forceFill([
            'name'              => $data['name'] ?? mb_substr((string) strstr((string) $email, '@', true), 0, 150),
            'email'             => $email,
            'provider'          => $method === 'email_password' ? 'email' : 'phone',
            'is_active'         => true,
            'email_verified_at' => null,
        ])->save();

        return $user;
    }

    // A Sanctum token with the web ability, so a mobile app can call the same API as the website (abilities:web).
    public function issueToken(Model $user, string $device): array
    {
        $result = $user->createToken(self::MOBILE_TOKEN, ['web'], now()->addDays(30));

        return ['token' => $result->plainTextToken, 'token_type' => 'Bearer', 'expires_at' => $result->accessToken->expires_at?->toIso8601String()];
    }

    // A web session reaching the API has a TransientToken (nothing to delete).
    public function revokeToken(Model $user): void
    {
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
    }

    public function userPayload(Model $user): array
    {
        return AuthController::userPayload($user);
    }
}
