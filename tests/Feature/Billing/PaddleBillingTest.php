<?php

namespace Tests\Feature\Billing;

use App\Filament\Resources\PaddleSubscriptionResource\Pages\ListPaddleSubscriptions;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\EntitlementService;
use App\Support\AdminModules;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Mansoor\Shared\Billing\Paddle\Models\PaddleSubscription;
use Mansoor\Shared\Billing\Paddle\Models\PaddleTransaction;
use Mansoor\Shared\Billing\Paddle\Models\PaddleWebhookEvent;
use Mansoor\Shared\Billing\Paddle\WebhookSignature;
use Tests\TestCase;

// The shared Paddle module (package mansoor/laravel-shared) with PSX's adapter (App\Billing\PaddleHooks): the same scenarios as
// LeadGen's PaddleBillingTest. Paddle's API is faked; any request that is not faked fails the test.
class PaddleBillingTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private SubscriptionPlanPrice $proMonthly;

    private SubscriptionPlanPrice $proAnnual;

    private SubscriptionPlanPrice $premiumMonthly;

    protected function setUp(): void
    {
        parent::setUp();

        config(['paddle.webhook_secret' => 'whsec_test', 'paddle.api_key' => 'pdl_test', 'paddle.environment' => 'sandbox', 'paddle.grace_hours' => 72]);

        if (!SubscriptionPlan::where('is_default', true)->exists()) {
            SubscriptionPlan::create(['slug' => 'free', 'name' => 'Free', 'is_default' => true, 'is_active' => true]);
        }

        $pro = SubscriptionPlan::create(['slug' => 'test-pro', 'name' => 'Pro', 'is_active' => true, 'sort_order' => 1]);
        $premium = SubscriptionPlan::create(['slug' => 'test-premium', 'name' => 'Premium', 'is_active' => true, 'sort_order' => 2]);
        $this->proMonthly = $pro->prices()->create(['billing_cycle' => 'monthly', 'price' => 10, 'currency' => 'USD', 'is_active' => true, 'paddle_price_id' => 'pri_pro_m']);
        $this->proAnnual = $pro->prices()->create(['billing_cycle' => 'annual', 'price' => 100, 'currency' => 'USD', 'is_active' => true, 'paddle_price_id' => 'pri_pro_y']);
        $this->premiumMonthly = $premium->prices()->create(['billing_cycle' => 'monthly', 'price' => 30, 'currency' => 'USD', 'is_active' => true, 'paddle_price_id' => 'pri_ent_m']);

        $this->user = $this->newUser();
        $this->user->forceFill(['paddle_customer_id' => 'ctm_1'])->save();

        Http::preventStrayRequests();
    }

    private function newUser(bool $verified = true): User
    {
        return User::create([
            'name' => 'Paddle Test',
            'email' => 'paddle-'.Str::lower(Str::random(10)).'@example.test',
            'password' => 'secret-password',
            'is_active' => true,
            'email_verified_at' => $verified ? now() : null,
        ]);
    }

    private function actingAsUser(User $user): void
    {
        Sanctum::actingAs($user, ['web']);
    }

    private function event(string $type, array $data, ?string $eventId = null): array
    {
        return ['event_id' => $eventId ?? 'evt_'.uniqid(), 'event_type' => $type, 'occurred_at' => now()->toIso8601String(), 'data' => $data];
    }

    private function send(array $event, string $secret = 'whsec_test', ?int $timestamp = null): TestResponse
    {
        $body = json_encode($event);

        return $this->call('POST', '/api/paddle/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PADDLE_SIGNATURE' => WebhookSignature::sign($body, $secret, $timestamp),
        ], $body);
    }

    // A Paddle subscription entity; $updatedAt orders versions (Paddle's updated_at).
    private function sub(string $status = 'active', array $extra = [], string $price = 'pri_pro_m', ?string $updatedAt = null): array
    {
        return array_merge([
            'id' => 'sub_1', 'customer_id' => 'ctm_1', 'status' => $status, 'currency_code' => 'USD',
            'items' => [['price' => ['id' => $price], 'quantity' => 1]],
            'current_billing_period' => ['starts_at' => now()->subDay()->toIso8601String(), 'ends_at' => now()->addMonth()->toIso8601String()],
            'next_billed_at' => now()->addMonth()->toIso8601String(),
            'started_at' => now()->subDay()->toIso8601String(),
            'scheduled_change' => null, 'paused_at' => null, 'canceled_at' => null, 'discount' => null,
            'updated_at' => $updatedAt ?? now()->format('Y-m-d\TH:i:s.u\Z'),
        ], $extra);
    }

    private function txn(string $id = 'txn_1', array $extra = []): array
    {
        return array_merge([
            'id' => $id, 'status' => 'completed', 'customer_id' => 'ctm_1', 'subscription_id' => 'sub_1', 'origin' => 'web',
            'currency_code' => 'USD', 'invoice_number' => 'INV-1', 'billed_at' => now()->toIso8601String(),
            'items' => [['price' => ['id' => 'pri_pro_m'], 'quantity' => 1]],
            'details' => ['totals' => ['subtotal' => '1000', 'discount' => '0', 'tax' => '0', 'grand_total' => '1000']],
        ], $extra);
    }

    private function adj(string $id, string $action, int $total, array $extra = []): array
    {
        return array_merge([
            'id' => $id, 'action' => $action, 'type' => null, 'status' => 'approved', 'transaction_id' => 'txn_1', 'subscription_id' => 'sub_1',
            'customer_id' => 'ctm_1', 'currency_code' => 'USD', 'reason' => 'Requested', 'totals' => ['total' => (string) $total],
            'updated_at' => now()->format('Y-m-d\TH:i:s.u\Z'),
        ], $extra);
    }

    // The plan whose features the user gets right now (a paused or lapsed subscription gets the default plan's).
    private function plan(?User $user = null): string
    {
        return app(EntitlementService::class)->entitlements(($user ?? $this->user)->fresh())['plan_slug'];
    }

    private function freeSlug(): string
    {
        return SubscriptionPlan::default()->slug;
    }

    public function test_it_verifies_paddle_signatures(): void
    {
        $body = '{"a":1}';
        $now = time();

        $this->assertTrue(WebhookSignature::verify($body, WebhookSignature::sign($body, 's', $now), 's', $now));
        $this->assertTrue(WebhookSignature::verify($body, "ts={$now};h1=bad;h1=".hash_hmac('sha256', "{$now}:{$body}", 's'), 's', $now));
        $this->assertFalse(WebhookSignature::verify($body, WebhookSignature::sign($body, 's', $now - 301), 's', $now));
        $this->assertFalse(WebhookSignature::verify($body, WebhookSignature::sign($body, 'other', $now), 's', $now));
        $this->assertFalse(WebhookSignature::verify($body, WebhookSignature::sign($body, '', $now), '', $now));
    }

    public function test_it_refuses_forged_stale_and_unsigned_webhooks(): void
    {
        $this->send($this->event('subscription.created', $this->sub()), 'wrong')->assertUnauthorized();
        $this->send($this->event('subscription.created', $this->sub()), timestamp: time() - 600)->assertUnauthorized();

        config(['paddle.webhook_secret' => null]);
        $this->send($this->event('subscription.created', $this->sub()), '')->assertUnauthorized();

        $this->assertSame($this->freeSlug(), $this->plan());
        $this->assertSame(0, PaddleWebhookEvent::count());
    }

    public function test_subscription_created_starts_the_paid_plan_and_records_history(): void
    {
        $this->send($this->event('subscription.created', $this->sub(price: 'pri_pro_y')))->assertOk();

        $row = $this->user->fresh()->subscription;
        $this->assertSame('test-pro', $this->plan());
        $this->assertSame($this->proAnnual->id, $row->plan_price_id);
        $this->assertSame('sub_1', $row->paddle_subscription_id);
        $this->assertSame('active', $row->status);
        $this->assertFalse($row->cancel_at_period_end);
        $this->assertTrue($row->current_period_end->between(now()->addMonth()->subMinute(), now()->addMonth()->addMinute()));
        $this->assertSame(['plan_changed'], DB::table('subscription_history')->where('user_id', $this->user->id)->pluck('action')->all());
    }

    public function test_custom_data_links_a_new_customer_but_never_moves_a_user_linked_to_another(): void
    {
        $new = $this->newUser();

        $this->send($this->event('subscription.created', $this->sub(extra: ['id' => 'sub_n', 'customer_id' => 'ctm_new', 'custom_data' => ['user_id' => $new->id]])))->assertOk();
        $this->assertSame('ctm_new', $new->fresh()->paddle_customer_id);
        $this->assertSame('test-pro', $this->plan($new));

        // custom_data says $this->user, but that user belongs to ctm_1: no match, the event fails and is retried.
        $this->send($this->event('subscription.created', $this->sub(extra: ['id' => 'sub_x', 'customer_id' => 'ctm_other', 'custom_data' => ['user_id' => $this->user->id]])))->assertStatus(500);
        $this->assertFalse(PaddleSubscription::where('paddle_subscription_id', 'sub_x')->exists());
        $this->assertSame($this->freeSlug(), $this->plan());
    }

    public function test_each_event_is_processed_once(): void
    {
        $event = $this->event('subscription.created', $this->sub(), 'evt_same');

        $this->send($event)->assertOk();
        $this->send($event)->assertOk();

        $this->assertSame(1, PaddleWebhookEvent::where('event_id', 'evt_same')->value('attempts'));
        $this->assertSame(1, DB::table('subscription_history')->where('user_id', $this->user->id)->count());
    }

    public function test_events_with_an_unmapped_price_fail_and_apply_once_the_price_is_mapped(): void
    {
        $this->send($this->event('subscription.created', $this->sub(price: 'pri_new'), 'evt_unmapped'))->assertStatus(500);

        $this->assertSame('failed', PaddleWebhookEvent::where('event_id', 'evt_unmapped')->value('status'));
        $this->assertSame($this->freeSlug(), $this->plan());

        $this->proMonthly->update(['paddle_price_id' => 'pri_new']);
        $this->artisan('paddle:reconcile')->assertSuccessful();

        $this->assertSame('processed', PaddleWebhookEvent::where('event_id', 'evt_unmapped')->value('status'));
        $this->assertSame('test-pro', $this->plan());
    }

    public function test_events_older_than_the_applied_state_are_ignored(): void
    {
        $scheduled = ['scheduled_change' => ['action' => 'cancel', 'effective_at' => now()->addMonth()->toIso8601String()]];

        $this->send($this->event('subscription.updated', $this->sub(extra: $scheduled, updatedAt: '2026-10-01T10:00:00.500000Z')))->assertOk();
        $this->send($this->event('subscription.created', $this->sub(updatedAt: '2026-10-01T10:00:00.100000Z')))->assertOk();

        $this->assertSame('cancel', PaddleSubscription::first()->scheduled_change_action);
        $this->assertTrue($this->user->fresh()->subscription->cancel_at_period_end);
    }

    public function test_a_pause_suspends_the_plan_and_a_resume_gives_it_back(): void
    {
        $this->send($this->event('subscription.created', $this->sub(updatedAt: '2026-10-01T10:00:00Z')))->assertOk();
        $this->send($this->event('subscription.paused', $this->sub('paused', ['paused_at' => now()->toIso8601String(), 'current_billing_period' => null], updatedAt: '2026-10-02T10:00:00Z')))->assertOk();

        $row = $this->user->fresh()->subscription;
        $this->assertSame('paused', $row->status);
        $this->assertSame('sub_1', $row->paddle_subscription_id);
        $this->assertSame($this->freeSlug(), $this->plan());

        $this->send($this->event('subscription.resumed', $this->sub(updatedAt: '2026-10-03T10:00:00Z')))->assertOk();

        $this->assertSame('test-pro', $this->plan());
    }

    public function test_a_renewal_after_access_lapsed_gives_the_plan_back(): void
    {
        $ended = ['current_billing_period' => ['starts_at' => now()->subMonth()->toIso8601String(), 'ends_at' => now()->subDays(4)->toIso8601String()]];
        $this->send($this->event('subscription.past_due', $this->sub('past_due', $ended, updatedAt: '2026-10-01T10:00:00Z')))->assertOk();

        $this->assertSame($this->freeSlug(), $this->plan());

        $this->send($this->event('subscription.updated', $this->sub(updatedAt: '2026-10-05T10:00:00Z')))->assertOk();

        $this->assertSame('test-pro', $this->plan());
        $this->assertSame('active', $this->user->fresh()->subscription->status);
    }

    public function test_past_due_keeps_access_until_the_grace_period_after_the_period_end(): void
    {
        $period = fn (int $daysAgo) => ['current_billing_period' => ['starts_at' => now()->subMonth()->toIso8601String(), 'ends_at' => now()->subDays($daysAgo)->toIso8601String()]];

        $this->send($this->event('subscription.past_due', $this->sub('past_due', $period(1), updatedAt: '2026-10-01T10:00:00Z')))->assertOk();
        $this->assertSame('past_due', $this->user->fresh()->subscription->status);
        $this->assertSame('test-pro', $this->plan());

        $this->send($this->event('subscription.past_due', $this->sub('past_due', $period(4), updatedAt: '2026-10-02T10:00:00Z')))->assertOk();
        $this->assertSame($this->freeSlug(), $this->plan());
    }

    public function test_a_scheduled_cancel_keeps_the_plan_until_it_takes_effect(): void
    {
        $this->send($this->event('subscription.updated', $this->sub(extra: ['scheduled_change' => ['action' => 'cancel', 'effective_at' => now()->addMonth()->toIso8601String()]], updatedAt: '2026-10-01T10:00:00Z')))->assertOk();

        $this->assertSame('test-pro', $this->plan());
        $this->actingAsUser($this->user);
        $this->getJson('/api/billing/subscription')
            ->assertOk()
            ->assertJsonPath('data.cancel_at_period_end', true)
            ->assertJsonPath('data.is_paid', true);

        $this->send($this->event('subscription.canceled', $this->sub('canceled', ['canceled_at' => now()->toIso8601String()], updatedAt: '2026-10-02T10:00:00Z')))->assertOk();

        $row = $this->user->fresh()->subscription;
        $this->assertSame($this->freeSlug(), $this->plan());
        $this->assertNull($row->paddle_subscription_id);
        $this->assertNotNull($row->canceled_at);
        $this->assertSame(['plan_changed', 'plan_changed'], DB::table('subscription_history')->where('user_id', $this->user->id)->orderBy('created_at')->pluck('action')->all());
    }

    public function test_it_records_charges_failed_charges_and_refunds_and_a_full_refund_ends_the_subscription(): void
    {
        $this->send($this->event('subscription.created', $this->sub()))->assertOk();
        $this->send($this->event('transaction.completed', $this->txn()))->assertOk();
        $this->send($this->event('transaction.payment_failed', $this->txn('txn_2', ['status' => 'past_due'])))->assertOk();
        $this->send($this->event('adjustment.created', $this->adj('adj_1', 'refund', 400)))->assertOk();

        $this->assertSame('partially_refunded', PaddleTransaction::where('paddle_transaction_id', 'txn_1')->value('status'));
        $this->assertSame('failed', PaddleTransaction::where('paddle_transaction_id', 'txn_2')->value('status'));

        $this->actingAsUser($this->user);
        $this->getJson('/api/billing/transactions')
            ->assertOk()
            ->assertJsonCount(2, 'data.transactions')
            ->assertJsonFragment(['amount' => 10, 'refunded_amount' => 4, 'status' => 'partially_refunded', 'description' => 'Pro · Monthly', 'currency' => 'USD']);

        // The rest is refunded too: the latest payment is fully refunded, so the subscription ends now.
        Http::fake(['sandbox-api.paddle.com/subscriptions/sub_1/cancel' => Http::response(['data' => $this->sub('canceled', ['canceled_at' => now()->toIso8601String()], updatedAt: now()->addSecond()->format('Y-m-d\TH:i:s.u\Z'))])]);
        $this->send($this->event('adjustment.created', $this->adj('adj_2', 'refund', 600)))->assertOk();

        $this->assertSame('refunded', PaddleTransaction::where('paddle_transaction_id', 'txn_1')->value('status'));
        $this->assertSame('canceled', PaddleSubscription::first()->status);
        $this->assertSame($this->freeSlug(), $this->plan());
    }

    public function test_it_records_chargebacks_and_their_reversal(): void
    {
        Http::fake(['sandbox-api.paddle.com/subscriptions/sub_1/cancel' => Http::response(['data' => $this->sub('canceled', updatedAt: now()->addSecond()->format('Y-m-d\TH:i:s.u\Z'))])]);
        $this->send($this->event('subscription.created', $this->sub()))->assertOk();
        $this->send($this->event('transaction.completed', $this->txn()))->assertOk();

        $this->send($this->event('adjustment.created', $this->adj('adj_cb', 'chargeback', 1000)))->assertOk();
        $this->assertSame('chargeback', PaddleTransaction::first()->status);
        $this->assertSame($this->freeSlug(), $this->plan());

        $this->send($this->event('adjustment.created', $this->adj('adj_cbr', 'chargeback_reverse', 1000)))->assertOk();
        $this->assertSame('completed', PaddleTransaction::first()->status);
    }

    public function test_it_fetches_the_charge_from_paddle_when_its_refund_arrives_first(): void
    {
        Http::fake(['sandbox-api.paddle.com/transactions/txn_1' => Http::response(['data' => $this->txn()])]);

        $this->send($this->event('adjustment.created', $this->adj('adj_1', 'refund', 200)))->assertOk();

        $transaction = PaddleTransaction::first();
        $this->assertSame('partially_refunded', $transaction->status);
        $this->assertSame(200, $transaction->refunded_total);
        $this->assertSame($this->user->id, $transaction->user_id);
    }

    public function test_checkout_returns_paddle_js_options_for_the_account(): void
    {
        Http::fake(['sandbox-api.paddle.com/subscriptions*' => Http::response(['data' => []])]);
        $this->actingAsUser($this->user);

        $this->postJson('/api/billing/checkout', ['price_id' => $this->proMonthly->id])
            ->assertOk()
            ->assertJsonPath('data.items.0.priceId', 'pri_pro_m')
            ->assertJsonPath('data.items.0.quantity', 1)
            ->assertJsonPath('data.customer.id', 'ctm_1')
            ->assertJsonPath('data.customData.user_id', $this->user->id)
            ->assertJsonMissingPath('data.discountId');
    }

    public function test_checkout_needs_a_verified_email_and_a_purchasable_price(): void
    {
        $unverified = $this->newUser(verified: false);
        $this->actingAsUser($unverified);

        $this->postJson('/api/billing/checkout', ['price_id' => $this->proMonthly->id])
            ->assertStatus(422)->assertJsonPath('errors.code', 'email_unverified');

        $this->actingAsUser($this->user);
        $this->proMonthly->update(['is_active' => false]);

        $this->postJson('/api/billing/checkout', ['price_id' => $this->proMonthly->id])
            ->assertStatus(422)->assertJsonPath('errors.code', 'unknown_price');
    }

    public function test_checkout_refuses_a_second_subscription_paddle_already_bills_even_before_its_webhook(): void
    {
        Http::fake(['sandbox-api.paddle.com/subscriptions*' => Http::response(['data' => [$this->sub()]])]);
        $this->actingAsUser($this->user);

        $this->postJson('/api/billing/checkout', ['price_id' => $this->premiumMonthly->id])
            ->assertStatus(409)->assertJsonPath('errors.code', 'subscription_exists');

        $this->assertSame('test-pro', $this->plan());
    }

    public function test_an_existing_subscriber_changes_plan_with_proration(): void
    {
        $this->send($this->event('subscription.created', $this->sub(updatedAt: '2026-10-01T10:00:00Z')))->assertOk();
        Http::fake(['sandbox-api.paddle.com/subscriptions/sub_1' => Http::response(['data' => $this->sub(price: 'pri_ent_m', updatedAt: '2026-10-02T10:00:00Z')])]);
        $this->actingAsUser($this->user);

        $this->postJson('/api/billing/change-plan', ['price_id' => $this->premiumMonthly->id])
            ->assertOk()
            ->assertJsonPath('data.plan.slug', 'test-premium')
            ->assertJsonPath('data.price.id', $this->premiumMonthly->id);

        Http::assertSent(fn ($request) => $request->method() === 'PATCH' && $request['proration_billing_mode'] === 'prorated_immediately');
        $this->assertSame('test-premium', $this->plan());
    }

    public function test_billing_actions_need_a_paid_subscription(): void
    {
        $this->actingAsUser($this->user);

        $this->postJson('/api/billing/cancel')->assertStatus(422)->assertJsonPath('errors.code', 'no_subscription');
        $this->postJson('/api/billing/change-plan', ['price_id' => $this->premiumMonthly->id])->assertStatus(422)->assertJsonPath('errors.code', 'no_subscription');
    }

    public function test_it_cancels_at_the_period_end_and_resumes(): void
    {
        $this->send($this->event('subscription.created', $this->sub(updatedAt: '2026-10-01T10:00:00Z')))->assertOk();
        Http::fake([
            'sandbox-api.paddle.com/subscriptions/sub_1/cancel' => Http::response(['data' => $this->sub(extra: ['scheduled_change' => ['action' => 'cancel', 'effective_at' => now()->addMonth()->toIso8601String()]], updatedAt: '2026-10-02T10:00:00Z')]),
            'sandbox-api.paddle.com/subscriptions/sub_1' => Http::response(['data' => $this->sub(updatedAt: '2026-10-03T10:00:00Z')]),
        ]);
        $this->actingAsUser($this->user);

        $this->postJson('/api/billing/cancel')->assertOk()->assertJsonPath('data.cancel_at_period_end', true);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/cancel') && $request['effective_from'] === 'next_billing_period');
        $this->assertTrue(PaddleSubscription::first()->cancelsAtPeriodEnd());
        $this->assertSame('test-pro', $this->plan());

        $this->postJson('/api/billing/resume')->assertOk()->assertJsonPath('data.cancel_at_period_end', false);
        $this->assertNull(PaddleSubscription::first()->scheduled_change_action);
    }

    public function test_a_completed_checkout_is_applied_right_away_only_for_its_own_account(): void
    {
        $txn = $this->txn(extra: ['custom_data' => ['user_id' => $this->user->id]]);
        Http::fake([
            'sandbox-api.paddle.com/transactions/txn_1' => Http::response(['data' => $txn]),
            'sandbox-api.paddle.com/subscriptions/sub_1' => Http::response(['data' => $this->sub()]),
        ]);

        $this->actingAsUser($this->newUser());
        $this->postJson('/api/billing/sync', ['transaction_id' => 'txn_1'])->assertForbidden()->assertJsonPath('errors.code', 'not_yours');

        $this->actingAsUser($this->user);
        $this->postJson('/api/billing/sync', ['transaction_id' => 'txn_1'])
            ->assertOk()
            ->assertJsonPath('data.is_paid', true)
            ->assertJsonPath('data.plan.slug', 'test-pro');

        $this->assertTrue(PaddleTransaction::where('paddle_transaction_id', 'txn_1')->where('user_id', $this->user->id)->exists());
    }

    public function test_invoices_are_only_given_for_the_users_own_transactions(): void
    {
        $this->send($this->event('transaction.completed', $this->txn()))->assertOk();
        Http::fake(['sandbox-api.paddle.com/transactions/txn_1/invoice' => Http::response(['data' => ['url' => 'https://paddle.test/invoice.pdf']])]);
        $id = PaddleTransaction::where('paddle_transaction_id', 'txn_1')->value('id');

        $this->actingAsUser($this->newUser());
        $this->getJson("/api/billing/transactions/{$id}/invoice")->assertNotFound();

        $this->actingAsUser($this->user);
        $this->getJson("/api/billing/transactions/{$id}/invoice")->assertOk()->assertJsonPath('data.url', 'https://paddle.test/invoice.pdf');
    }

    public function test_reconcile_rereads_due_subscriptions_when_the_renewal_webhook_is_missing(): void
    {
        $ended = ['current_billing_period' => ['starts_at' => now()->subMonth()->toIso8601String(), 'ends_at' => now()->subHour()->toIso8601String()]];
        $this->send($this->event('subscription.created', $this->sub(extra: $ended, updatedAt: '2026-10-01T10:00:00Z')))->assertOk();
        Http::fake(['sandbox-api.paddle.com/subscriptions/sub_1' => Http::response(['data' => $this->sub(updatedAt: '2026-10-02T10:00:00Z')])]);

        $this->artisan('paddle:reconcile')->assertSuccessful();

        $this->assertTrue(PaddleSubscription::first()->current_period_ends_at->isFuture());
        $this->assertTrue($this->user->fresh()->subscription->current_period_end->isAfter(now()->addDays(29)));
    }

    public function test_access_ends_after_the_period_and_grace_when_paddle_cannot_be_reached(): void
    {
        $period = ['current_billing_period' => ['starts_at' => now()->subMonth()->toIso8601String(), 'ends_at' => now()->subHours(73)->toIso8601String()]];
        $this->send($this->event('subscription.created', $this->sub(extra: $period)))->assertOk();
        Http::fake(['sandbox-api.paddle.com/*' => Http::response(['error' => ['code' => 'internal_error']], 500)]);

        $this->artisan('paddle:reconcile')->assertSuccessful();

        $this->assertFalse(PaddleSubscription::first()->grantsAccess());
        $this->assertSame($this->freeSlug(), $this->plan());
        $this->assertFalse(app(EntitlementService::class)->entitlements($this->user->fresh())['is_paid']);
    }

    public function test_a_deleted_users_subscription_stays_up_to_date_without_failing_its_events(): void
    {
        $this->send($this->event('subscription.created', $this->sub(updatedAt: '2026-10-01T10:00:00Z')))->assertOk();
        PaddleSubscription::query()->update(['user_id' => null]);

        $this->send($this->event('subscription.canceled', $this->sub('canceled', updatedAt: '2026-10-02T10:00:00Z')))->assertOk();

        $this->assertSame('canceled', PaddleSubscription::first()->status);
    }

    public function test_admins_sync_a_subscription_from_paddle(): void
    {
        $this->send($this->event('subscription.created', $this->sub(updatedAt: '2026-10-01T10:00:00Z')))->assertOk();
        Http::fake(['sandbox-api.paddle.com/subscriptions/sub_1' => Http::response(['data' => $this->sub(price: 'pri_ent_m', updatedAt: '2026-10-02T10:00:00Z')])]);

        $role = new AdminRole(['name' => 'Test role', 'module_access' => AdminModules::ALL, 'status' => true]);
        $role->id = (string) Str::uuid();
        $admin = new Admin(['name' => 'Test Admin', 'email' => 'admin@example.test']);
        $admin->id = (string) Str::uuid();
        $admin->admin_role_id = $role->id;
        $admin->setRelation('role', $role);
        $this->actingAs($admin, 'admin');

        $this->get('/admin/paddle-subscriptions')->assertOk()->assertSee('sub_1');
        $this->get('/admin/paddle-transactions')->assertOk();

        Livewire::test(ListPaddleSubscriptions::class)->callTableAction('sync', PaddleSubscription::first());

        $this->assertSame('pri_ent_m', PaddleSubscription::first()->paddle_price_id);
        $this->assertSame('test-premium', $this->plan());
    }
}
