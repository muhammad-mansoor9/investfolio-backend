<?php

namespace App\Billing\Paddle\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One row per Paddle subscription, as Paddle last reported it. Which plan that gives the user is up to the app
// (BillingHooks::subscriptionChanged); whether it gives access at all is decided here, the same in every app.
class PaddleSubscription extends Model
{
    public const STATUSES = ['active', 'trialing', 'past_due', 'paused', 'canceled'];

    // Still billing the customer: a second checkout would charge them twice.
    public const BILLING_STATUSES = ['active', 'trialing', 'past_due', 'paused'];

    protected $table = 'paddle_subscriptions';

    // Microseconds: Paddle's updated_at orders changes that happen within the same second.
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected $casts = [
        'current_period_starts_at' => 'datetime',
        'current_period_ends_at' => 'datetime',
        'next_billed_at' => 'datetime',
        'scheduled_change_at' => 'datetime',
        'started_at' => 'datetime',
        'paused_at' => 'datetime',
        'canceled_at' => 'datetime',
        'paddle_updated_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('paddle.user_model'), 'user_id');
    }

    public function scopeBilling(Builder $query): Builder
    {
        return $query->whereIn('status', self::BILLING_STATUSES);
    }

    // Paid access while active, trialing or past_due (Paddle retries the payment), until the period end plus the
    // grace period: a renewal arrives before that (paddle:reconcile reads it from Paddle if its webhook is lost).
    // A scheduled cancel keeps access until Paddle reports the subscription canceled.
    public function grantsAccess(): bool
    {
        return in_array($this->status, ['active', 'trialing', 'past_due'], true)
            && (! $this->current_period_ends_at || $this->accessEndsAt()->isFuture());
    }

    // When access ends if nothing else happens: renewals are expected before this.
    public function accessEndsAt(): ?CarbonInterface
    {
        return $this->current_period_ends_at?->copy()->addHours((int) config('paddle.grace_hours', 72));
    }

    public function cancelsAtPeriodEnd(): bool
    {
        return $this->scheduled_change_action === 'cancel';
    }

    public function isPaused(): bool
    {
        return $this->status === 'paused';
    }
}
