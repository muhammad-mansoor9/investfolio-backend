<?php

namespace App\Authentication\Notifications;

use App\Authentication\AuthenticationHooks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// Base of the module's emails. Queued (sent at once with QUEUE_CONNECTION=sync), in the recipient's language when
// the user model implements HasLocalePreference, through the app's mail theme (resources/views/vendor/mail).
//
// Each app can change any of them without touching the module, from the lightest to the heaviest:
// 1. translations: every text goes through __() (lang/<locale>.json), ":app" is config authentication.mail.app_name;
// 2. config authentication.mail.subjects.<type>: another subject (":app" and the data keys are replaced);
// 3. config authentication.mail.views.<type>: its own template, a Markdown view name ('emails.reset') or
//    ['html' => view, 'text' => view] for a plain Blade email; it receives the data below;
// 4. AuthenticationHooks::mail(): the final MailMessage, to change or replace.
// Data given to templates: app, user, name (greeting name or null), support_email, plus each email's own (url,
// code, minutes, ip, changed_at) and whatever AuthenticationHooks::mailData() adds.
abstract class AuthMail extends Notification implements ShouldQueue
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    abstract public function type(): string;

    // This email's own template data.
    abstract protected function data(object $notifiable): array;

    abstract protected function defaultSubject(array $data): string;

    // The module's own content, used when the app gives no view.
    abstract protected function content(MailMessage $message, array $data): MailMessage;

    public function toMail(object $notifiable): MailMessage
    {
        $hooks = app(AuthenticationHooks::class);
        $data = array_merge([
            'app' => self::appName(),
            'user' => $notifiable,
            'name' => $notifiable->first_name ?? $notifiable->name ?? null,
            'support_email' => config('authentication.mail.support_email'),
        ], $this->data($notifiable), $hooks->mailData($notifiable));

        $message = (new MailMessage)->subject($this->subject($data));
        $view = config('authentication.mail.views.'.$this->type());

        if (is_string($view) && $view !== '') {
            $message->markdown($view, $data);
        } elseif (is_array($view) && ! empty($view['html'])) {
            $message->view(array_filter([$view['html'], $view['text'] ?? null]), $data);
        } else {
            $message->greeting($data['name'] ? __('Hi :name,', ['name' => $data['name']]) : __('Hello!'));
            $message = $this->content($message, $data);
        }

        return $hooks->mail($this->type(), $message, $notifiable, $data);
    }

    public static function appName(): string
    {
        return (string) (config('authentication.mail.app_name') ?: config('app.name'));
    }

    // The web app's address for $path ("/reset-password?…" or a full URL).
    public static function frontendUrl(string $path): string
    {
        return preg_match('#^https?://#', $path) ? $path : rtrim((string) config('authentication.frontend_url'), '/').'/'.ltrim($path, '/');
    }

    private function subject(array $data): string
    {
        $custom = config('authentication.mail.subjects.'.$this->type());

        if (! is_string($custom) || $custom === '') {
            return $this->defaultSubject($data);
        }

        $replace = array_filter($data, fn ($value) => is_scalar($value));

        return __($custom, $replace);
    }
}
