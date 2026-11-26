<?php

namespace Tests\Feature;

use Tests\TestCase;

class CacheHookTest extends TestCase
{
    public function test_cache_hooks_are_closed_when_no_secret_is_configured(): void
    {
        config(['services.cache_hook.secret' => null]);

        $this->getJson('/api/admin/cache-stats', ['X-Cache-Hook-Secret' => ''])->assertUnauthorized();
        $this->postJson('/api/admin/cache-clear', ['trading_date' => '2026-01-01'])->assertUnauthorized();
        $this->postJson('/api/admin/cache-update', ['last_trading_date' => '2026-01-01'])->assertUnauthorized();
    }

    public function test_cache_hooks_require_the_shared_secret(): void
    {
        config(['services.cache_hook.secret' => 'hook-secret']);

        $this->getJson('/api/admin/cache-stats')->assertUnauthorized();
        $this->getJson('/api/admin/cache-stats', ['X-Cache-Hook-Secret' => 'wrong'])->assertUnauthorized();
        $this->getJson('/api/admin/cache-stats', ['X-Cache-Hook-Secret' => 'hook-secret'])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_debug_endpoints_are_gone(): void
    {
        $this->getJson('/api/test')->assertNotFound();
        $this->getJson('/api/stocks-momentum/debug')->assertNotFound();
        $this->postJson('/api/ratios/clear-cache')->assertNotFound();
    }
}
