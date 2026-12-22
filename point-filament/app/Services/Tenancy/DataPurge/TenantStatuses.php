<?php

namespace App\Services\Tenancy\DataPurge;

use App\Models\Lookups\Status;
use Illuminate\Support\Facades\DB;

/**
 * Status ids of one tenant, read without a bound tenant context — the purge
 * engine runs from Master Control, where {@see Status::idOf()}'s tenant scope
 * has nothing to resolve against.
 */
final class TenantStatuses
{
    /**
     * @param  list<string>  $codes
     * @return list<int>
     */
    public static function ids(int $tenantId, string $context, array $codes): array
    {
        return DB::table('statuses')
            ->where('tenant_id', $tenantId)
            ->where('context', $context)
            ->whereIn('code', $codes)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    public static function id(int $tenantId, string $context, string $code): ?int
    {
        return self::ids($tenantId, $context, [$code])[0] ?? null;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public static function options(int $tenantId, string $context): array
    {
        return DB::table('statuses')
            ->where('tenant_id', $tenantId)
            ->where('context', $context)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();
    }
}
