<?php

namespace App\Services\Tenancy\DataPurge;

use App\Services\Ai\OrderRecommendationEngine;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Support\Facades\Cache;

/**
 * Cached results that hold tenant rows go stale the moment a purge or restore
 * runs. The only such cache is the AI order recommendations
 * ({@see OrderRecommendationEngine}), keyed "ai_recommendations:{tenant}:…":
 * on the database store production runs on its rows are removed; on any other
 * store they expire within minutes on their own.
 */
final class PurgeCaches
{
    public static function flush(int $tenantId): void
    {
        $store = Cache::getStore();

        if ($store instanceof DatabaseStore) {
            $store->getConnection()
                ->table(config('cache.stores.database.table', 'cache'))
                ->where('key', 'like', "%ai_recommendations:{$tenantId}:%")
                ->delete();
        }
    }
}
