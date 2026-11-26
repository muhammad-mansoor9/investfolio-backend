<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CacheService
{
    const CACHE_TTL_DAILY = 3 * 24 * 60 * 60; // 3 days for daily data
    const CACHE_TTL_QUARTERLY = 90 * 24 * 60 * 60; // 90 days for quarterly data
    const CACHE_TTL_STATIC = 7 * 24 * 60 * 60; // 7 days for static data

    /**
     * Get or cache data with automatic expiry (TTL)
     */
    public static function remember($key, $ttl, callable $callback)
    {
        return Cache::remember($key, $ttl, $callback);
    }

    /**
     * Get from cache without TTL (immutable data)
     */
    public static function rememberForever($key, callable $callback)
    {
        return Cache::rememberForever($key, $callback);
    }

    /**
     * Put data in cache with TTL
     */
    public static function put($key, $data, $ttl = null)
    {
        return Cache::put($key, $data, $ttl);
    }

    /**
     * Put data in cache forever (no TTL)
     */
    public static function putForever($key, $data)
    {
        return Cache::put($key, $data, null);
    }

    /**
     * Get from cache
     */
    public static function get($key)
    {
        return Cache::get($key);
    }

    /**
     * Forget a key
     */
    public static function forget($key)
    {
        return Cache::forget($key);
    }

    /**
     * Forget every per-date key the daily cache hook writes for $date. The file/redis stores can't match
     * wildcards, so the keys are rebuilt from the same tables the cache jobs read. Returns the number forgotten.
     */
    public static function forgetByDate(string $date): int
    {
        $keys = [
            "psx:prices_all:{$date}",
            "psx:fipi_lipi_trading:{$date}",
            "psx:fipi_lipi_market:{$date}",
            "psx:uin_settlement:{$date}",
        ];

        foreach (DB::table('stocks')->pluck('symbol') as $symbol) {
            $keys[] = "psx:prices:{$symbol}:{$date}";
            $keys[] = "psx:stock_ttm_pe:{$symbol}:{$date}";
        }

        foreach (DB::table('sectors')->pluck('id') as $sectorId) {
            $keys[] = "psx:sector_pe:{$sectorId}:{$date}";
        }

        foreach (DB::table('stock_indicators')->select('stock_id', 'timeframe')->distinct()->get() as $row) {
            $keys[] = "psx:stock_indicators:{$row->stock_id}:{$row->timeframe}:{$date}";
        }

        foreach (DB::table('stock_signals')->distinct()->pluck('strategy') as $strategy) {
            $keys[] = "psx:stock_signals:{$strategy}:{$date}";
        }

        $forgotten = 0;
        foreach ($keys as $key) {
            if (Cache::forget($key)) {
                $forgotten++;
            }
        }

        return $forgotten;
    }
}
