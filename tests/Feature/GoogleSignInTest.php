<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class GoogleSignInTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.frontend_url' => 'https://app.example.test',
            'services.google.client_id' => 'google-client',
            'services.google.client_secret' => 'google-secret',
            'services.google.redirect' => 'https://api.example.test/api/auth/google/callback',
        ]);

        if (!SubscriptionPlan::where('is_default', true)->exists()) {
            SubscriptionPlan::create(['slug' => 'free', 'name' => 'Free', 'is_default' => true, 'is_active' => true]);
        }
    }

    private function fakeGoogleUser(string $email, bool $verified = true, ?string $id = null): void
    {
        $googleUser = (new SocialiteUser())
            ->setRaw(['email' => $email, 'email_verified' => $verified])
            ->map(['id' => $id ?? (string) random_int(1, PHP_INT_MAX), 'name' => 'Google Person', 'email' => $email, 'avatar' => null]);

        $provider = Mockery::mock();
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    private function fragment(string $location): array
    {
        $this->assertStringStartsWith('https://app.example.test/auth/callback#', $location);
        parse_str(Str::after($location, '#'), $params);

        return $params;
    }

    private function googleCallback(string $state = 'state-123')
    {
        return $this->withUnencryptedCookie('google_oauth_state', json_encode(['state' => 'state-123']))
            ->get('/api/auth/google/callback?state='.$state.'&code=google-code');
    }

    public function test_redirect_binds_the_state_to_a_cookie_that_is_secure_over_https(): void
    {
        $response = $this->get('https://api.example.test/api/auth/google/redirect');

        $response->assertRedirect();
        $cookie = collect($response->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'google_oauth_state');
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/api/auth/google', $cookie->getPath());

        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        // The cookie carries the state (and the app's context) as JSON (shared module, GoogleOAuth).
        $this->assertSame(json_decode($cookie->getValue(), true)['state'] ?? null, $query['state'] ?? null);

        $plain = collect($this->get('http://api.example.test/api/auth/google/redirect')->headers->getCookies())
            ->firstWhere(fn ($c) => $c->getName() === 'google_oauth_state');
        $this->assertFalse($plain->isSecure());
    }

    public function test_callback_rejects_a_mismatched_state(): void
    {
        $response = $this->googleCallback('other-state');

        $this->assertSame('invalid_state', $this->fragment($response->headers->get('Location'))['error'] ?? null);
    }

    public function test_callback_creates_the_user_and_the_code_exchanges_once_for_a_token(): void
    {
        $email = 'google-'.Str::lower(Str::random(8)).'@example.test';
        $this->fakeGoogleUser($email);

        $code = $this->fragment($this->googleCallback()->headers->get('Location'))['code'] ?? null;
        $this->assertIsString($code);
        $this->assertTrue(User::where('email', $email)->whereNotNull('email_verified_at')->exists());

        $this->postJson('/api/auth/google/exchange', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.email', $email)
            ->assertJsonStructure(['data' => ['token']]);

        $this->postJson('/api/auth/google/exchange', ['code' => $code])->assertStatus(422);
    }

    public function test_callback_refuses_unverified_google_emails(): void
    {
        $this->fakeGoogleUser('unverified-'.Str::lower(Str::random(8)).'@example.test', verified: false);

        $this->assertSame('email_unverified', $this->fragment($this->googleCallback()->headers->get('Location'))['error'] ?? null);
    }

    public function test_deactivated_accounts_cannot_sign_in_with_google(): void
    {
        $user = User::create([
            'name' => 'Inactive',
            'email' => 'inactive-'.Str::lower(Str::random(8)).'@example.test',
            'password' => 'secret-password',
            'is_active' => false,
        ]);
        $this->fakeGoogleUser($user->email);

        $this->assertSame('account_deactivated', $this->fragment($this->googleCallback()->headers->get('Location'))['error'] ?? null);
    }

    public function test_exchange_refuses_unknown_codes(): void
    {
        $this->postJson('/api/auth/google/exchange', ['code' => str_repeat('a', 64)])->assertStatus(422);
    }
}
