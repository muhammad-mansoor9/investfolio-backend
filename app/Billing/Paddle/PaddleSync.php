<?php

namespace App\Billing\Paddle;

use App\Billing\Paddle\Models\PaddleAdjustment;
use App\Billing\Paddle\Models\PaddleSubscription;
use App\Billing\Paddle\Models\PaddleTransaction;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use UnexpectedValueException;

// Applies Paddle entities (subscription, transaction, adjustment) to the paddle_* tables, then lets the app react
// through BillingHooks. Webhooks, API actions and paddle:reconcile all go through here, so they behave the same.
//
// - Changes to one subscription or transaction are serialized (advisory lock + row lock): Paddle sends several
//   events at once on checkout and may deliver the same one twice.
// - Paddle's updated_at versions every entity: an older event never overwrites newer state.
// - An entity that cannot be tied to a user or to a known price throws, so the webhook fails and is retried
//   instead of being acknowledged and lost.
class PaddleSync
{
    public function __construct(private PaddleClient $paddle, private BillingHooks $hooks) {}

    public function applySubscription(array $entity, ?Model $user = null): PaddleSubscription
    {
        $id = $this->id($entity, 'sub_');
        $status = $entity['status'] ?? null;

        if (! in_array($status, PaddleSubscription::STATUSES, true)) {
            throw new UnexpectedValueException("Paddle subscription {$id} has an unknown status: {$status}");
        }

        $priceId = $this->planPriceId($entity['items'] ?? [], $status !== 'canceled', $id);

        return DB::transaction(function () use ($entity, $user, $id, $status, $priceId) {
            $this->lock("subscription:{$id}");

            $subscription = PaddleSubscription::where('paddle_subscription_id', $id)->lockForUpdate()->first();
            $version = $this->version($entity);

            if ($subscription?->paddle_updated_at && $version->lessThanOrEqualTo($subscription->paddle_updated_at)) {
                return $subscription;
            }

            // A stored subscription whose user was deleted is still kept up to date; it just gives nobody access.
            $orphaned = $subscription && $subscription->user_id === null;

            if (! $orphaned) {
                $user ??= $subscription?->user ?? $this->resolveUser($entity)
                    ?? throw new UnexpectedValueException("No user for Paddle subscription {$id} (customer ".($entity['customer_id'] ?? 'none').')');

                $this->linkCustomer($user, $entity['customer_id'] ?? null);
            }

            $subscription ??= new PaddleSubscription(['paddle_subscription_id' => $id]);
            $subscription->fill([
                'user_id' => $user?->getKey(),
                'paddle_customer_id' => $entity['customer_id'] ?? throw new UnexpectedValueException("Paddle subscription {$id} has no customer"),
                'paddle_price_id' => $priceId,
                'status' => $status,
                'currency' => $entity['currency_code'] ?? null,
                'current_period_starts_at' => $this->date($entity['current_billing_period']['starts_at'] ?? null),
                'current_period_ends_at' => $this->date($entity['current_billing_period']['ends_at'] ?? null),
                'next_billed_at' => $this->date($entity['next_billed_at'] ?? null),
                'scheduled_change_action' => $entity['scheduled_change']['action'] ?? null,
                'scheduled_change_at' => $this->date($entity['scheduled_change']['effective_at'] ?? null),
                'started_at' => $this->date($entity['started_at'] ?? $entity['first_billed_at'] ?? $entity['created_at'] ?? null),
                'paused_at' => $this->date($entity['paused_at'] ?? null),
                'canceled_at' => $this->date($entity['canceled_at'] ?? null),
                'discount_id' => $entity['discount']['id'] ?? null,
                'paddle_updated_at' => $version,
            ]);

            if ($status === 'canceled') {
                $subscription->pending_action = null;
            }

            $subscription->save();

            if (! $orphaned) {
                $this->hooks->subscriptionChanged($subscription);
            }

            return $subscription;
        });
    }

    // Access ends with time too (period end + grace) when nothing arrives from Paddle: the app re-evaluates it.
    public function expire(PaddleSubscription $subscription): void
    {
        if ($subscription->user_id !== null && ! $subscription->grantsAccess()) {
            DB::transaction(fn () => $this->hooks->subscriptionChanged($subscription));
        }
    }

