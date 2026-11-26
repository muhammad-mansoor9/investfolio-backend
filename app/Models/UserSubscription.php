<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserSubscription extends PgsqlModel
{
    use HasUuids;

    protected $table = 'user_subscriptions';

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $fillable = [
        'user_id',
        'plan_id',
        'plan_price_id',
        'status',
        'starts_at',
        'current_period_end',
        'paddle_subscription_id',
        'cancel_at_period_end',
        'canceled_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'current_period_end' => 'datetime',
        'canceled_at' => 'datetime',
        'cancel_at_period_end' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlanPrice::class, 'plan_price_id');
    }

    /**
     * A paid Paddle subscription exists (in any non-canceled state, including paused).
     */
    public function hasPaddleSubscription(): bool
    {
        return $this->paddle_subscription_id !== null && !$this->plan->is_default;
    }

    public function isPaused(): bool
    {
        return $this->status === 'paused' && $this->hasPaddleSubscription();
    }

    /**
     * The paid period plus the grace period (config paddle.grace_hours) is over and no renewal arrived, as in
     * PaddleSubscription::grantsAccess(). Checked when entitlements are read, so access ends on time even before
     * paddle:reconcile or a webhook updates the row.
     */
    public function hasLapsed(): bool
    {
        return in_array($this->status, ['active', 'trialing', 'past_due'], true)
            && $this->hasPaddleSubscription()
            && $this->current_period_end !== null
            && $this->current_period_end->copy()->addHours((int) config('paddle.grace_hours', 72))->isPast();
    }

    /**
     * Paid features are currently granted: a purchased plan, or one granted directly without Paddle.
     * A paused or lapsed subscription keeps its plan but not its features.
     */
    public function isPaid(): bool
    {
        return !$this->plan->is_default && !$this->isPaused() && !$this->hasLapsed();
    }
}
