<?php

namespace Tests\Feature;

use App\Models\McpOauthClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class McpOAuthTest extends TestCase
{
    use DatabaseTransactions;

    private McpOauthClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        // schema.sql does not include the MCP tables yet; a temp table inside the test transaction stands in.
        DB::statement('CREATE TEMP TABLE IF NOT EXISTS mcp_oauth_clients (id uuid PRIMARY KEY, name varchar(255) NOT NULL, redirect_uris jsonb NOT NULL, created_at timestamp NULL, updated_at timestamp NULL)');

        $this->client = McpOauthClient::create(['name' => 'Test client', 'redirect_uris' => ['https://client.example/callback']]);
    }

    public function test_client_lookup_returns_deny_redirect_only_for_a_registered_redirect_uri(): void
    {
        $this->getJson('/api/oauth/clients/'.$this->client->id.'?'.http_build_query(['redirect_uri' => 'https://client.example/callback', 'state' => 'xyz']))
            ->assertOk()
            ->assertJsonPath('data.redirect_uri_allowed', true)
            ->assertJsonPath('data.deny_redirect', 'https://client.example/callback?error=access_denied&state=xyz');

        foreach (['javascript:alert(document.cookie)', 'https://evil.example/callback', ''] as $uri) {
            $this->getJson('/api/oauth/clients/'.$this->client->id.'?'.http_build_query(['redirect_uri' => $uri]))
                ->assertOk()
                ->assertJsonPath('data.redirect_uri_allowed', false)
                ->assertJsonPath('data.deny_redirect', null);
        }
    }

    public function test_registration_cleans_the_self_declared_client_name(): void
    {
        $response = $this->postJson('/oauth/register', [
            'client_name' => "<script>Evil</script>\u{202E} App ".str_repeat('x', 100),
            'redirect_uris' => ['https://client.example/cb'],
        ])->assertCreated();

        $name = $response->json('client_name');
        $this->assertLessThanOrEqual(60, mb_strlen($name));
        $this->assertDoesNotMatchRegularExpression('/[<>\x{202E}]/u', $name);
    }

    public function test_token_exchange_requires_matching_client_id_and_redirect_uri(): void
    {
        $verifier = str_repeat('v', 50);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $grant = [
            'user_id' => '00000000-0000-0000-0000-000000000000',
            'client_id' => $this->client->id,
            'client_name' => 'Test client',
            'redirect_uri' => 'https://client.example/callback',
            'code_challenge' => $challenge,
        ];

        $cases = [
            'missing client_id' => ['redirect_uri' => $grant['redirect_uri']],
            'missing redirect_uri' => ['client_id' => $grant['client_id']],
            'wrong redirect_uri' => ['client_id' => $grant['client_id'], 'redirect_uri' => 'https://evil.example/cb'],
        ];

        foreach ($cases as $extra) {
            Cache::put('mcp_oauth_code:'.hash('sha256', 'code-1'), $grant, now()->addMinutes(5));

            $this->postJson('/oauth/token', ['grant_type' => 'authorization_code', 'code' => 'code-1', 'code_verifier' => $verifier] + $extra)
                ->assertStatus(400)
                ->assertJsonPath('error', 'invalid_grant');
        }
    }
}
