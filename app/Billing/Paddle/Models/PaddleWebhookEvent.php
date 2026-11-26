<?php

namespace App\Billing\Paddle\Models;

use Illuminate\Database\Eloquent\Model;

// Every verified Paddle notification, once per event_id. received → processed | ignored | failed; failed and stuck
// events are processed again by paddle:reconcile.
class PaddleWebhookEvent extends Model
{
    public const DONE = ['processed', 'ignored'];

    protected $table = 'paddle_webhook_events';

    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'occurred_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    public function isDone(): bool
    {
        return in_array($this->status, self::DONE, true);
    }
}
