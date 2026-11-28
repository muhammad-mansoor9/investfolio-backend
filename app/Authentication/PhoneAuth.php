<?php

namespace App\Authentication;

use App\Authentication\Otp\OneTimeCodes;
use App\Authentication\Sms\SmsSender;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Throwable;

// Signing in and up with a mobile number: codes by SMS (method phone_otp) and phone + password (phone_password).
//
// requestCode() answers the same way whether or not the number has an account: the cooldown applies to every
// number, and the text is sent after the response (so a known number is not slower), except for verify_phone
// (a signed-in user adding a number), whose send failure is reported.
class PhoneAuth
{
    public const PURPOSES = ['login', 'register', 'reset_password', 'verify_phone'];

    public function __construct(
        private Accounts $accounts,
        private OneTimeCodes $codes,
        private AuthenticationHooks $hooks,
    ) {}

    // Throws AuthFailure invalid_phone | method_disabled | verification_wait | phone_taken (verify_phone) | sms_failed (verify_phone).
    // $user: the signed-in user, for verify_phone.
    public function requestCode(mixed $phone, string $purpose, ?Model $user = null, ?string $ip = null): string
    {
        $phone = Phones::normalize($phone) ?? throw AuthFailure::invalidPhone();

        match ($purpose) {
            'login' => Methods::assert('phone_otp'),
            'register', 'reset_password' => Methods::assert('phone_password'),
            'verify_phone' => Methods::phone() ? null : throw AuthFailure::methodDisabled(),
            default => throw AuthFailure::methodDisabled(),
        };

        if ($purpose === 'verify_phone' && (! $user || $this->accounts->phoneTaken($phone, $user->getKey()))) {
            throw AuthFailure::phoneTaken();
        }

        $this->codes->throttle($phone, $purpose);

        if (! $this->shouldSend($phone, $purpose)) {
            return $phone;
        }

        if ($purpose === 'verify_phone') {
            $this->text($phone, $this->message($purpose, $phone, $this->codes->issue('sms', $phone, $purpose, $ip)), true);
        } else {
            // The code is made after the response too, so a known number is not slower to answer.
            AfterResponse::run(fn () => $this->text($phone, $this->message($purpose, $phone, $this->codes->issue('sms', $phone, $purpose, $ip)), false));
        }

        return $phone;
    }

    // Method phone_otp: sign in with the code; a new number creates the account when config
    // authentication.phone.otp_signup is on. $data: the app's registration fields, or a callable returning them
    // (e.g. validating the request): called only for a new number and only once the code is proven, so a wrong code
    // never tells whether the number has an account, and a validation error keeps the code usable.
    // Returns [user, created]. Throws AuthFailure invalid_phone | code_expired | code_invalid | invalid_credentials
    // (new number, sign-up off) | account_inactive.
    public function loginWithCode(mixed $phone, mixed $code, array|callable $data = []): array
    {
        Methods::assert('phone_otp');
        $phone = Phones::normalize($phone) ?? throw AuthFailure::invalidPhone();

        [$user, $fields] = $this->codes->consume($phone, 'login', $code, function () use ($phone, $data) {
            $user = $this->accounts->findByPhone($phone);

            if (! $user && ! config('authentication.phone.otp_signup', true)) {
                throw AuthFailure::invalidCredentials();
            }

            return [$user, $user ? [] : (is_callable($data) ? $data() : $data)];
        });

        return DB::transaction(function () use ($phone, $user, $fields) {
            $created = false;

            if (! $user) {
                // Fresh: the database fills defaults (is_active, status…) the model may not hold yet.
                $user = $this->hooks->createUser(array_merge($fields, [Accounts::phoneColumn() => $phone]), 'phone_otp')->refresh();
                $created = true;
            }

            if (! $this->hooks->isActive($user)) {
                throw AuthFailure::inactive();
            }

            // The code proves the number.
            $user->forceFill([Accounts::phoneColumn() => $phone, 'phone_verified_at' => $user->phone_verified_at ?? now()])->save();

            return [$user, $created];
        });
    }

    // Method phone_password: a new account with a number proven by a 'register' code and a password.
    // Throws AuthFailure invalid_phone | phone_taken | code_expired | code_invalid.
    public function register(mixed $phone, mixed $code, string $password, array $data = []): Model
    {
        Methods::assert('phone_password');
        $phone = Phones::normalize($phone) ?? throw AuthFailure::invalidPhone();

        // Only once the code is proven, so a wrong code never tells whether the number is taken.
        $this->codes->consume($phone, 'register', $code, function () use ($phone) {
            if ($this->accounts->phoneTaken($phone)) {
                throw AuthFailure::phoneTaken();
            }
        });

        return DB::transaction(function () use ($phone, $password, $data) {
            $user = $this->hooks->createUser(array_merge($data, [Accounts::phoneColumn() => $phone]), 'phone_password');
            $user->forceFill([
                Accounts::phoneColumn() => $phone,
                'phone_verified_at' => now(),
                'password' => Hash::make($password),
            ])->save();

            return $user;
        });
    }

    // A signed-in user adds or changes their number with a 'verify_phone' code.
    // Throws AuthFailure invalid_phone | phone_taken | code_expired | code_invalid.
    public function confirmPhone(Model $user, mixed $phone, mixed $code): void
    {
        $phone = Phones::normalize($phone) ?? throw AuthFailure::invalidPhone();

        if ($this->accounts->phoneTaken($phone, $user->getKey())) {
            throw AuthFailure::phoneTaken();
        }

        $this->codes->consume($phone, 'verify_phone', $code);
        $user->forceFill([Accounts::phoneColumn() => $phone, 'phone_verified_at' => now()])->save();
    }

    // Who gets a code: login → an active account, or anyone when sign-up by code is on; register → a free number;
    // reset_password → an account that may reset; verify_phone → always (checked above).
    private function shouldSend(string $phone, string $purpose): bool
    {
        $user = $this->accounts->findByPhone($phone);

        return match ($purpose) {
            'login' => $user ? $this->hooks->isActive($user) : (bool) config('authentication.phone.otp_signup', true),
            'register' => $user === null,
            'reset_password' => $user !== null && $user->phone_verified_at !== null && $this->hooks->canResetPassword($user),
            default => true,
        };
    }

    private function message(string $purpose, string $phone, string $code): string
    {
        $data = ['code' => $code, 'minutes' => OneTimeCodes::minutes(), 'app' => Notifications\AuthMail::appName()];
        $message = $purpose === 'reset_password'
            ? __(':code is your :app password reset code. It expires in :minutes minutes. Never share it.', $data)
            : __(':code is your :app verification code. It expires in :minutes minutes. Never share it.', $data);

        return $this->hooks->sms($purpose, $message, $phone, $data);
    }

    private function text(string $phone, string $message, bool $report): void
    {
        try {
            app(SmsSender::class)->send($phone, $message);
        } catch (Throwable $e) {
            Log::error('Auth SMS failed', ['to' => Phones::mask($phone), 'error' => $e->getMessage()]);

            if ($report) {
                throw AuthFailure::smsFailed();
            }
        }
    }
}
