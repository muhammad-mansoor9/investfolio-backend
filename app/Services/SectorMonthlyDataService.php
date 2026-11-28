<?php

namespace App\Services;

use App\Exceptions\McpToolException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// Monthly industry data (auto sales, cement dispatches, fertilizer offtake, OMC fuel sales) read live from AskAnalyst.
class SectorMonthlyDataService
{
    private const BASE_URL = 'https://api.askanalyst.com.pk/api/sector/';

    private const DATA_TTL_SECONDS = 6 * 3600;

    private const OPTIONS_TTL_SECONDS = 24 * 3600;

    // AskAnalyst errors on old months, so ask for enough history for YoY and fiscal YTD, then fall back to a shorter span.
    private const HISTORY_MONTHS = [27, 14];

    public const DEFAULT_MONTHS = 13;

    public const MAX_MONTHS = 24;

    private const FISCAL_YEAR_START_MONTH = 7;

    private const COMPANY_NOISE_WORDS = ['limited', 'ltd', 'pvt', 'private', 'company', 'co', 'pakistan', 'pk', 'the', 'corporation'];

    public const SECTORS = [
        'autos' => [
            'name' => 'Autos',
            'unit' => 'vehicles (units)',
            'measure' => ['param' => 'salestab', 'values' => ['sales' => 'sales', 'production' => 'production']],
            'segment' => ['param' => 'category', 'arg' => 'category', 'all' => 'All Products'],
            'company_all' => 'All Companies',
            'company_skip' => [],
        ],
        'cement' => [
            'name' => 'Cement',
            'unit' => 'tonnes; utilization and marketshare in %',
            'measure' => ['param' => 'indices', 'values' => ['dispatches' => 'dispatches', 'capacity' => 'capacity', 'utilization' => 'utilization', 'marketshare' => 'marketshare']],
            'market' => ['param' => 'type', 'values' => ['total', 'domestic', 'export']],
            'company_all' => 'All Companies',
            'company_skip' => ['All Plants'],
        ],
        'fertilizer' => [
            'name' => 'Fertilizer',
            'unit' => 'tonnes',
            'measure' => ['param' => 'type', 'values' => ['offtake' => '2', 'production' => '1', 'inventory' => '3', 'import' => '5', 'export' => '6']],
            'segment' => ['param' => 'product', 'arg' => 'product', 'all' => 'All Products'],
            'company_all' => 'All Companies',
            'company_skip' => ['All Plants', 'entity_id'],
        ],
        'omc' => [
            'name' => 'Oil Marketing Companies (OMC)',
            'unit' => 'tonnes; marketshare in %',
            'measure' => ['param' => 'salestab', 'values' => ['sales' => 'sales', 'marketshare' => 'marketshare']],
            'segment' => ['param' => 'product', 'arg' => 'product', 'all' => 'All Products'],
            'company_all' => 'All Companies',
            'company_skip' => [],
        ],
    ];

    private const RATIO_MEASURES = ['utilization', 'marketshare'];

    private const ROW_FIELDS_DROPPED = ['data', 'id', 'sum_id', 'company_id', 'value'];

    public function get(string $sector, array $args): array
    {
        $config = self::SECTORS[$sector] ?? throw new McpToolException("Unknown sector: {$sector}");
        $options = $this->options($sector);

        $measures = $config['measure']['values'];
        $measure = strtolower(trim((string) ($args['measure'] ?? array_key_first($measures))));
        if (!isset($measures[$measure])) {
            throw new McpToolException('measure must be one of: ' . implode(', ', array_keys($measures)));
        }

        $body = [
            'company' => $config['company_all'],
            $config['measure']['param'] => $measures[$measure],
            'parameter' => 'value',
            'frequency' => 'monthly',
            'growth' => 'MoM',
        ];
        $applied = ['measure' => $measure];

        $companies = $this->choices($options['company'] ?? [], array_merge([$config['company_all']], $config['company_skip']));
        if (isset($args['company']) && trim((string) $args['company']) !== '') {
            [$value, $label] = $this->resolveCompany((string) $args['company'], $companies);
            $body['company'] = $value;
            $applied['company'] = $label;
        }

        $segments = [];
        if (isset($config['segment'])) {
            $segment = $config['segment'];
            $segments = $this->choices($options[$segment['param']] ?? [], [$segment['all'], '0']);
            $body[$segment['param']] = $segment['all'];
            if (isset($args[$segment['arg']]) && trim((string) $args[$segment['arg']]) !== '') {
                [$value, $label] = $this->resolveChoice((string) $args[$segment['arg']], $segments, $segment['arg']);
                $body[$segment['param']] = $value;
                $applied[$segment['arg']] = $label;
            }
        }

        if (isset($config['market'])) {
            $market = strtolower(trim((string) ($args['market'] ?? $config['market']['values'][0])));
            if (!in_array($market, $config['market']['values'], true)) {
                throw new McpToolException('market must be one of: ' . implode(', ', $config['market']['values']));
            }
            if ($measure === 'marketshare') {
                $market = 'domestic';
            }
            $body[$config['market']['param']] = $market;
            $applied['market'] = $market;
        }

        $series = $this->series($sector, $body);
        $labels = $this->sortedLabels($series);
        $months = min(max((int) ($args['months'] ?? self::DEFAULT_MONTHS), 1), self::MAX_MONTHS);
        $window = array_slice($labels, -$months);

        $rows = [];
        foreach ($series as $row) {
            $windowValues = array_intersect_key($row['values'], array_flip($window));
            if (array_filter($windowValues, fn ($v) => $v !== null) === []) {
                continue;
            }
            $rows[] = [
                'dimensions' => $row['dimensions'],
                'latest' => $this->latestStats($row['values'], !in_array($measure, self::RATIO_MEASURES, true)),
                'values' => $windowValues,
            ];
        }
        usort($rows, fn ($a, $b) => ($b['latest']['value'] ?? -INF) <=> ($a['latest']['value'] ?? -INF));
        $limit = min(max((int) ($args['limit'] ?? 50), 1), 300);

        return [
            'sector' => $config['name'],
            'source' => 'AskAnalyst (askanalyst.com.pk), fetched live',
            'unit' => $config['unit'],
            'filters_applied' => $applied,
            'available' => array_filter([
                'measure' => array_keys($measures),
                'market' => $config['market']['values'] ?? null,
                'company' => array_values(array_column($companies, 'label')),
                ($config['segment']['arg'] ?? 'segment') => $segments ? array_values(array_column($segments, 'label')) : null,
            ]),
            'fiscal_year' => 'July-June',
            'periods' => $window,
            'latest_period_in_data' => end($labels) ?: null,
            'total_rows' => count($rows),
            'returned' => min($limit, count($rows)),
            'rows' => array_slice($rows, 0, $limit),
        ];
    }

