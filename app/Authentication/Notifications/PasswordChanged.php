<?php

namespace App\Authentication\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

// After a reset or a change (config authentication.mail.password_changed): when, from where, and a way back in.
class PasswordChanged extends AuthMail
{
    public const TYPE = 'password_changed';

    public function __construct(public ?string $ip = null) {}

    public function type(): string
    {
        return self::TYPE;
    }

    protected function data(object $notifiable): array
    {
        return [
            'ip' => $this->ip,
            'changed_at' => now()->toDayDateTimeString().' ('.now()->getTimezone()->getName().')',
            'url' => AuthMail::frontendUrl((string) config('authentication.urls.forgot_password', '/')),
        ];
    }

    protected function defaultSubject(array $data): string
    {
        return __('Your :app password was changed', ['app' => $data['app']]);
    }

    protected function content(MailMessage $message, array $data): MailMessage
    {
        $message->line(__('The password of your account was changed on :date.', ['date' => $data['changed_at']]));

        if ($data['ip']) {
            $message->line(__('Request from IP address :ip.', ['ip' => $data['ip']]));
        }

        return $message
            ->line(__('If this was not you, reset your password now and contact support.'))
            ->action(__('Reset password'), $data['url']);
    }
}
