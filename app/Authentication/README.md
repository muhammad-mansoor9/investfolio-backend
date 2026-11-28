# Authentication (shared module)

Byte-identical in LeadGen, TickerPilot and Investfolio, like `app/Billing/Paddle`. **Never edit a copy in one app
or run Pint on it**: change it in LeadGen, copy the folder to the other apps, and check with
`diff -r leadgen-latest/backend/app/Authentication <app>/backend/app/Authentication`.
It runs on PHP 8.1+ and Laravel 10 to 13.

## What it does, and what stays in the app

| Module (`App\Authentication`) | App |
| --- | --- |
| `Accounts`: case-insensitive email and E.164 phone lookup, unique-email rule, password rules, email / phone + password check (constant time) | routes and controllers of its web clients, request validation, JSON answers |
| `Passwords`: forgot (never tells whether an account exists) by email link, email code or SMS code; reset; change | tokens and sessions (Passport, Sanctum tokens, Sanctum session) through the hooks |
| `PhoneAuth`: SMS codes for sign-in / sign-up (`phone_otp`), phone + password sign-up (`phone_password`), adding a number | the columns a new account gets and its side effects (`createUser`, `createGoogleUser`) |
| `Otp\OneTimeCodes`: hashed, single-use, purpose-bound codes with attempt limits and cooldowns (table `auth_otp_codes`) | which methods it offers (`config authentication.methods`) |
| `Sms\*`: `SmsSender` with Twilio, log, array and custom drivers | its SMS provider and credentials |
| `Google\GoogleTokenVerifier` (ID / access tokens from clients), `Google\GoogleOAuth` (redirect flow, needs `laravel/socialite`), `Google\GoogleAccounts` (linking rules) | which Google flow each client uses |
| `Verification\EmailCodes` (6-digit code) / `Verification\EmailLinks` (signed link) | the verify route of its web app and what verification unlocks |
| `Notifications\*`: reset link, reset code, verification code / link, password changed | other emails (welcome, account deleted…) |
| `Http\AccountApiController`: a ready JSON account API for mobile apps (off by default) | whether to turn it on, and its token guard |
| rate limiters `auth-login`, `auth-password`, `auth-verify`, `auth-otp`; `auth:prune-codes` (daily) | which of its own routes use them |

Failures are `AuthFailure` exceptions with a stable `$reason` (and `status()` for the HTTP status the API uses):
`invalid_credentials`, `password_not_set`, `account_inactive`, `email_not_verified`, `google_conflict`, `google_failed`,
`invalid_state`, `current_password`, `invalid_reset_token`, `invalid_reset_code`, `code_expired`, `code_invalid`,
`verification_wait` (`context.retry_after`), `verification_email_failed`, `sms_failed`, `invalid_phone`, `phone_taken`,
`method_disabled`.

## Setting it up in an app

1. Register `App\Authentication\AuthenticationServiceProvider` (`config/app.php` providers or `bootstrap/providers.php`).
2. Add `config/authentication.php` (copy one from another app) and an `App\Auth\AuthenticationHooks` class implementing
   `App\Authentication\AuthenticationHooks`.
