<?php

namespace App\Billing\Paddle;

use App\Billing\Paddle\Models\PaddleSubscription;
use App\Billing\Paddle\Models\PaddleWebhookEvent;
use Illuminate\Console\Command;
use Throwable;

// Hourly: keeps the paddle_* tables right when webhooks are late, lost or failed.
// - Subscriptions whose period has ended (a renewal is due) or that are past due are read again from Paddle; if
//   Paddle cannot be reached, access still ends once the period plus the grace period is over.
// - Refunded or charged-back subscriptions still waiting to be canceled are canceled.
// - Failed events, and events stuck in "received", are processed again (up to 10 attempts within 7 days).
// - Processed and ignored events older than 90 days are deleted.
class ReconcileCommand extends Command
{
    protected $signature = 'paddle:reconcile {--subscription= : Refresh one Paddle subscription (sub_…) only}';

    protected $description = 'Re-read due Paddle subscriptions, retry failed webhooks and prune old events';

    public function handle(PaddleClient $paddle, PaddleSync $sync, WebhookProcessor $processor): int
    {
        if ($id = $this->option('subscription')) {
            $sync->applySubscription($paddle->getSubscription($id));
            $this->info("Refreshed {$id}.");

            return self::SUCCESS;
        }

        $due = PaddleSubscription::whereIn('status', ['active', 'trialing', 'past_due'])
            ->where(fn ($query) => $query->where('status', 'past_due')->orWhere('current_period_ends_at', '<=', now()))
            // Least recently checked first, so subscriptions that keep failing never starve the others.
            ->orderBy('updated_at')
            ->limit(200)
            ->get();

        $refreshed = 0;

        foreach ($due as $subscription) {
            try {
                $subscription = $sync->applySubscription($paddle->getSubscription($subscription->paddle_subscription_id));
                $refreshed++;
            } catch (Throwable $e) {
                $this->warn("{$subscription->paddle_subscription_id}: {$e->getMessage()}");
            }

            // No renewal from Paddle (or Paddle unreachable): access still ends once the period plus grace is over.
            $sync->expire($subscription->refresh());
            PaddleSubscription::whereKey($subscription->getKey())->update(['updated_at' => now()]);
        }

        $sync->runPendingActions(100);

        $retry = PaddleWebhookEvent::where('attempts', '<', 10)
            ->where('created_at', '>=', now()->subDays(7))
            ->where(fn ($query) => $query->where('status', 'failed')
                ->orWhere(fn ($stuck) => $stuck->where('status', 'received')->where('created_at', '<=', now()->subMinutes(10))))
            ->orderBy('occurred_at')
            ->limit(200)
            ->get();

        $retried = 0;

        foreach ($retry as $event) {
            try {
                $processor->process($event);
                $retried++;
            } catch (Throwable) {
                // Recorded on the event; tried again next run.
            }
        }

        $pruned = PaddleWebhookEvent::whereIn('status', PaddleWebhookEvent::DONE)->where('created_at', '<', now()->subDays(90))->delete();

        $this->info("Refreshed {$refreshed}/{$due->count()} subscriptions, reprocessed {$retried}/{$retry->count()} events, pruned {$pruned}.");

        return self::SUCCESS;
    }
}
