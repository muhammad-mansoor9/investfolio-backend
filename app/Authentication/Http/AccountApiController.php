<?php

namespace App\Authentication\Http;

use App\Authentication\Accounts;
use App\Authentication\AuthenticationHooks;
use App\Authentication\AuthFailure;
use App\Authentication\Google\GoogleAccounts;
use App\Authentication\Google\GoogleTokenVerifier;
use App\Authentication\Methods;
use App\Authentication\Otp\OneTimeCodes;
use App\Authentication\Passwords;
use App\Authentication\PhoneAuth;
use App\Authentication\Phones;
use App\Authentication\Verification\EmailCodes;
use App\Authentication\Verification\EmailLinks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// The account API for token clients (mobile apps), when config authentication.api.enabled (routes: AccountApiRoutes).
// Every answer is {success, message, data?} or {success: false, message, code} (code = AuthFailure reason);
// validation errors are Laravel's 422 {message, errors}. Sign-ins return data {token…, user} from the app's hooks.
class AccountApiController extends Controller
{
    public function __construct(private AuthenticationHooks $hooks, private Accounts $accounts) {}

    // What the client should offer: sign-in methods, password recovery, verification, phone format.
    public function options(): JsonResponse
    {
        return $this->ok([
            'methods' => Methods::list(),
            'password_reset' => [
                'link' => Methods::emailResetVia('link'),
                'code' => Methods::emailResetVia('code'),
                'sms' => Methods::smsReset(),
            ],
            'email_verification' => (string) config('authentication.verification.mode', 'none'),
            'phone_otp_signup' => Methods::enabled('phone_otp') && (bool) config('authentication.phone.otp_signup', true),
            'default_country_code' => config('authentication.phone.default_country_code') ?: null,
            'otp_length' => (int) config('authentication.otp.length', 6),
        ]);
    }

    // method email_password: {name…, email, password, password_confirmation}
    // method phone_password: {name…, phone, code (from otp/request purpose=register), password, password_confirmation}
    public function register(Request $request, PhoneAuth $phones): JsonResponse
    {
        $method = $request->input('method', $request->filled('phone') ? 'phone_password' : 'email_password');

        return $this->attempt(function () use ($request, $phones, $method) {
            if (! in_array($method, ['email_password', 'phone_password'], true)) {
                throw AuthFailure::methodDisabled();
            }

            Methods::assert($method);

            $rules = array_merge(
                ['name' => ['required', 'string', 'max:150']],
                $method === 'email_password'
                    ? ['email' => ['required', 'email', 'max:255', $this->accounts->uniqueEmailRule()]]
                    : ['phone' => ['required', 'string', 'max:32'], 'code' => ['required', 'string', 'max:12']],
                ['password' => ['required', 'string', 'confirmed', ...Accounts::passwordRules()], 'device_name' => ['nullable', 'string', 'max:100']],
                $this->hooks->registrationRules($method),
            );

            $request->merge(['email' => Accounts::normalizeEmail($request->input('email'))]);
            $data = $request->validate($rules);
            $fields = array_diff_key($data, array_flip(['password', 'password_confirmation', 'code', 'device_name', 'method']));

            if ($method === 'phone_password') {
                $user = $phones->register($data['phone'], $data['code'], $data['password'], array_diff_key($fields, ['phone' => true]));
            } else {
                $user = DB::transaction(function () use ($fields, $data) {
                    $user = $this->hooks->createUser($fields, 'email_password');
                    $user->forceFill(['password' => Hash::make($data['password'])])->save();

                    return $user;
                });
                $this->sendEmailVerification($user);
            }

            return $this->signedIn($user, $request, __('Account created.'), 201);
        });
    }

