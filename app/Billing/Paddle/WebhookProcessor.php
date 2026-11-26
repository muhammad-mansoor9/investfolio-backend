<?php

namespace App\Billing\Paddle;

use App\Billing\Paddle\Models\PaddleWebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

// Runs one stored webhook event. Used by the webhook endpoint and by paddle:reconcile for failed or stuck events.
class WebhookProcessor
{
    public function __construct(private PaddleSync $sync) {}

    // Throws when processing failed; the event is then marked failed so it is retried.
    public function process(PaddleWebhookEvent $event): void
    {
        try {
            DB::transaction(function () use ($event) {
                // A concurrent delivery of the same event waits here, then sees it done.
                $locked = PaddleWebhookEvent::whereKey($event->getKey())->lockForUpdate()->firstOrFail();

                if ($locked->isDone()) {
                    return;
                }

                $handled = $this->dispatch($locked->event_type, $locked->payload['data'] ?? []);

                $locked->forceFill([
                    'status' => $handled ? 'processed' : 'ignored',
                    'attempts' => $locked->attempts + 1,
                    'error' => null,
                    'processed_at' => now(),
                ])->save();
            });
        } catch (Throwable $e) {
            $event->refresh()->forceFill([
                'status' => 'failed',
                'attempts' => $event->attempts + 1,
                'error' => mb_substr($e::class.': '.$e->getMessage(), 0, 2000),
            ])->save();

            Log::error('Paddle webhook processing failed', [
                'event_id' => $event->event_id,
                'event_type' => $event->event_type,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    private function dispatch(string $type, array $data): bool
    {
        if (str_starts_with($type, 'subscription.')) {
            $this->sync->applySubscription($data);

            return true;
        }

        switch ($type) {
            case 'transaction.completed':
            case 'transaction.paid':
                $this->sync->applyTransaction($data, 'completed');

                return true;
            case 'transaction.payment_failed':
                $this->sync->applyTransaction($data, 'failed');

                return true;
            case 'adjustment.created':
            case 'adjustment.updated':
                $this->sync->applyAdjustment($data);

                return true;
            default:
                return false;
        }
    }
}