    // transaction.completed / transaction.paid → completed, transaction.payment_failed → failed.
    public function applyTransaction(array $entity, ?string $paymentStatus = null, ?Model $user = null): PaddleTransaction
    {
        $id = $this->id($entity, 'txn_');

        return DB::transaction(function () use ($entity, $paymentStatus, $user, $id) {
            $this->lock("transaction:{$id}");

            $transaction = PaddleTransaction::where('paddle_transaction_id', $id)->lockForUpdate()->first();
            $subscriptionId = $entity['subscription_id'] ?? null;
            $orphaned = $transaction && $transaction->user_id === null;

            if (! $orphaned) {
                $user ??= $transaction?->user
                    ?? $this->resolveUser($entity)
                    ?? ($subscriptionId ? PaddleSubscription::where('paddle_subscription_id', $subscriptionId)->first()?->user : null)
                    ?? throw new UnexpectedValueException("No user for Paddle transaction {$id}");

                $this->linkCustomer($user, $entity['customer_id'] ?? null);
            }

            $paymentStatus ??= in_array($entity['status'] ?? null, ['paid', 'completed'], true) ? 'completed' : 'pending';

            if ($transaction && PaddleTransaction::PAYMENT_RANK[$transaction->payment_status] > PaddleTransaction::PAYMENT_RANK[$paymentStatus]) {
                $paymentStatus = $transaction->payment_status;
            }

            $totals = $entity['details']['totals'] ?? [];

            $values = [
                'user_id' => $user?->getKey(),
                'paddle_subscription_id' => $subscriptionId,
                'paddle_customer_id' => $entity['customer_id'] ?? null,
                'paddle_price_id' => $this->planPriceId($entity['items'] ?? [], false, $id),
                'payment_status' => $paymentStatus,
                'origin' => $entity['origin'] ?? null,
                'currency' => strtoupper($entity['currency_code'] ?? 'USD'),
                'subtotal' => (int) ($totals['subtotal'] ?? 0),
                'discount' => (int) ($totals['discount'] ?? 0),
                'tax' => (int) ($totals['tax'] ?? 0),
                'grand_total' => (int) ($totals['grand_total'] ?? $totals['total'] ?? 0),
                'discount_id' => $entity['discount_id'] ?? null,
                'invoice_number' => $entity['invoice_number'] ?? null,
                'billed_at' => $this->date($entity['billed_at'] ?? $entity['updated_at'] ?? $entity['created_at'] ?? null),
                'period_starts_at' => $this->date($entity['billing_period']['starts_at'] ?? null),
                'period_ends_at' => $this->date($entity['billing_period']['ends_at'] ?? null),
            ];

            // Transactions carry no version: a transaction.paid delivered after transaction.completed may lack the
            // subscription_id, invoice number or billing period Paddle adds while processing it. A missing value
            // never erases a stored one (a later refund still finds the subscription to cancel).
            if ($transaction) {
                $values = array_filter($values, fn ($value, $column) => $value !== null || $transaction->{$column} === null, ARRAY_FILTER_USE_BOTH);
            }

            $transaction ??= new PaddleTransaction(['paddle_transaction_id' => $id]);
            $transaction->fill($values);
            $transaction->recalculate();
            $transaction->save();

            if ($transaction->user_id !== null) {
                $this->hooks->transactionChanged($transaction);
            }

            return $transaction;
        });
    }

    // adjustment.created / adjustment.updated: refunds, credits, chargebacks. A full refund or a chargeback of the
    // latest payment of a subscription also ends that subscription (canceled right after the transaction commits).
    public function applyAdjustment(array $entity): PaddleAdjustment
    {
        $id = $this->id($entity, 'adj_');
        $transactionId = $entity['transaction_id'] ?? throw new UnexpectedValueException("Paddle adjustment {$id} has no transaction");

        return DB::transaction(function () use ($entity, $id, $transactionId) {
            $this->lock("transaction:{$transactionId}");

            // The charge may not be stored yet (its webhook was lost or failed): fetch it, so the refund lands on it.
            $transaction = PaddleTransaction::where('paddle_transaction_id', $transactionId)->lockForUpdate()->first()
                ?? $this->applyTransaction($this->paddle->getTransaction($transactionId));

            $adjustment = PaddleAdjustment::firstOrNew(['paddle_adjustment_id' => $id]);
            $version = $this->version($entity);

            if ($adjustment->paddle_updated_at && $version->lessThanOrEqualTo($adjustment->paddle_updated_at)) {
                return $adjustment;
            }

            $adjustment->fill([
                'paddle_transaction_id' => $transactionId,
                'paddle_subscription_id' => $entity['subscription_id'] ?? null,
                'action' => $entity['action'] ?? 'unknown',
                'type' => $entity['type'] ?? null,
                'status' => $entity['status'] ?? 'unknown',
                'currency' => strtoupper($entity['currency_code'] ?? $transaction->currency),
                'total' => (int) ($entity['totals']['total'] ?? 0),
                'reason' => $entity['reason'] ?? null,
                'paddle_updated_at' => $version,
            ]);
            $adjustment->save();

            $transaction->recalculate();
            $transaction->save();

            if ($transaction->user_id !== null) {
                $this->hooks->transactionChanged($transaction);
            }

            if (in_array($transaction->status, ['refunded', 'chargeback'], true)) {
                $this->scheduleCancelForReversedPayment($transaction);
            }

            return $adjustment;
        });
    }