    // {identifier (email or phone) | email | phone, password, device_name?}
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required_without_all:email,phone', 'nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->attempt(fn () => $this->signedIn(
            $this->accounts->attemptIdentifier($data['identifier'] ?? $data['email'] ?? $data['phone'], $data['password']),
            $request,
            __('Signed in.'),
        ));
    }

    // {phone, purpose: login | register | reset_password}. The same answer whether or not the number has an account.
    public function requestCode(Request $request, PhoneAuth $phones): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'purpose' => ['required', 'in:login,register,reset_password'],
        ]);

        return $this->attempt(function () use ($phones, $data, $request) {
            $phone = $phones->requestCode($data['phone'], $data['purpose'], null, $request->ip());

            return $this->ok(['phone' => Phones::mask($phone), 'expires_in_minutes' => OneTimeCodes::minutes(), 'resend_in_seconds' => (int) config('authentication.otp.resend_seconds', 60)],
                __('If this number can receive a code, it is on its way.'));
        });
    }

    // method phone_otp: {phone, code, device_name?, plus the registration fields for a new number}.
    public function loginWithCode(Request $request, PhoneAuth $phones): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:32'], 'code' => ['required', 'string', 'max:12'], 'device_name' => ['nullable', 'string', 'max:100']]);

        return $this->attempt(function () use ($request, $phones, $data) {
            // The registration fields are validated only for a new number, once the code is proven (a wrong code never
            // tells whether the number has an account; a validation error keeps the code usable).
            [$user, $created] = $phones->loginWithCode($data['phone'], $data['code'], fn () => $request->validate(
                array_merge(['name' => ['nullable', 'string', 'max:150']], $this->hooks->registrationRules('phone_otp'))
            ));

            return $this->signedIn($user, $request, $created ? __('Account created.') : __('Signed in.'), $created ? 201 : 200, ['created' => $created]);
        });
    }

    // method google: {token (an ID token from Google Sign-In, or an access token), device_name?}. The token must be
    // issued to one of config authentication.google.client_ids (add the Android / iOS client ids there).
    public function google(Request $request, GoogleTokenVerifier $verifier, GoogleAccounts $accounts): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string'], 'device_name' => ['nullable', 'string', 'max:100']]);

        return $this->attempt(function () use ($request, $verifier, $accounts, $data) {
            Methods::assert('google');
            $google = $verifier->verify($data['token']) ?? throw AuthFailure::googleFailed();
            [$user, $created] = $accounts->resolve($google, ['source' => 'api']);

            return $this->signedIn($user, $request, $created ? __('Account created.') : __('Signed in.'), $created ? 201 : 200, ['created' => $created]);
        });
    }

    // {identifier | email | phone, via?: link | code}. Always the same answer.
    public function forgotPassword(Request $request, Passwords $passwords): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required_without_all:email,phone', 'nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'via' => ['nullable', 'in:link,code'],
        ]);

        return $this->attempt(function () use ($passwords, $data, $request) {
            $passwords->forgot($data['identifier'] ?? $data['email'] ?? $data['phone'], $data['via'] ?? null, $request->ip());

            return $this->ok(null, __('If an account matches, we sent instructions to reset the password.'));
        });
    }

    // {email, token, password, password_confirmation} for a link, or {identifier | email | phone, code, password, password_confirmation}.
    public function resetPassword(Request $request, Passwords $passwords): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required_without_all:email,phone', 'nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'token' => ['required_without:code', 'nullable', 'string'],
            'code' => ['required_without:token', 'nullable', 'string', 'max:12'],
            'password' => ['required', 'string', 'confirmed', ...Accounts::passwordRules()],
        ]);
        $identifier = $data['identifier'] ?? $data['email'] ?? $data['phone'];

        return $this->attempt(function () use ($passwords, $data, $identifier, $request) {
            ! empty($data['token'])
                ? $passwords->reset($identifier, $data['token'], $data['password'], $request->ip())
                : $passwords->resetWithCode($identifier, $data['code'], $data['password'], $request->ip());

            return $this->ok(null, __('Your password was reset. Sign in with the new password.'));
        });
    }

    public function me(Request $request): JsonResponse
    {
        return $this->ok(['user' => $this->hooks->userPayload($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->hooks->revokeToken($request->user());

        return $this->ok(null, __('Signed out.'));
    }

    // {current_password (when the account has one), password, password_confirmation}. Every token ends, this one too
    // (the hooks cannot tell tokens apart): the answer carries a new one {token…, user} for this device.
    public function changePassword(Request $request, Passwords $passwords): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['nullable', 'string'],
            'password' => ['required', 'string', 'confirmed', ...Accounts::passwordRules()],
        ]);

        return $this->attempt(function () use ($request, $passwords, $data) {
            $passwords->change($request->user(), $data['current_password'] ?? null, $data['password'], null, $request->ip());

            return $this->signedIn($request->user()->refresh(), $request, __('Password updated.'));
        });
    }

    // Verification mode code: {code}.
    public function verifyEmail(Request $request, EmailCodes $codes): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:12']]);

        return $this->attempt(function () use ($request, $codes, $data) {
            if (config('authentication.verification.mode') !== 'code') {
                throw AuthFailure::methodDisabled();
            }

            $codes->verify($request->user(), $data['code']);

            return $this->ok(['user' => $this->hooks->userPayload($request->user()->refresh())], __('Email verified.'));
        });
    }

    public function resendEmailVerification(Request $request, EmailCodes $codes, EmailLinks $links): JsonResponse
    {
        return $this->attempt(function () use ($request, $codes, $links) {
            $user = $request->user();

            if ($user->email_verified_at !== null || ! $user->email) {
                return $this->ok(null, __('Your email address is already verified.'));
            }

            match (config('authentication.verification.mode')) {
                'code' => $codes->resend($user),
                'link' => $links->send($user) ?: throw AuthFailure::verificationEmailFailed(),
                default => throw AuthFailure::methodDisabled(),
            };

            return $this->ok(null, __('Verification email sent.'));
        });
    }

    // {phone}: a code to add or change the account's number.
    public function requestPhoneVerification(Request $request, PhoneAuth $phones): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:32']]);

        return $this->attempt(function () use ($request, $phones, $data) {
            $phone = $phones->requestCode($data['phone'], 'verify_phone', $request->user(), $request->ip());

            return $this->ok(['phone' => Phones::mask($phone)], __('A code is on its way.'));
        });
    }

    // {phone, code}
    public function verifyPhone(Request $request, PhoneAuth $phones): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:32'], 'code' => ['required', 'string', 'max:12']]);

        return $this->attempt(function () use ($request, $phones, $data) {
            $phones->confirmPhone($request->user(), $data['phone'], $data['code']);

            return $this->ok(['user' => $this->hooks->userPayload($request->user()->refresh())], __('Mobile number verified.'));
        });
    }

    private function signedIn(Model $user, Request $request, string $message, int $status = 200, array $extra = []): JsonResponse
    {
        $token = $this->hooks->issueToken($user, (string) ($request->input('device_name') ?: 'mobile'));

        return $this->ok($token + ['user' => $this->hooks->userPayload($user)] + $extra, $message, $status);
    }

    private function sendEmailVerification(Model $user): void
    {
        match (config('authentication.verification.mode')) {
            'code' => app(EmailCodes::class)->send($user),
            'link' => app(EmailLinks::class)->send($user),
            default => null,
        };
    }

    private function attempt(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (AuthFailure $e) {
            return response()->json(array_filter([
                'success' => false,
                'message' => $e->getMessage(),
                'code' => $e->reason,
                'retry_after' => $e->context['retry_after'] ?? null,
            ], fn ($value) => $value !== null), $e->status());
        }
    }

    private function ok(?array $data, string $message = '', int $status = 200): JsonResponse
    {
        return response()->json(array_filter(['success' => true, 'message' => $message, 'data' => $data], fn ($value) => $value !== null), $status);
    }
}
