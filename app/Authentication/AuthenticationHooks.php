<?php

namespace App\Authentication;

use App\Authentication\Google\GoogleIdentity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;

// What each app decides for itself. Bound to the class in config('authentication.hooks'). Tokens, sessions, user
// columns beyond email / password / google_id / email_verified_at / remember_token, and the JSON answers all stay in
// the app: the module never issues a token or writes a response.
interface AuthenticationHooks
{
    // Whether the account may sign in at all (e.g. is_active, or status === 'active').
    public function isActive(Model $user): bool;

    // Whether "forgot password" may email this account a reset link (e.g. false for Google-only accounts when the
    // app does not let them add a password that way). An account that may not still gets the same answer.
    public function canResetPassword(Model $user): bool;

    // A first Google sign-in: create the account with the app's own columns and side effects (free plan, referral…).
    // $context is what the app passed to GoogleAccounts::resolve() (e.g. a referral code kept in the state cookie).
    // The module sets google_id and email_verified_at afterwards if the app did not.
    public function createGoogleUser(GoogleIdentity $google, array $context): Model;

    // Google was linked to an existing account: copy what the app keeps (avatar, provider…). Do not save; the module
    // saves. $tookOver: the account was unverified and has just been taken back from whoever registered the address.
    public function linkGoogle(Model $user, GoogleIdentity $google, bool $tookOver): void;

    // A password was reset or changed, or Google took an unverified account back: end the account's other sessions
    // and tokens. $includingIntegrations: also tokens of connected tools (e.g. MCP) that a normal sign-out keeps,
    // because whoever held the account before may have created them. $keepSessionId: the session making the change.
    public function signOutEverywhere(Model $user, bool $includingIntegrations, ?string $keepSessionId = null): void;

    // An emailed code or link was confirmed, or a password reset proved an unverified address (not called for
    // Google, which verifies at sign-in).
    public function emailVerified(Model $user): void;

    // Extra variables for every auth email (e.g. support_email, a first name); merged over the module's defaults.
    public function mailData(Model $user): array;

    // The last word on every auth email: return $message as is, change it, or build another one. $type is one of
    // the Notifications\*::TYPE constants (reset_password, reset_password_code, verify_email_code, verify_email_link,
    // password_changed).
    public function mail(string $type, MailMessage $message, Model $user, array $data): MailMessage;

    // The last word on every auth text message ($purpose: login, register, reset_password, verify_phone; $data has
    // code, minutes, app). Return $message or another text; keep the code in it.
    public function sms(string $purpose, string $message, string $phone, array $data): string;

    // ---- Account API (config authentication.api; for mobile apps and other token clients) ----

    // Extra or replacement validation rules for POST register ($method: email_password | phone_password | phone_otp),
    // merged over the module's (name, email or phone, password). E.g. ['first_name' => …, 'ref_code' => …].
    public function registrationRules(string $method): array;

    // Create an account from the validated registration ($data: the app's fields plus email or phone; never the
    // password, which the module sets afterwards with phone / phone_verified_at). Return it saved, with its key.
    // Side effects (free plan, referral, welcome email) belong here.
    public function createUser(array $data, string $method): Model;

    // A token for a client that signed in (Passport, Sanctum…): e.g. ['token' => …, 'token_type' => 'Bearer',
    // 'expires_at' => …]. $device is the client's name for itself ("Pixel 8").
    public function issueToken(Model $user, string $device): array;

    // Sign the current token out (POST logout).
    public function revokeToken(Model $user): void;

    // The account as the API returns it (GET me and every sign-in).
    public function userPayload(Model $user): array;
}
