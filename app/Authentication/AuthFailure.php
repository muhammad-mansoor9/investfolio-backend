<?php

namespace App\Authentication;

use RuntimeException;

// An auth step that cannot go on. $reason is a stable code the app maps to its own JSON (or redirect) and status;
// the message is safe to show and goes through __() so the app's translations apply.
class AuthFailure extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly array $context = [])
    {
        parent::__construct($message);
    }

    // Unknown email, wrong password, or an account without a password whose app does not say so.
    public static function invalidCredentials(): self
    {
        return new self('invalid_credentials', __('Invalid email or password.'));
    }

    // The email and password are right for no account because the account has no password: it signs in with Google.
    // Only raised when that is the case and the password was not checked against anything.
    public static function passwordNotSet(bool $hasGoogle): self
    {
        return new self('password_not_set', __('This account uses Google Sign-In. Please use the Google button to sign in.'), ['google' => $hasGoogle]);
    }

    public static function inactive(): self
    {
        return new self('account_inactive', __('Your account is inactive or blocked. Please contact support.'));
    }

    public static function googleFailed(): self
    {
        return new self('google_failed', __('Google sign-in failed. Please try again.'));
    }

    public static function googleState(): self
    {
        return new self('invalid_state', __('Google sign-in failed. Please try again.'));
    }

    public static function googleEmailUnverified(): self
    {
        return new self('email_not_verified', __('Your Google email address is not verified.'));
    }

    public static function googleConflict(): self
    {
        return new self('google_conflict', __('An account with this email already exists with a different Google account.'));
    }

    public static function currentPassword(): self
    {
        return new self('current_password', __('The current password is not correct.'));
    }

    public static function resetInvalid(): self
    {
        return new self('invalid_reset_token', __('This password reset link is invalid or has expired. Please request a new one.'));
    }

    public static function resetCodeInvalid(): self
    {
        return new self('invalid_reset_code', __('This code is invalid or has expired. Please request a new one.'));
    }

    public static function codeExpired(): self
    {
        return new self('code_expired', __('This code has expired. Send a new one.'));
    }

    public static function codeWrong(): self
    {
        return new self('code_invalid', __('That code is not right. Check the email and try again.'));
    }

    public static function verificationWait(int $seconds): self
    {
        return new self('verification_wait', __('Please wait :seconds seconds before asking for a new code.', ['seconds' => $seconds]), ['retry_after' => $seconds]);
    }

    public static function verificationEmailFailed(): self
    {
        return new self('verification_email_failed', __('We could not send the email right now. Please try again shortly.'));
    }

    public static function smsFailed(): self
    {
        return new self('sms_failed', __('We could not send the text message right now. Please try again shortly.'));
    }

    public static function invalidPhone(): self
    {
        return new self('invalid_phone', __('Enter a valid mobile number with its country code.'));
    }

    public static function phoneTaken(): self
    {
        return new self('phone_taken', __('This mobile number is already used by another account.'));
    }

    public static function methodDisabled(): self
    {
        return new self('method_disabled', __('This sign-in method is not available.'));
    }

    // The HTTP status the module's own API answers with; apps with their own controllers may choose others.
    public function status(): int
    {
        return match ($this->reason) {
            'invalid_credentials', 'google_failed' => 401,
            'password_not_set', 'invalid_state' => 400,
            'account_inactive', 'email_not_verified', 'method_disabled' => 403,
            'google_conflict', 'phone_taken' => 409,
            'verification_wait' => 429,
            'verification_email_failed', 'sms_failed' => 503,
            default => 422,
        };
    }
}
