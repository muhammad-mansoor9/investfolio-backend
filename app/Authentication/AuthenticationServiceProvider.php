<?php

namespace App\Authentication;

use App\Authentication\Http\AccountApiRoutes;
use App\Authentication\Sms\SmsManager;
use App\Authentication\Sms\SmsSender;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

// Authentication, the same in every app: config/authentication.php, the app's AuthenticationHooks binding, the SMS
// sender, rate limiters the app's routes may use (throttle:auth-login, auth-password, auth-verify, auth-otp), the
// account API for token clients when authentication.api.enabled, and auth:prune-codes (daily).
// The web routes, controllers, tokens and sessions belong to the app.
class AuthenticationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AuthenticationHooks::class, fn ($app) => $app->make(config('authentication.hooks')));
        // An app binding its own SmsSender (before or after this provider) wins.
        $this->app->bindIf(SmsSender::class, fn ($app) => $app->make(SmsManager::class)->sender());
    }

    public function boot(): void
    {
        $this->rateLimiters();

        // route:cache includes them; registering them again on a cached app would duplicate them.
        if (config('authentication.api.enabled', false) && ! $this->app->routesAreCached()) {
            AccountApiRoutes::register();
        }

        if ($this->app->runningInConsole()) {
            $this->commands([PruneCodesCommand::class]);

            if (Methods::phone() || Methods::emailResetVia('code')) {
                $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                    $schedule->command('auth:prune-codes')->daily()->withoutOverlapping()->onOneServer();
                });
            }
        }
    }

    private function rateLimiters(): void
    {
        $limits = (array) config('authentication.throttle', []);

        // Per identifier + IP (typos), per identifier from any IP (one account guessed from many addresses) and per
        // IP (one address trying many accounts). Requests without one (Google) only by IP.
        RateLimiter::for('auth-login', function (Request $request) use ($limits) {
            // The field the sign-in uses (AccountApiController::login: identifier, then email, then phone), normalized
            // so one account is one key however it is typed.
            $raw = $request->input('identifier') ?? $request->input('email') ?? $request->input('phone');
            $identifier = Phones::looksLikePhone($raw) ? (string) Phones::normalize($raw) : mb_strtolower(trim(is_string($raw) ? $raw : ''));
            $ip = (string) $request->ip();

            return array_values(array_filter([
                Limit::perMinute((int) ($limits['login_per_minute'] ?? 5))->by("auth-login|{$identifier}|{$ip}"),
                $identifier !== '' ? Limit::perHour((int) ($limits['login_per_hour_per_email'] ?? 20))->by("auth-login|id|{$identifier}") : null,
                Limit::perMinute((int) ($limits['login_per_minute_per_ip'] ?? 30))->by("auth-login|ip|{$ip}"),
            ]));
        });

        RateLimiter::for('auth-password', fn (Request $request) => Limit::perMinute((int) ($limits['password_per_minute'] ?? 5))->by('auth-password|'.$request->ip()));

        RateLimiter::for('auth-verify', fn (Request $request) => Limit::perMinute((int) ($limits['verify_per_minute'] ?? 10))->by('auth-verify|'.($request->user()?->getAuthIdentifier() ?: $request->ip())));

        // Texts cost money: per IP per minute and per hour (each number also has its own cooldown, OneTimeCodes).
        RateLimiter::for('auth-otp', fn (Request $request) => [
            Limit::perMinute((int) ($limits['otp_per_minute_per_ip'] ?? 5))->by('auth-otp|m|'.$request->ip()),
            Limit::perHour((int) ($limits['otp_per_hour_per_ip'] ?? 20))->by('auth-otp|h|'.$request->ip()),
        ]);
    }
}
