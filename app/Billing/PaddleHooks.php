<?php

namespace App\Billing;

use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mansoor\Shared\Billing\Paddle\BillingException;
use Mansoor\Shared\Billing\Paddle\BillingHooks;
use Mansoor\Shared\Billing\Paddle\Models\PaddleSubscription;
use Mansoor\Shared\Billing\Paddle\Models\PaddleTransaction;
use Mansoor\Shared\Billing\Paddle\PaddleBilling;
use UnexpectedValueException;

// PSX's side of Paddle Billing: Paddle prices are subscription_plan_prices.paddle_price_id, and the user's single
// user_subscriptions row follows the Paddle subscription that bills them (or falls back to the default plan).
class PaddleHooks implements BillingHooks
{
    // Users are deleted outright here, so every stored user can be linked.
    public function isBillable(Model $user): bool
    {
        return true;
    }

    public function knowsPrice(string $priceId): bool
    {
        return SubscriptionPlanPrice::where('paddle_price_id', $priceId)->exists();
    }

    public function subscriptionChanged(PaddleSubscription $subscription): void
    {
        $user = $subscription->user;
        if (!$user instanceof User) {
            return;
        }

        $user->ensureActiveSubscription();
        $row = UserSubscription::where('user_id', $user->id)->lockForUpdate()->firstOrFail();
        $before = $row->only(['plan_id', 'status', 'current_period_end']);

        // Resolved here, not injected: PaddleBilling depends on the hooks itself.
        $current = app(PaddleBilling::class)->current($user);

        if ($current) {
            // A subscription Paddle still bills keeps its plan on the row even when it gives no access (paused, or
            // its period plus grace is over, e.g. via PaddleSync::expire): entitlements fall back to the default plan
            // for those (UserSubscription::isPaused/hasLapsed), and access returns as soon as Paddle bills again.
            $price = SubscriptionPlanPrice::where('paddle_price_id', $current->paddle_price_id)->first()
                ?? throw new UnexpectedValueException("Paddle price {$current->paddle_price_id} is not a plan price");

            $row->fill([
                'plan_id' => $price->plan_id,
                'plan_price_id' => $price->id,
                'paddle_subscription_id' => $current->paddle_subscription_id,
                'status' => $current->status,
                'current_period_end' => $current->current_period_ends_at,
                'cancel_at_period_end' => $current->cancelsAtPeriodEnd(),
                'canceled_at' => null,
            ]);
        } elseif ($row->paddle_subscription_id !== null) {
            // A plan granted by an admin (no Paddle subscription on the row) is never taken away here.
            $row->fill([
                'plan_id' => SubscriptionPlan::default()->id,
                'plan_price_id' => null,
                'paddle_subscription_id' => null,
                'status' => 'active',
                'current_period_end' => null,
                'cancel_at_period_end' => false,
                'canceled_at' => $subscription->canceled_at ?? now(),
            ]);
        }

        if ($row->isDirty()) {
            $row->save();
            $this->recordHistory($row, $before, $subscription->paddle_subscription_id);
        }
    }

    // Transactions live in paddle_transactions; PSX keeps no ledger of its own.
    public function transactionChanged(PaddleTransaction $transaction): void
    {
    }

    public function beforeCheckout(Model $user, string $priceId): ?string
    {
        if ($user->email_verified_at === null) {
            throw new BillingException('email_unverified', 'Verify your email before upgrading.');
        }

        $price = SubscriptionPlanPrice::with('plan')->where('paddle_price_id', $priceId)->first();
        if (!$price || !$price->isPurchasable()) {
            throw BillingException::unknownPrice();
        }

        return null;
    }

    private function recordHistory(UserSubscription $row, array $before, string $paddleSubscriptionId): void
    {
        $planChanged = $before['plan_id'] !== $row->plan_id;
        if (!$planChanged && $before['status'] === $row->status) {
            return;
        }

        DB::table('subscription_history')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $row->user_id,
            'subscription_id' => $row->id,
            'action' => $planChanged ? 'plan_changed' : 'status_changed',
            'old_plan_id' => $before['plan_id'],
            'new_plan_id' => $row->plan_id,
            'old_status' => $before['status'],
            'new_status' => $row->status,
            'old_ends_at' => $before['current_period_end'],
            'new_ends_at' => $row->current_period_end,
            'metadata' => json_encode(['paddle_subscription_id' => $paddleSubscriptionId]),
            'created_at' => now(),
        ]);
    }
}
