<?php

namespace App\Authentication\Notifications;

use App\Authentication\Otp\OneTimeCodes;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\HtmlString;

// "Forgot password" by code (config authentication.passwords.reset_via has 'code'): for apps that cannot open a
// reset link, such as mobile apps. Sent with notifyNow by Passwords::sendResetCode.
class ResetPasswordCode extends AuthMail
{
    public const TYPE = 'reset_password_code';

    public function __construct(#[\SensitiveParameter] public string $code) {}

    public function type(): string
    {
        return self::TYPE;
    }

    protected function data(object $notifiable): array
    {
        return ['code' => $this->code, 'minutes' => OneTimeCodes::minutes()];
    }

    protected function defaultSubject(array $data): string
    {
        return __(':code is your :app password reset code', ['code' => $data['code'], 'app' => $data['app']]);
    }

    protected function content(MailMessage $message, array $data): MailMessage
    {
        return $message
            ->line(__('We received a request to reset the password of your account. Enter this code in the app:'))
            ->line(new HtmlString('<p style="font-size:30px;font-weight:700;letter-spacing:8px;text-align:center;margin:24px 0;">'.e($data['code']).'</p>'))
            ->line(__('The code expires in :count minutes.', ['count' => $data['minutes']]))
            ->line(__('If you did not ask for a new password, ignore this email; your password stays the same.'));
    }
}
