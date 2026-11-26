<?php

namespace App\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SectorFundamentalsController extends BaseController
{
    private const ALL = 'all';

    // Dimensions that identify a table row; every other dimension selects what is measured.
    private const ROW_KEYS = ['company', 'product', 'category', 'label', 'plant'];

    public function getParameters(string $sectorId): JsonResponse
    {
        $sector = $this->findSector($sectorId);
        if (!$sector) {
            return $this->sendError('Sector not found');
        }

        $rows = DB::select(
            'SELECT LOWER(d.key) AS key, d.value
             FROM sector_data_points p, jsonb_each_text(p.dimensions) d
             WHERE p.sector_id = ?
             GROUP BY LOWER(d.key), d.value
             ORDER BY LOWER(d.key), d.value',
            [$sectorId]
        );

        $valuesByKey = [];
        foreach ($rows as $row) {
            if (strtoupper($row->value) === 'TOTAL' || $this->isAllValue($row->value)) {
                continue;
            }
            $valuesByKey[$row->key][] = $row->value;
        }

        $parameters = [];
        $parameterId = 0;
        $valueId = 0;
        foreach ($valuesByKey as $key => $values) {
            $isRowKey = in_array($key, self::ROW_KEYS, true);
            $options = [];

            if ($isRowKey && count($values) > 1) {
                $options[] = $this->option(++$valueId, self::ALL, 'All', true, 0);
            }
            foreach ($values as $index => $value) {
                $options[] = $this->option(++$valueId, $value, $value, empty($options) && $index === 0, $index + 1);
            }

            $parameters[] = [
                'parameter_id' => ++$parameterId,
                'parameter_code' => strtoupper($key),
                'parameter_name' => $key === 'salestab' ? 'Sales Tab' : Str::headline($key),
                'api_param_name' => $key,
                'description' => '',
                'is_static' => count($values) === 1,
                'is_dynamic' => $isRowKey,
                'values' => $options,
            ];
        }

        return $this->sendResponse([
            'sector' => ['id' => $sector->id, 'name' => $sector->name],
            'parameters' => $parameters,
        ], 'Sector fundamentals parameters retrieved');
    }

    public function getData(Request $request, string $sectorId): JsonResponse
    {
        $validated = $request->validate([
            'filters' => 'nullable|array',
            'filters.*' => 'nullable|string|max:255',
            'start_date' => ['nullable', 'string', 'regex:/^[A-Za-z]{3}-\d{2}$/'],
            'end_date' => ['nullable', 'string', 'regex:/^[A-Za-z]{3}-\d{2}$/'],
            'include_totals' => 'nullable|boolean',
        ]);
        $includeTotals = (bool) ($validated['include_totals'] ?? false);

        $sector = $this->findSector($sectorId);
        if (!$sector) {
            return $this->sendError('Sector not found');
        }

        $filters = array_filter(
            $validated['filters'] ?? [],
            fn ($value, $key) => is_string($key) && $value !== null && $value !== '' && !$this->isAllValue($value),
            ARRAY_FILTER_USE_BOTH
        );

        $query = DB::table('sector_data_points')
            ->where('sector_id', $sectorId)
            ->select('dimensions', 'year', 'value');

        foreach ($filters as $key => $value) {
            $query->whereRaw(
                'LOWER(COALESCE(dimensions->>?, dimensions->>?)) = LOWER(?)',
                [strtolower($key), strtoupper($key), $value]
            );
        }

        $start = isset($validated['start_date']) ? $this->monthIndexFromLabel($validated['start_date']) : null;
        $end = isset($validated['end_date']) ? $this->monthIndexFromLabel($validated['end_date']) : null;

        $rowsByKey = [];
        $periods = [];
        foreach ($query->cursor() as $point) {
            $range = $this->periodRange((string) $point->year);
            if (!$range) {
                continue;
            }
            [$from, $to, $label] = $range;
            if (($start !== null && $to < $start) || ($end !== null && $from > $end)) {
                continue;
            }

            $dimensions = json_decode($point->dimensions, true) ?: [];
            if (!$includeTotals && $this->isTotalRow($dimensions)) {
                continue;
            }
            ksort($dimensions);
            $rowKey = json_encode($dimensions);

            $rowsByKey[$rowKey] ??= ['dimensions' => $dimensions, 'periods' => []];
            $rowsByKey[$rowKey]['periods'][$label] = [
                'value' => $point->value === null ? null : (float) $point->value,
                'year' => (string) $point->year,
            ];
            $periods[$label] = $from;
        }

        asort($periods);
        $rows = array_values($rowsByKey);
        usort($rows, fn ($a, $b) => strcmp(json_encode($a['dimensions']), json_encode($b['dimensions'])));

        return $this->sendResponse([
            'sector' => ['id' => $sector->id, 'name' => $sector->name],
            'filters_applied' => $filters,
            'periods' => array_keys($periods),
            'data' => $rows,
            'total_records' => count($rows),
        ], 'Sector fundamentals data retrieved');
    }

    private function findSector(string $sectorId): ?object
    {
        if (!Str::isUuid($sectorId)) {
            return null;
        }

        return DB::table('sectors')->where('id', $sectorId)->first(['id', 'name']);
    }

    private function option(int $id, string $apiValue, string $label, bool $isDefault, int $order): array
    {
        return [
            'value_id' => $id,
            'value_code' => strtoupper($apiValue),
            'value_label' => $label,
            'api_value' => $apiValue,
            'is_default' => $isDefault,
            'display_order' => $order,
        ];
    }

    private function isAllValue(string $value): bool
    {
        return in_array(strtolower($value), ['all', 'all companies', 'all products', 'all categories'], true);
    }

    private function isTotalRow(array $dimensions): bool
    {
        foreach ($dimensions as $value) {
            if (is_string($value) && strtoupper($value) === 'TOTAL') {
                return true;
            }
        }

        return false;
    }

    private function monthIndexFromLabel(string $label): ?int
    {
        $date = \DateTime::createFromFormat('!M-y', $label);

        return $date ? (int) $date->format('Y') * 12 + (int) $date->format('n') - 1 : null;
    }

    // The year column holds "Mon-YY" text, YYYYMM or plain YYYY; return [firstMonth, lastMonth, label].
    private function periodRange(string $raw): ?array
    {
        if (preg_match('/^[A-Za-z]{3}-\d{2}$/', $raw)) {
            $index = $this->monthIndexFromLabel($raw);

            return $index === null ? null : [$index, $index, ucfirst(strtolower($raw))];
        }

        if (preg_match('/^(\d{4})(\d{2})$/', $raw, $m) && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            $index = (int) $m[1] * 12 + (int) $m[2] - 1;
            $label = \DateTime::createFromFormat('!Y-n', $m[1] . '-' . (int) $m[2])->format('M-y');

            return [$index, $index, $label];
        }

        if (preg_match('/^\d{4}$/', $raw)) {
            $year = (int) $raw;

            return [$year * 12, $year * 12 + 11, $raw];
        }

        return null;
    }
}
