<?php

namespace App\Billing\Paddle\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// One row per Paddle transaction (a charge or a failed charge). Amounts are integers in the currency's minor
// unit (cents), as Paddle sends them. payment_status only moves forward; status adds refunds and chargebacks.
class PaddleTransaction extends Model
{
    public const PAYMENT_RANK = ['pending' => 0, 'failed' => 1, 'completed' => 2];

    protected $table = 'paddle_transactions';

    protected $guarded = ['id'];

    protected $casts = [
        'subtotal' => 'integer',
        'discount' => 'integer',
        'tax' => 'integer',
        'grand_total' => 'integer',
        'refunded_total' => 'integer',
        'billed_at' => 'datetime',
        'period_starts_at' => 'datetime',
        'period_ends_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('paddle.user_model'), 'user_id');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(PaddleAdjustment::class, 'paddle_transaction_id', 'paddle_transaction_id');
    }

    // Refunded amount and status from the approved adjustments.
    public function recalculate(): void
    {
        $approved = $this->adjustments()->where('status', 'approved')->get();
        $chargebacks = $approved->where('action', 'chargeback')->count() - $approved->where('action', 'chargeback_reverse')->count();

        $this->refunded_total = (int) $approved->where('action', 'refund')->sum('total');
        $this->status = match (true) {
            $chargebacks > 0 => 'chargeback',
            $this->payment_status === 'completed' && $this->grand_total > 0 && $this->refunded_total >= $this->grand_total => 'refunded',
            $this->payment_status === 'completed' && $this->refunded_total > 0 => 'partially_refunded',
            default => $this->payment_status,
        };
    }
}
