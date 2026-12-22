<?php

use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\MenuSync;
use App\Services\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Carry equivalent report grants forward, verb for verb. Audit reporting
    // requires both invoice-report and audit-log access, never sales alone.
    private const SOURCES = [
        'reports_sales_analytics' => ['reports_sales'],
        'reports_customer_wise_sales' => ['reports_sales'],
        'reports_item_discount_wise_sales' => ['reports_sales'],
        'reports_suppliers' => ['reports_purchases'],
        'reports_stock_reorder' => ['reports_inventory'],
        'reports_invoice_operations_audit' => ['reports_invoices', 'audit_logs'],
    ];

    public function up(): void
    {
        $affectedTenants = [];
        DB::transaction(function () use (&$affectedTenants): void {
            MenuSync::run();
            foreach (PermissionCatalog::allPermissionNames() as $name) {
                DB::table('permissions')->insertOrIgnore([
                    'name' => $name, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $targets = [];
            foreach (self::SOURCES as $target => $sources) {
                foreach (['access', 'export'] as $action) {
                    $targets[$target.'.'.$action] = array_map(fn ($source) => $source.'.'.$action, $sources);
                }
            }
            DB::table('permissions')->whereIn('name', array_keys($targets))->update(['deleted_at' => null]);
            $ids = DB::table('permissions')->whereNull('deleted_at')->pluck('id', 'name');

            foreach ($targets as $target => $sources) {
                $sourceIds = array_map(fn ($source) => $ids[$source] ?? null, $sources);
                if (in_array(null, $sourceIds, true)) {
                    continue;
                }
                foreach (['tenant_permissions' => 'tenant_id', 'role_permissions' => 'role_id'] as $table => $ownerColumn) {
                    $owners = DB::table($table)->whereIn('permission_id', $sourceIds)
                        ->groupBy($ownerColumn)->havingRaw('COUNT(DISTINCT permission_id) = ?', [count($sourceIds)])
                        ->pluck($ownerColumn);
                    foreach ($owners as $ownerId) {
                        $row = [$ownerColumn => $ownerId, 'permission_id' => $ids[$target]];
                        if ($table === 'tenant_permissions') {
                            $row += ['created_at' => now(), 'updated_at' => now()];
                            $affectedTenants[$ownerId] = true;
                        }
                        DB::table($table)->insertOrIgnore($row);
                    }
                }
            }

            // Preserve user exceptions, including grants assembled from more
            // than one role. An explicit decision on a target always wins.
            foreach (User::withoutGlobalScopes()->lazyById(200) as $user) {
                $effective = $user->computeEffectivePermissionNames()->all();
                $inherited = $user->inheritedPermissionNames()->all();
                $overrides = $user->permissionOverrideLists();
                foreach ($targets as $target => $sources) {
                    $type = null;
                    if (array_intersect($sources, $overrides['revoke']) !== []) {
                        $type = 'deny';
                    } elseif (array_diff($sources, $effective) === []
                        && (! in_array($target, $inherited, true) || array_intersect($sources, $overrides['grant']) !== [])) {
                        $type = 'allow';
                    }
                    if ($type !== null) {
                        DB::table('user_permission_overrides')->insertOrIgnore([
                            'user_id' => $user->id, 'permission_id' => $ids[$target],
                            'type' => $type, 'granted_by' => null, 'granted_at' => now(),
                        ]);
                    }
                }
            }
        });

        foreach (array_keys($affectedTenants) as $tenantId) {
            Cache::forget(Tenant::entitlementCacheKey((int) $tenantId));
        }
        foreach (User::withoutGlobalScopes()->select('id')->lazyById(200) as $user) {
            $user->flushPermissionCache();
        }
    }

    public function down(): void
    {
        // Keep access decisions made after the upgrade.
    }
};
