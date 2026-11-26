<?php

namespace App\Billing\Paddle;

use App\Billing\Paddle\Models\PaddleSubscription;
use App\Billing\Paddle\Models\PaddleTransaction;
use Illuminate\Database\Eloquent\Model;

// What a user can do with their Paddle subscription. Every change applies the entity Paddle returns right away,
// so the app shows the new state before the webhook arrives (the webhook then finds it already applied).
class PaddleBilling
{
    public function __construct(private PaddleClient $paddle, private PaddleSync $sync, private BillingHooks $hooks) {}

    // The subscription that bills the user (newest first; there is normally one).
    public function current(Model $user): ?PaddleSubscription
    {
        return PaddleSubscription::where('user_id', $user->getKey())->billing()->latest('started_at')->latest('id')->first();
    }

    // Paddle.js Checkout.open() options for a new subscription.
    public function checkout(Model $user, string $priceId): array
    {
        if (! $this->hooks->knowsPrice($priceId)) {
            throw BillingException::unknownPrice();
        }

        $discountId = $this->hooks->beforeCheckout($user, $priceId);
        $this->assertNotSubscribed($user);

        return array_filter([
            'items' => [['priceId' => $priceId, 'quantity' => 1]],
            'customer' => $user->paddle_customer_id ? ['id' => $user->paddle_customer_id] : ['email' => $user->email],
            // Ties the purchase to this account even before Paddle's customer is linked to it.
            'customData' => ['user_id' => (string) $user->getKey()],
            'discountId' => $discountId,
        ]);
    }

    // After Paddle.js reports checkout.completed: applies the purchase now instead of waiting for the webhook.
    public function syncCheckout(Model $user, string $transactionId): ?PaddleSubscription
    {
        $entity = $this->paddle->getTransaction($transactionId);
        $owner = (string) ($entity['custom_data']['user_id'] ?? '') === (string) $user->getKey()
            || ($user->paddle_customer_id !== null && ($entity['customer_id'] ?? null) === $user->paddle_customer_id);

        if (! $owner) {
            throw BillingException::notYours();
        }

        if (in_array($entity['status'] ?? null, ['paid', 'completed'], true)) {
            $this->sync->applyTransaction($entity, null, $user);
        }

        return empty($entity['subscription_id']) ? null : $this->sync->applySubscription($this->paddle->getSubscription($entity['subscription_id']), $user);
    }

    // At the end of the paid period; a paused subscription has no next period, so it ends now.
    public function cancel(Model $user): PaddleSubscription
    {
        $subscription = $this->current($user) ?? throw BillingException::noSubscription();

        if ($subscription->cancelsAtPeriodEnd()) {
            return $subscription;
        }

        return $this->sync->applySubscription($subscription->isPaused()
            ? $this->paddle->cancelImmediately($subscription->paddle_subscription_id)
            : $this->paddle->cancelAtPeriodEnd($subscription->paddle_subscription_id), $user);
    }

    // Undoes a scheduled cancel, or resumes a paused subscription.
    public function resume(Model $user): PaddleSubscription
    {
        $subscription = $this->current($user) ?? throw BillingException::noSubscription();

        return match (true) {
            $subscription->isPaused() => $this->sync->applySubscription($this->paddle->resumeImmediately($subscription->paddle_subscription_id), $user),
            $subscription->scheduled_change_action !== null => $this->sync->applySubscription($this->paddle->removeScheduledChange($subscription->paddle_subscription_id), $user),
            default => $subscription,
        };
    }

    // Upgrades and downgrades are prorated and billed immediately.
    public function changePlan(Model $user, string $priceId): PaddleSubscription
    {
        if (! $this->hooks->knowsPrice($priceId)) {
            throw BillingException::unknownPrice();
        }

        $subscription = $this->current($user) ?? throw BillingException::noSubscription();

        if ($subscription->isPaused()) {
            throw BillingException::paused();
        }

        if ($subscription->paddle_price_id === $priceId && ! $subscription->cancelsAtPeriodEnd()) {
            return $subscription;
        }

        // Applied right away, so the local state stays right even if the price change below fails.
        if ($subscription->cancelsAtPeriodEnd()) {
            $subscription = $this->sync->applySubscription($this->paddle->removeScheduledChange($subscription->paddle_subscription_id), $user);
        }

        return $this->sync->applySubscription($this->paddle->changePrice($subscription->paddle_subscription_id, $priceId), $user);
    }

    // Paddle's customer portal: payment method, invoices, cancel.
    public function portalUrl(Model $user): string
    {
        $customerId = $user->paddle_customer_id ?? throw BillingException::noCustomer();

        return $this->paddle->portalUrl($customerId, array_filter([$this->current($user)?->paddle_subscription_id]));
    }

    public function invoiceUrl(Model $user, PaddleTransaction $transaction): string
    {
        if ((string) $transaction->user_id !== (string) $user->getKey()) {
            throw BillingException::notYours();
        }

        return $this->paddle->invoiceUrl($transaction->paddle_transaction_id);
    }

    // Account deletion: stops every subscription of the user now.
    public function cancelAllNow(Model $user): void
    {
        PaddleSubscription::where('user_id', $user->getKey())->billing()->get()->each(function (PaddleSubscription $subscription) use ($user) {
            $this->sync->applySubscription($this->paddle->cancelImmediately($subscription->paddle_subscription_id), $user);
        });
    }

    // A second checkout would start a second subscription and bill twice. Paddle is asked as well, because the
    // webhook of a subscription bought a moment ago may not have arrived yet.
    private function assertNotSubscribed(Model $user): void
    {
        if ($this->current($user)) {
            throw BillingException::subscriptionExists();
        }

        if (! $user->paddle_customer_id) {
            return;
        }

        $live = $this->paddle->listSubscriptions($user->paddle_customer_id, PaddleSubscription::BILLING_STATUSES);

        foreach ($live as $entity) {
            $this->sync->applySubscription($entity, $user);
        }

        if ($live) {
            throw BillingException::subscriptionExists();
        }
    }
}
