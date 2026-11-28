<?php

namespace App\Authentication\Notifications;

use App\Authentication\Verification\EmailCodes;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\HtmlString;

// The sign-up code (sent with notifyNow by EmailCodes, so it never waits for the queue).
class VerifyEmailCode extends AuthMail
{
    public const TYPE = 'verify_email_code';

    public function __construct(#[\SensitiveParameter] public string $code) {}

    public function type(): string
    {
        return self::TYPE;
    }

    protected function data(object $notifiable): array
    {
        return ['code' => $this->code, 'minutes' => EmailCodes::minutes()];
    }

    protected function defaultSubject(array $data): string
    {
        return __(':code is your :app verification code', ['code' => $data['code'], 'app' => $data['app']]);
    }

    protected function content(MailMessage $message, array $data): MailMessage
    {
        return $message
            ->line(__('Enter this code on the verification screen to finish creating your account:'))
            ->line(new HtmlString('<p style="font-size:30px;font-weight:700;letter-spacing:8px;text-align:center;margin:24px 0;">'.e($data['code']).'</p>'))
            ->line(__('The code expires in :count minutes.', ['count' => $data['minutes']]))
            ->line(__('If you did not create an account, you can ignore this email.'));
    }
}
