<?php

namespace App\Authentication\Notifications;

use App\Authentication\Verification\EmailLinks;
use Illuminate\Notifications\Messages\MailMessage;

// The sign-up link (EmailLinks): a signed URL to the app's verify route.
class VerifyEmailLink extends AuthMail
{
    public const TYPE = 'verify_email_link';

    public function type(): string
    {
        return self::TYPE;
    }

    protected function data(object $notifiable): array
    {
        return ['url' => EmailLinks::url($notifiable), 'minutes' => EmailLinks::minutes()];
    }

    protected function defaultSubject(array $data): string
    {
        return __('Verify your :app email address', ['app' => $data['app']]);
    }

    protected function content(MailMessage $message, array $data): MailMessage
    {
        return $message
            ->line(__('Please confirm your email address to finish setting up your :app account.', ['app' => $data['app']]))
            ->action(__('Verify email address'), $data['url'])
            ->line(__('This link expires in :count minutes.', ['count' => $data['minutes']]))
            ->line(__('If you did not create an account, you can ignore this email.'));
    }
}