    private function series(string $sector, array $body): array
    {
        $today = new \DateTimeImmutable('first day of this month', new \DateTimeZone('Asia/Karachi'));
        $lastError = null;
        foreach (self::HISTORY_MONTHS as $history) {
            $request = $body + [
                'sdate' => $today->modify("-{$history} months")->format('Y-m-d'),
                'edate' => $today->format('Y-m-d'),
            ];
            try {
                $raw = Cache::remember(
                    'askanalyst:sector:' . $sector . ':' . md5(json_encode($request)),
                    self::DATA_TTL_SECONDS,
                    fn () => $this->fetch('POST', $sector, $request)
                );

                return $this->normalize($raw);
            } catch (McpToolException $e) {
                $lastError = $e;
            }
        }

        throw $lastError;
    }

    private function options(string $sector): array
    {
        return Cache::remember(
            'askanalyst:sector-options:' . $sector,
            self::OPTIONS_TTL_SECONDS,
            fn () => $this->fetch('GET', $sector)
        );
    }

    private function fetch(string $method, string $sector, array $body = []): array
    {
        try {
            $client = Http::withHeaders(['User-Agent' => 'Mozilla/5.0', 'Accept' => 'application/json'])->timeout(60);
            $response = $method === 'POST' ? $client->asJson()->post(self::BASE_URL . $sector, $body) : $client->get(self::BASE_URL . $sector);
        } catch (\Throwable $e) {
            throw new McpToolException("AskAnalyst {$sector} data is unreachable right now: " . $e->getMessage());
        }
        $json = $response->json();
        if (!$response->successful() || !is_array($json)) {
            throw new McpToolException("AskAnalyst {$sector} data request failed (HTTP {$response->status()})");
        }

        return $json;
    }

    private function normalize(array $raw): array
    {
        $series = [];
        foreach ($this->flatten($raw) as $row) {
            $dimensions = [];
            foreach ($row as $key => $value) {
                if (in_array($key, self::ROW_FIELDS_DROPPED, true) || !is_scalar($value) || trim((string) $value) === '') {
                    continue;
                }
                $value = trim(str_replace("\u{00A0}", ' ', (string) $value));
                $dimensions[$key === 'label' ? 'company' : $key] = strcasecmp($value, 'total') === 0 ? 'TOTAL' : $value;
            }
            ksort($dimensions);

            $values = [];
            foreach ($row['data'] as $point) {
                $label = isset($point['year']) ? ucfirst(strtolower((string) $point['year'])) : null;
                if ($label === null || $this->monthIndex($label) === null) {
                    continue;
                }
                $values[$label] = is_numeric($point['value'] ?? null) ? round((float) $point['value'], 2) : null;
            }
            $series[] = ['dimensions' => $dimensions, 'values' => $values];
        }

        return $series;
    }

