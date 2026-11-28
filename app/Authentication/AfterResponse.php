<?php

namespace App\Authentication;

// Work that must not slow the answer down or reveal by its timing whether an account exists (reset emails, texts).
// It runs once when the app terminates after the response. Not through the bus: a sync queue would serialize the
// closure with its services. Outside an HTTP request (queue workers, artisan) it runs at once, since nothing would
// terminate the app afterwards.
class AfterResponse
{
    public static function run(callable $job): void
    {
        $app = app();

        if ($app->runningInConsole() && ! $app->runningUnitTests()) {
            $job();

            return;
        }

        // A long-lived app (tests, Octane-like servers) runs every terminating callback again at each later request.
        $done = false;
        $app->terminating(function () use ($job, &$done) {
            if (! $done) {
                $done = true;
                $job();
            }
        });
    }
}
