<?php

namespace App\Billing\Paddle\Models;

use Illuminate\Database\Eloquent\Model;

// Refunds, credits and chargebacks of a Paddle transaction. total is in the currency's minor unit.
class PaddleAdjustment extends Model
{
    protected $table = 'paddle_adjustments';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected $casts = [
        'total' => 'integer',
        'paddle_updated_at' => 'datetime',
    ];
}
