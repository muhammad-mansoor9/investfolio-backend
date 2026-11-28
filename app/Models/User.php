<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Mansoor\Shared\Authentication\HasAuthentication;

class User extends Authenticatable
{
    use HasApiTokens;
    use HasAuthentication;
    use HasFactory;
    use Notifiable;

    protected $table = 'users';

    protected $fillable = [
        'name',
        'email',
        'password',
        'google_id',
        'provider',
        'image',
        'is_active',
        'email_verified_at',
        'preferences',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'password'          => 'hashed',
        'is_active'         => 'boolean',
        'preferences'       => 'array',
    ];

    protected static function boot(): void
    {
        parent::boot();
        static::creating(function (self $model) {
            if (empty($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = (string) Str::uuid();
            }
        });
    }

    public function getIncrementing(): bool
    {
        return false;
    }

    public function getKeyType(): string
    {
        return 'string';
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(UserSubscription::class);
    }

    public function ensureActiveSubscription(): UserSubscription
    {
        if ($this->subscription) {
            return $this->subscription;
        }

        $subscription = $this->subscription()->createOrFirst([], [
            'plan_id' => SubscriptionPlan::default()->id,
            'status' => 'active',
            'starts_at' => now(),
        ]);
        $this->setRelation('subscription', $subscription);

        return $subscription;
    }
}