    private function flatten(array $node): \Generator
    {
        if (isset($node['data']) && is_array($node['data'])) {
            yield $node;

            return;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                yield from $this->flatten($child);
            }
        }
    }

    private function sortedLabels(array $series): array
    {
        $indexes = [];
        foreach ($series as $row) {
            foreach (array_keys($row['values']) as $label) {
                $indexes[$label] = $this->monthIndex($label);
            }
        }
        asort($indexes);

        return array_keys($indexes);
    }

    private function choices(array $options, array $skip): array
    {
        $choices = [];
        foreach ($options as $option) {
            if (!is_array($option) || !isset($option['value'], $option['label'])) {
                continue;
            }
            $value = (string) $option['value'];
            if (in_array($value, $skip, true)) {
                continue;
            }
            $choices[] = [
                'value' => $value,
                'label' => trim(str_replace("\u{00A0}", ' ', (string) $option['label'])),
                'name' => isset($option['company_name']) ? trim((string) $option['company_name']) : null,
            ];
        }

        return $choices;
    }

    private function resolveChoice(string $input, array $choices, string $what): array
    {
        $needle = strtolower(trim($input));
        foreach ($choices as $choice) {
            if ($needle === strtolower($choice['label']) || $needle === strtolower($choice['value'])) {
                return [$choice['value'], $choice['label']];
            }
        }
        $partial = array_values(array_filter($choices, fn ($c) => str_contains(strtolower($c['label']), $needle)));
        if (count($partial) === 1) {
            return [$partial[0]['value'], $partial[0]['label']];
        }

        throw new McpToolException("Unknown {$what} '{$input}'. Available: " . implode(', ', array_column($choices, 'label')));
    }

    private function resolveCompany(string $input, array $choices): array
    {
        $needle = strtolower(trim($input));
        foreach ($choices as $choice) {
            if (in_array($needle, [strtolower($choice['label']), strtolower((string) $choice['name']), strtolower($choice['value'])], true)) {
                return [$choice['value'], $choice['label']];
            }
        }

        $names = [$this->companyKey($input)];
        $description = DB::table('stocks')->whereRaw('UPPER(symbol) = ?', [strtoupper(trim($input))])->value('description');
        if ($description) {
            $names[] = $this->companyKey($description);
        }
        $names = array_filter($names);

        $matches = array_values(array_filter($choices, function ($choice) use ($names) {
            foreach ([$choice['label'], $choice['name']] as $candidate) {
                $key = $this->companyKey((string) $candidate);
                foreach ($names as $name) {
                    if ($key !== '' && (str_starts_with($key, $name) || str_starts_with($name, $key))) {
                        return true;
                    }
                }
            }

            return false;
        }));
        if (count($matches) === 1) {
            return [$matches[0]['value'], $matches[0]['label']];
        }

        $hint = count($matches) > 1 ? 'Ambiguous company' : 'Unknown company';
        throw new McpToolException("{$hint} '{$input}'. Available: " . implode(', ', array_column($matches ?: $choices, 'label')));
    }

    private function companyKey(string $name): string
    {
        $words = preg_split('/[^a-z0-9]+/', strtolower(str_replace("\u{00A0}", ' ', $name)), -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_diff($words, self::COMPANY_NOISE_WORDS));
    }

    private function latestStats(array $values, bool $additive): array
    {
        $byMonth = [];
        foreach ($values as $label => $value) {
            $index = $this->monthIndex((string) $label);
            if ($index !== null && $value !== null) {
                $byMonth[$index] = $value;
            }
        }
        if ($byMonth === []) {
            return ['period' => null, 'value' => null];
        }

        $latest = max(array_keys($byMonth));
        $stats = [
            'period' => \DateTime::createFromFormat('!Y-n', intdiv($latest, 12) . '-' . ($latest % 12 + 1))->format('M-y'),
            'value' => $byMonth[$latest],
            'mom_pct' => $this->pctChange($byMonth[$latest], $byMonth[$latest - 1] ?? null),
            'yoy_pct' => $this->pctChange($byMonth[$latest], $byMonth[$latest - 12] ?? null),
        ];
        if (!$additive) {
            return $stats;
        }

        $fyStart = $latest - (($latest % 12) + 1 - self::FISCAL_YEAR_START_MONTH + 12) % 12;
        $fytd = $this->sumMonths($byMonth, $fyStart, $latest);
        $fytdPrior = $this->sumMonths($byMonth, $fyStart - 12, $latest - 12);

        return $stats + [
            'fytd' => $fytd,
            'fytd_prior_year' => $fytdPrior,
            'fytd_yoy_pct' => $this->pctChange($fytd, $fytdPrior),
        ];
    }

    private function sumMonths(array $byMonth, int $from, int $to): ?float
    {
        $sum = 0.0;
        for ($i = $from; $i <= $to; $i++) {
            if (!isset($byMonth[$i])) {
                return null;
            }
            $sum += $byMonth[$i];
        }

        return $sum;
    }

    private function pctChange(?float $current, ?float $previous): ?float
    {
        if ($current === null || $previous === null || $previous == 0.0) {
            return null;
        }

        return round(($current - $previous) / abs($previous) * 100, 1) + 0.0;
    }

    private function monthIndex(string $label): ?int
    {
        if (!preg_match('/^[A-Za-z]{3}-\d{2}$/', $label)) {
            return null;
        }
        $date = \DateTime::createFromFormat('!M-y', $label);

        return $date ? (int) $date->format('Y') * 12 + (int) $date->format('n') - 1 : null;
    }
}