    // Subscriptions marked to be canceled (a refunded or charged-back payment). Runs outside any database
    // transaction because it calls Paddle; failures stay pending for paddle:reconcile.
    public function runPendingActions(int $limit = 20): void
    {
        PaddleSubscription::where('pending_action', 'cancel')->limit($limit)->get()->each(function (PaddleSubscription $subscription) {
            try {
                try {
                    $entity = $this->paddle->cancelImmediately($subscription->paddle_subscription_id);
                } catch (PaddleException $e) {
                    // Already canceled (a retry, or canceled in Paddle's dashboard) is fine; anything else waits.
                    $entity = $this->paddle->getSubscription($subscription->paddle_subscription_id);

                    if (($entity['status'] ?? null) !== 'canceled') {
                        throw $e;
                    }
                }

                $this->applySubscription($entity);
            } catch (Throwable $e) {
                Log::error('Paddle subscription could not be canceled after a refund or chargeback', [
                    'subscription_id' => $subscription->paddle_subscription_id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    // The account's user: by the linked Paddle customer, else by custom_data.user_id set at checkout. custom_data
    // comes from the browser, so it never moves a user who is already linked to another Paddle customer.
    public function resolveUser(array $entity): ?Model
    {
        $model = config('paddle.user_model');
        $customerId = $entity['customer_id'] ?? null;

        if ($customerId && ($user = $model::where('paddle_customer_id', $customerId)->first())) {
            return $user;
        }

        $userId = $entity['custom_data']['user_id'] ?? null;

        if (! $this->isKey(new $model, $userId) || ! ($user = $model::find($userId)) || ! $this->hooks->isBillable($user)) {
            return null;
        }

        if ($user->paddle_customer_id !== null && $user->paddle_customer_id !== $customerId) {
            Log::warning('Paddle custom_data.user_id points at a user linked to another Paddle customer', [
                'user_id' => $userId,
                'customer_id' => $customerId,
            ]);

            return null;
        }

        return $user;
    }

    private function scheduleCancelForReversedPayment(PaddleTransaction $transaction): void
    {
        if (! $transaction->paddle_subscription_id) {
            return;
        }

        $latest = PaddleTransaction::where('paddle_subscription_id', $transaction->paddle_subscription_id)
            ->where('payment_status', 'completed')
            ->orderByDesc('billed_at')
            ->value('id');

        // Refunding an old renewal does not end the period the customer is paying for now.
        if ($latest !== $transaction->id) {
            return;
        }

        PaddleSubscription::where('paddle_subscription_id', $transaction->paddle_subscription_id)
            ->where('status', '!=', 'canceled')
            ->update(['pending_action' => 'cancel']);
    }

    private function linkCustomer(Model $user, ?string $customerId): void
    {
        if ($customerId && $user->paddle_customer_id === null && $this->hooks->isBillable($user)) {
            $user->forceFill(['paddle_customer_id' => $customerId])->save();
        }
    }

    // The price of the item that is one of the app's plans (subscriptions may carry add-ons or other items).
    private function planPriceId(array $items, bool $required, string $entityId): ?string
    {
        $priceIds = array_values(array_filter(array_map(fn ($item) => $item['price']['id'] ?? $item['price_id'] ?? null, $items)));

        foreach ($priceIds as $priceId) {
            if ($this->hooks->knowsPrice($priceId)) {
                return $priceId;
            }
        }

        if ($required) {
            throw new UnexpectedValueException("Paddle {$entityId} has no price mapped to a plan: ".(implode(', ', $priceIds) ?: 'none'));
        }

        return $priceIds[0] ?? null;
    }

    private function id(array $entity, string $prefix): string
    {
        $id = $entity['id'] ?? null;

        if (! is_string($id) || ! str_starts_with($id, $prefix)) {
            throw new UnexpectedValueException("Expected a Paddle {$prefix}… id, got ".json_encode($id));
        }

        return $id;
    }

    private function version(array $entity): CarbonInterface
    {
        return $this->date($entity['updated_at'] ?? null) ?? now();
    }

    // Paddle sends UTC; Eloquent stores the wall-clock time, so it must be in the app's timezone.
    private function date(?string $value): ?CarbonInterface
    {
        return $value ? Carbon::parse($value)->setTimezone(config('app.timezone')) : null;
    }

    private function isKey(Model $model, mixed $value): bool
    {
        return match (true) {
            is_int($value) => $model->getKeyType() === 'int',
            ! is_string($value) || $value === '' => false,
            $model->getKeyType() === 'int' => ctype_digit($value),
            default => Str::isUuid($value),
        };
    }

    // Serializes work on one Paddle entity across processes until the surrounding transaction ends.
    private function lock(string $key): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ["paddle:{$key}"]);
    }
}
