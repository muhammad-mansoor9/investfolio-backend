<?php

namespace App\Billing\Paddle;

use App\Billing\Paddle\Models\PaddleWebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

// POST config('paddle.webhook_path'): Paddle's notification destination. Every event is stored before it is
// processed. Paddle expects a 200 within 5 seconds and retries anything else (sandbox: 3 attempts within minutes;
// live: up to 60 over about 2 days), and paddle:reconcile retries failed events as well.
class WebhookController
{
    public function __construct(private WebhookProcessor $processor, private PaddleSync $sync) {}

    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('paddle.webhook_secret');

        if ($secret === '') {
            Log::critical('PADDLE_WEBHOOK_SECRET is not set: every Paddle webhook is refused.');

            return response()->json(['error' => 'Webhook not configured'], 401);
        }

        $rawBody = $request->getContent();

        if (! WebhookSignature::verify($rawBody, $request->header('Paddle-Signature'), $secret)) {
            return response()->json(['error' => 'Invalid signature'], 401);
        }

        $payload = json_decode($rawBody, true);

        if (! is_array($payload) || empty($payload['event_id']) || empty($payload['event_type']) || ! is_array($payload['data'] ?? null)) {
            return response()->json(['error' => 'Malformed event'], 400);
        }

        PaddleWebhookEvent::query()->insertOrIgnore([
            'event_id' => $payload['event_id'],
            'event_type' => $payload['event_type'],
            'occurred_at' => isset($payload['occurred_at']) ? Carbon::parse($payload['occurred_at'])->setTimezone(config('app.timezone')) : now(),
            'payload' => json_encode($payload),
            'status' => 'received',
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $event = PaddleWebhookEvent::where('event_id', $payload['event_id'])->firstOrFail();

        if ($event->isDone()) {
            return response()->json(['received' => true]);
        }

        try {
            $this->processor->process($event);
        } catch (Throwable) {
            return response()->json(['error' => 'Processing failed'], 500);
        }

        // Cancels after a refund or chargeback call Paddle: done once the response is sent, so a slow Paddle
        // never makes this delivery time out (paddle:reconcile retries what fails).
        app()->terminating(fn () => $this->sync->runPendingActions());

        return response()->json(['received' => true]);
    }
}
