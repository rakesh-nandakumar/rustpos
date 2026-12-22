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
    // Each target replaces exactly the conjunction used by its old handler.
    private const SOURCES = [
        'reports_gross_profit.access' => ['reports_sales.access'],
        'reports_gross_profit.export' => ['reports_sales.export'],
        'reports_missing_cost.access' => ['reports_sales.access'],
        'reports_missing_cost.export' => ['reports_sales.export'],
        'reports_missing_cost.edit' => ['isms_grn.edit'],
        'reports_net_profit.access' => ['reports_profit_loss.access', 'reports_sales.access'],
        'reports_net_profit.export' => ['reports_profit_loss.export', 'reports_sales.export'],
        'isms_return_box.access' => ['isms_returns.access', 'isms_returns.view'],
    ];

    public function up(): void
    {
        $affectedTenants = [];
        DB::transaction(function () use (&$affectedTenants): void {
            MenuSync::run();
            // Register actions added to Expenses / Other Income as well, without
            // reseeding or replacing any existing role's permission choices.
            foreach (PermissionCatalog::allPermissionNames() as $name) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('permissions')->whereIn('name', array_keys(self::SOURCES))->update(['deleted_at' => null]);
            $ids = DB::table('permissions')->whereNull('deleted_at')->pluck('id', 'name');

            foreach (self::SOURCES as $target => $sources) {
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

            // Intentional all-tenant upgrade. Preserve per-user exceptions,
            // including Net Profit access assembled from multiple active roles.
            foreach (User::withoutGlobalScopes()->lazyById(200) as $user) {
                $effective = $user->computeEffectivePermissionNames()->all();
                $inherited = $user->inheritedPermissionNames()->all();
                $overrides = $user->permissionOverrideLists();
                foreach (self::SOURCES as $target => $sources) {
                    $type = null;
                    if (array_intersect($sources, $overrides['revoke']) !== []) {
                        $type = 'deny';
                    } elseif (array_diff($sources, $effective) === []
                        && (! in_array($target, $inherited, true) || array_intersect($sources, $overrides['grant']) !== [])) {
                        $type = 'allow';
                    }
                    if ($type !== null) {
                        // Existing explicit decisions on the new permission win.
                        DB::table('user_permission_overrides')->insertOrIgnore([
                            'user_id' => $user->id, 'permission_id' => $ids[$target],
                            'type' => $type, 'granted_by' => null, 'granted_at' => now(),
                        ]);
                    }
                }
            }
        });
        // Invalidate only after the new grants have committed.
        foreach (User::withoutGlobalScopes()->select('id')->lazyById(200) as $user) {
            $user->flushPermissionCache();
        }
        foreach (array_keys($affectedTenants) as $tenantId) {
            Cache::forget(Tenant::entitlementCacheKey((int) $tenantId));
        }
    }

    public function down(): void
    {
        // Keep administrator permission choices made after this upgrade.
    }
};
