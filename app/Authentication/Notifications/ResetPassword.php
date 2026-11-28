<?php

namespace App\Authentication\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

// "Forgot password": a link to the web app's reset form, config authentication.urls.reset_password with {token}
// and {email} replaced (URL-encoded).
class ResetPassword extends AuthMail
{
    public const TYPE = 'reset_password';

    public function __construct(#[\SensitiveParameter] public string $token) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public static function url(object $notifiable, string $token): string
    {
        $email = method_exists($notifiable, 'getEmailForPasswordReset') ? $notifiable->getEmailForPasswordReset() : $notifiable->email;

        return AuthMail::frontendUrl(strtr((string) config('authentication.urls.reset_password'), [
            '{token}' => urlencode($token),
            '{email}' => urlencode((string) $email),
        ]));
    }

    protected function data(object $notifiable): array
    {
        $broker = config('authentication.passwords.broker') ?: config('auth.defaults.passwords');

        return [
            'url' => self::url($notifiable, $this->token),
            'token' => $this->token,
            'minutes' => (int) config("auth.passwords.{$broker}.expire", 60),
        ];
    }

    protected function defaultSubject(array $data): string
    {
        return __('Reset your :app password', ['app' => $data['app']]);
    }

    protected function content(MailMessage $message, array $data): MailMessage
    {
        return $message
            ->line(__('We received a request to reset the password of your account.'))
            ->action(__('Reset password'), $data['url'])
            ->line(__('This link expires in :count minutes.', ['count' => $data['minutes']]))
            ->line(__('If you did not ask for a new password, ignore this email; your password stays the same.'));
    }
}
