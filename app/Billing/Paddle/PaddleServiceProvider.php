<?php

namespace App\Billing\Paddle;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

// Paddle Billing, the same in every app: config/paddle.php, the webhook route, paddle:reconcile (hourly) and the
// app's BillingHooks binding. The webhook route has no middleware: no session, no CSRF, authenticated by its
// signature.
class PaddleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(BillingHooks::class, fn ($app) => $app->make(config('paddle.hooks')));
    }

    public function boot(): void
    {
        // route:cache includes it; registering it again on a cached app would duplicate it.
        if (! $this->app->routesAreCached()) {
            Route::post(config('paddle.webhook_path'), WebhookController::class)->name('paddle.webhook');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([ReconcileCommand::class]);

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('paddle:reconcile')->hourly()->withoutOverlapping()->onOneServer();
            });
        }
    }
}
