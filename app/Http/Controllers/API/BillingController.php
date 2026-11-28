<?php

namespace App\Http\Controllers\API;

use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\EntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Mansoor\Shared\Billing\Paddle\BillingException;
use Mansoor\Shared\Billing\Paddle\Models\PaddleTransaction;
use Mansoor\Shared\Billing\Paddle\PaddleBilling;
use Mansoor\Shared\Billing\Paddle\PaddleException;

// The user's Paddle subscription, through the shared module (package mansoor/laravel-shared). Every change applies Paddle's
// answer right away, so responses show the new state before the webhook arrives.
class BillingController extends BaseController
{
    private const ZERO_DECIMAL_CURRENCIES = ['JPY', 'KRW'];

    public function __construct(private PaddleBilling $billing, private EntitlementService $entitlements)
    {
    }

    public function subscription(Request $request): JsonResponse
    {
        return $this->sendResponse($this->subscriptionPayload($request->user()), 'Subscription retrieved');
    }

    // Paddle.js Checkout.open() options: items, customer, customData and, when one applies, discountId.
    public function checkout(Request $request): JsonResponse
    {
        $data = $request->validate(['price_id' => 'required|uuid']);

        $price = SubscriptionPlanPrice::with('plan')->find($data['price_id']);
        if (!$price || !$price->isPurchasable()) {
            return $this->errorResponse('This plan is not available for purchase.', 422, ['code' => 'unknown_price']);
        }

        return $this->withPaddle(fn () => $this->sendResponse(
            $this->billing->checkout($request->user(), $price->paddle_price_id),
            'Checkout ready'
        ));
    }

    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate(['transaction_id' => ['required', 'string', 'regex:/^txn_[a-z0-9]+$/']]);
        $user = $request->user();

        return $this->withPaddle(function () use ($data, $user) {
            $this->billing->syncCheckout($user, $data['transaction_id']);

            return $this->sendResponse($this->subscriptionPayload($user->refresh()), 'Subscription updated');
        }, 'Payment received — activation is pending; it will complete automatically shortly.');
    }

    public function portal(Request $request): JsonResponse
    {
        return $this->withPaddle(fn () => $this->sendResponse(['url' => $this->billing->portalUrl($request->user())], 'Portal session created'));
    }

    public function cancel(Request $request): JsonResponse
    {
        return $this->changed($request->user(), fn (User $user) => $this->billing->cancel($user));
    }

    public function resume(Request $request): JsonResponse
    {
        return $this->changed($request->user(), fn (User $user) => $this->billing->resume($user));
    }

    public function changePlan(Request $request): JsonResponse
    {
        $data = $request->validate(['price_id' => 'required|uuid']);

        $price = SubscriptionPlanPrice::with('plan')->find($data['price_id']);
        if (!$price || !$price->isPurchasable()) {
            return $this->errorResponse('This plan is not available.', 422, ['code' => 'unknown_price']);
        }

        return $this->changed($request->user(), fn (User $user) => $this->billing->changePlan($user, $price->paddle_price_id));
    }

    public function transactions(Request $request): JsonResponse
    {
        $transactions = PaddleTransaction::where('user_id', $request->user()->id)
            ->orderByDesc('billed_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $labels = SubscriptionPlanPrice::with('plan')
            ->whereIn('paddle_price_id', $transactions->pluck('paddle_price_id')->filter()->unique()->values())
            ->get()
            ->mapWithKeys(fn (SubscriptionPlanPrice $price) => [$price->paddle_price_id => $price->label()]);

        return $this->sendResponse(['transactions' => $transactions->map(fn (PaddleTransaction $transaction) => [
            'id' => (string) $transaction->id,
            'amount' => $this->decimalAmount($transaction->grand_total, $transaction->currency),
            'refunded_amount' => $this->decimalAmount($transaction->refunded_total, $transaction->currency),
            'currency' => trim($transaction->currency),
            'status' => $transaction->status,
            'billed_at' => ($transaction->billed_at ?? $transaction->created_at)?->toIso8601String(),
            'invoice_number' => $transaction->invoice_number,
            'description' => $labels[$transaction->paddle_price_id] ?? 'Investfolio subscription',
        ])], 'Transactions retrieved');
    }

    public function invoice(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $transaction = PaddleTransaction::where('user_id', $user->id)->find($id);
        if (!$transaction) {
            return $this->notFoundResponse('Transaction not found.');
        }

        return $this->withPaddle(fn () => $this->sendResponse(['url' => $this->billing->invoiceUrl($user, $transaction)], 'Invoice link created'));
    }

    private function changed(User $user, callable $action): JsonResponse
    {
        return $this->withPaddle(function () use ($user, $action) {
            $action($user);

            return $this->sendResponse($this->subscriptionPayload($user->refresh()), 'Subscription updated');
        });
    }

    /**
     * $unappliedMessage is returned when Paddle succeeded but its entity can't be applied locally (e.g. a price
     * missing from subscription_plan_prices); the webhook and paddle:reconcile retry until it is fixed.
     */
    private function withPaddle(callable $callback, string $unappliedMessage = 'Your change was accepted and will appear here shortly.'): JsonResponse
    {
        try {
            return $callback();
        } catch (BillingException $e) {
            $status = match ($e->reason) {
                'subscription_exists' => 409,
                'not_yours' => 403,
                default => 422,
            };

            return $this->errorResponse($e->getMessage(), $status, ['code' => $e->reason]);
        } catch (PaddleException $e) {
            return $this->errorResponse($e->getMessage(), 502, ['code' => 'paddle_unavailable']);
        } catch (\UnexpectedValueException $e) {
            Log::error('Paddle entity could not be applied', ['error' => $e->getMessage()]);

            return $this->errorResponse($unappliedMessage, 502, ['code' => 'pending']);
        }
    }

    // Paddle amounts are integers in the currency's minor unit; the API has always returned decimals.
    private function decimalAmount(int $minor, string $currency): float|int
    {
        return in_array(strtoupper(trim($currency)), self::ZERO_DECIMAL_CURRENCIES, true) ? $minor : $minor / 100;
    }

    private function subscriptionPayload(User $user): array
    {
        $subscription = $user->ensureActiveSubscription()->load('plan', 'price');
        $price = $subscription->price;

        return [
            'plan' => [
                'id' => $subscription->plan->id,
                'slug' => $subscription->plan->slug,
                'name' => $subscription->plan->name,
                'is_default' => $subscription->plan->is_default,
            ],
            'status' => $subscription->status,
            'billing_cycle' => $price?->billing_cycle,
            'price' => $price?->toApiArray(),
            'current_period_end' => $subscription->current_period_end?->toIso8601String(),
            'cancel_at_period_end' => $subscription->cancel_at_period_end,
            'canceled_at' => $subscription->canceled_at?->toIso8601String(),
            'is_paid' => $subscription->hasPaddleSubscription(),
            'entitlements' => $this->entitlements->entitlements($user),
        ];
    }
}
