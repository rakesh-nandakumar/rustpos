<?php

namespace App\Services\Tenancy\DataPurge;

use App\Filament\Central\Resources\TenantResource;
use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Services\AuditLog;
use App\Services\CurrentContext;

/**
 * Writes Master Control data operations into the tenant's audit log. An
 * operator is not a tenant user, so the operator's email travels in the
 * context and the row is stamped with the tenant via runForTenant — the same
 * pattern as {@see TenantResource::audit()}.
 */
final class DataPurgeAudit
{
    /**
     * @param  CentralAdmin|null  $admin  null when the platform itself ran it (a data migration)
     * @param  array<string, mixed>  $context
     */
    public static function record(Tenant $tenant, ?CentralAdmin $admin, string $action, string $description, array $context = []): void
    {
        app(CurrentContext::class)->runForTenant($tenant, function () use ($tenant, $admin, $action, $description, $context): void {
            AuditLog::record(
                $action,
                $tenant,
                [...$context, 'central_admin' => $admin?->email ?? 'system'],
                null,
                $description,
            );
        });
    }
}