3. `use App\Authentication\HasAuthentication;` in the user model (sends the module's reset email); cast
   `email_verified_at` and `phone_verified_at` to datetime.
4. Users table: `email`, `password` (nullable for Google / phone-code accounts), `google_id`, `email_verified_at`,
   `remember_token`; for phones `phone varchar(20) UNIQUE` and `phone_verified_at`; for code verification `email_code`,
   `email_code_expires`, `email_code_tries smallint default 0`. Tables `password_reset_tokens(email, token, created_at)`
   and, for phones or reset codes, `auth_otp_codes` (see any app's schema).
5. Exclude `app/Authentication` from Pint (`pint.json`). Run the scheduler (`auth:prune-codes` runs daily when codes are used).

## Choosing the sign-in methods

`config authentication.methods` turns each on or off; any combination works:

| Method | What the user does | Needs |
| --- | --- | --- |
| `email_password` | email + password | — |
| `phone_password` | phone + password; signs up with a texted code that proves the number | phone columns, `auth_otp_codes`, SMS |
| `phone_otp` | phone + texted code, no password; a new number signs up when `phone.otp_signup` | phone columns, `auth_otp_codes`, SMS |
| `google` | Google (web redirect, or a token from a website, extension or mobile app) | `google.client_ids` for tokens |

Phone numbers are stored in E.164 (`+923001234567`). `phone.default_country_code` (e.g. `92`) lets users type national
numbers (`0300 1234567`); without it numbers need their country code. A phone + password sign-in only works for a
number proven by a code (`phone.require_verified`).

**Password recovery** (`passwords.reset_via`): `link` (email to the web app's reset page, `urls.reset_password`) and/or
`code` (6-digit email code, for apps without a web page). Accounts with a verified number can also reset by SMS when
`phone_password` is on. "Forgot" always gives the same answer; "reset" fails the same way for unknown accounts and wrong
or expired tokens / codes. A reset or a password change ends the account's other sessions and tokens and voids any
reset link still out.

**Codes** (`otp.*`): 6 digits by default, valid 10 minutes, 5 tries, a new one per number and purpose every 60 seconds
and at most 5 an hour (per IP too: `throttle.otp_*`). The cooldown applies to every number, and texts are sent after
the response, so nothing reveals whether a number has an account.

## SMS providers

`sms.driver` names an entry of `sms.drivers`:

- `twilio`: `sid`, `token`, and `from` (a Twilio number) or `messaging_service_sid` (`TWILIO_*` env).
- `log`: writes messages (with their codes) to the log. Development only.
- `array`: keeps them in `App\Authentication\Sms\ArraySms::$messages` (`ArraySms::lastCode($phone)` in tests).
- Any other provider: write a class implementing `App\Authentication\Sms\SmsSender` (`send(string $to, string $message)`,
  throw on failure) and register it:

```php
// config/authentication.php
'sms' => [
    'driver' => env('AUTH_SMS_DRIVER', 'jazz'),
    'drivers' => [
        'jazz' => ['class' => App\Sms\JazzSmsSender::class, 'api_key' => env('JAZZ_SMS_KEY')], // passed as $config
    ],
],
```

An app may instead bind `App\Authentication\Sms\SmsSender` in a service provider; that binding wins.
`AuthenticationHooks::sms()` can rewrite every text (keep the code in it).

## The account API (mobile apps)

`authentication.api.enabled` registers a JSON API under `api.prefix` (default `api/auth/v1`), for mobile apps and other
clients that keep a bearer token. The app's hooks issue its own tokens (`issueToken`, `revokeToken`) and describe the
account (`userPayload`); `api.auth_middleware` is its guard for them (`auth:sanctum`, `auth:api`…).

Answers: `{success: true, message, data}`, or `{success: false, message, code}` with the status of `AuthFailure::status()`
(`code` = reason; `retry_after` for 429); validation errors are Laravel's 422 `{message, errors}`. Sign-ins return
`data: {token, token_type, expires_at, user, created?}`. `device_name` names the device's token.

| Route | Body | Notes |
| --- | --- | --- |
| `GET options` | — | enabled methods, password reset ways, verification mode, phone defaults: build the sign-in screen from it |
| `POST register` | `name…, email, password, password_confirmation` or `method=phone_password, phone, code, password…` | the app's extra fields: `registrationRules()`; emails a verification code / link per `verification.mode` |
| `POST login` | `identifier` (email or phone) or `email` / `phone`, `password` | |
| `POST otp/request` | `phone, purpose` (`login`, `register`, `reset_password`) | same answer for every number; 429 + `retry_after` when too soon |
| `POST otp/login` | `phone, code` (+ registration fields for a new number) | `created: true` for a new account (201); the fields are checked only once the code is right |
| `POST google` | `token` (ID token from Google Sign-In on Android / iOS, or an access token) | client ids in `google.client_ids` |
| `POST password/forgot` | `identifier` / `email` / `phone`, `via` (`link`, `code`) | always the same answer |
| `POST password/reset` | `email, token` (link) or `identifier, code` (email or SMS code), `password, password_confirmation` | ends every other token |
| `GET me`, `POST logout` | — | bearer token |
| `POST password/change` | `current_password` (if the account has one), `password, password_confirmation` | every token ends; the answer carries a new one for this device |
| `POST email/verify`, `POST email/resend` | `code` | verification mode `code` / `link` |
| `POST phone/request`, `POST phone/verify` | `phone` (+ `code`) | add or change the account's number |

## Emails: overriding per app

Every email can be changed without touching the module (lightest first):

1. **Texts**: all strings go through `__()`; translate them in `lang/<locale>.json`. `:app` is
   `authentication.mail.app_name` (default `APP_NAME`).
2. **Subject**: `authentication.mail.subjects.<type>`.
3. **Template**: `authentication.mail.views.<type>` = a Markdown view (`'emails.auth.reset'`) or
   `['html' => 'emails.reset', 'text' => 'emails.reset-text']`. Templates get `app`, `user`, `name`, `support_email`,
   plus `url`, `token`, `code`, `minutes`, `ip`, `changed_at` (depending on the email) and `AuthenticationHooks::mailData()`.
4. **Anything**: `AuthenticationHooks::mail($type, $message, $user, $data)` returns the final `MailMessage`.

Types: `reset_password`, `reset_password_code`, `verify_email_code`, `verify_email_link`, `password_changed`. The layout
and colours come from the app's `resources/views/vendor/mail` theme.
