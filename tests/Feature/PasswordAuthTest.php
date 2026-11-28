<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Mansoor\Shared\Authentication\Notifications\ResetPassword;
use Mansoor\Shared\Authentication\Notifications\VerifyEmailLink;
use Tests\TestCase;

// Email + password sign-in, reset and verification through the shared Authentication module.
class PasswordAuthTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.frontend_url' => 'https://app.example.test', 'authentication.frontend_url' => 'https://app.example.test']);
        // Password::uncompromised() asks Have I Been Pwned: no breach for any password here.
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);

        if (!SubscriptionPlan::where('is_default', true)->exists()) {
            SubscriptionPlan::create(['slug' => 'free', 'name' => 'Free', 'is_default' => true, 'is_active' => true]);
        }
    }

    private function makeUser(array $attributes = []): User
    {
        return User::create($attributes + [
            'name' => 'Ali',
            'email' => 'ali-'.Str::lower(Str::random(8)).'@example.test',
            'password' => 'correct-horse-battery',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    public function test_login_ignores_the_case_of_the_email_and_refuses_wrong_passwords_and_inactive_accounts(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/auth/login', ['email' => Str::upper($user->email), 'password' => 'correct-horse-battery'])
            ->assertOk()->assertJsonPath('data.user.id', $user->id)->assertJsonStructure(['data' => ['token']]);

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertStatus(401)->assertJsonPath('message', 'Invalid credentials.');

        $user->forceFill(['is_active' => false])->save();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])->assertStatus(403);
    }

    public function test_reset_answers_the_same_for_an_unknown_email_and_a_wrong_token(): void
    {
        $user = $this->makeUser();
        $payload = ['token' => 'bogus', 'password' => 'new-horse-battery-staple', 'password_confirmation' => 'new-horse-battery-staple'];

        $unknown = $this->postJson('/api/auth/reset-password', $payload + ['email' => 'nobody-'.Str::random(6).'@example.test'])->assertStatus(422)->json('message');
        $known = $this->postJson('/api/auth/reset-password', $payload + ['email' => $user->email])->assertStatus(422)->json('message');

        $this->assertSame($unknown, $known);
    }

    public function test_forgot_and_reset_set_the_password_and_keep_mcp_tokens_of_a_verified_account(): void
    {
        Notification::fake();
        $user = $this->makeUser();
        $webTokenId = $user->createToken('psx-web', ['web'])->accessToken->getKey();
        $user->createToken('mcp:claude', ['mcp']);

        $this->postJson('/api/auth/forgot-password', ['email' => Str::upper($user->email)])->assertOk();

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $mail) use (&$token, $user) {
            $token = $mail->token;

            return str_starts_with($mail->toMail($user)->actionUrl, 'https://app.example.test/auth/reset-password?token=');
        });

        $this->postJson('/api/auth/reset-password', [
            'token' => $token, 'email' => $user->email,
            'password' => 'new-horse-battery-staple', 'password_confirmation' => 'new-horse-battery-staple',
        ])->assertOk();

        // Web sessions end; the MCP connection of a verified account stays.
        $this->assertFalse($user->tokens()->whereKey($webTokenId)->exists());
        $this->assertSame(1, $user->tokens()->where('name', 'mcp:claude')->count());

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'new-horse-battery-staple'])->assertOk();
    }

    public function test_reset_of_an_unverified_account_verifies_it_and_ends_every_token(): void
    {
        $user = $this->makeUser(['email_verified_at' => null]);
        $user->createToken('mcp:claude', ['mcp']);

        $token = Password::broker()->createToken($user);

        $this->postJson('/api/auth/reset-password', [
            'token' => $token, 'email' => $user->email,
            'password' => 'new-horse-battery-staple', 'password_confirmation' => 'new-horse-battery-staple',
        ])->assertOk();

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_register_sends_a_signed_verification_link_that_verifies_the_address(): void
    {
        Notification::fake();
        $email = 'new-'.Str::lower(Str::random(8)).'@example.test';

        $this->postJson('/api/auth/register', [
            'name' => 'New User', 'email' => $email,
            'password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery',
        ])->assertCreated()->assertJsonPath('data.user.email_verified', false);

        $user = User::where('email', $email)->firstOrFail();
        $url = null;
        Notification::assertSentTo($user, VerifyEmailLink::class, function (VerifyEmailLink $mail) use (&$url, $user) {
            $url = $mail->toMail($user)->actionUrl;

            return true;
        });

        $this->get(Str::after($url, rtrim(config('app.url'), '/')))
            ->assertRedirect('https://app.example.test/auth/verify-email?status=verified');

        $this->assertNotNull($user->fresh()->email_verified_at);
    }
}
