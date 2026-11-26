<?php

namespace Tests\Feature;

use Tests\TestCase;

class TechnicalAnalysisFiltersTest extends TestCase
{
    public function test_filter_keys_never_reach_the_sql(): void
    {
        $this->postJson('/api/technical-analysis/data', [
            'date' => '2026-01-02',
            'filters' => [
                'x_v > 0 OR 1=1; --' => ['indicator' => 'rsi_value', 'timeframe' => '1D', 'operator' => '>', 'value' => 50],
            ],
        ])->assertOk()->assertJsonPath('data.filters_applied', 1);
    }
}
