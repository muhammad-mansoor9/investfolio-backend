<?php

namespace App\Billing\Paddle;

use App\Billing\Paddle\Models\PaddleSubscription;
use App\Billing\Paddle\Models\PaddleTransaction;
use Illuminate\Database\Eloquent\Model;

// What each app decides for itself: which Paddle prices it sells and what a subscription gives the user.
// Bound to the class in config('paddle.hooks'). Called inside the database transaction that stored the change.
interface BillingHooks
{
    // Whether $user may be (re)linked to a Paddle customer: false e.g. for a deleted account, so a later event of its
    // old subscription never takes the customer back from someone who signs up again with the same email.
    public function isBillable(Model $user): bool;

    // Whether $priceId is a price of one of the app's plans. Events with unknown prices fail (and are retried)
    // until the price is mapped, so a misconfigured plan never silently drops a payment.
    public function knowsPrice(string $priceId): bool;

    // A Paddle subscription changed: give the user the plan it pays for, or take it away when
    // $subscription->grantsAccess() is false.
    public function subscriptionChanged(PaddleSubscription $subscription): void;

    // A Paddle transaction was recorded or changed (completed, failed, refunded, charged back).
    public function transactionChanged(PaddleTransaction $transaction): void;

    // Before a checkout opens. Throws (BillingException or the app's own exception) when the user may not buy;
    // returns a Paddle discount id to apply, or null.
    public function beforeCheckout(Model $user, string $priceId): ?string;
}
