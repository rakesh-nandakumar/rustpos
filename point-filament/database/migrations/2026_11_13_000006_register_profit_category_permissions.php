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
    private const MODULES = [
        'isms_expense_categories' => 'reports_expenses',
        'isms_other_income_categories' => 'reports_profit_loss',
    ];

    public function up(): void
    {
        $affectedTenants = [];
        DB::transaction(function () use (&$affectedTenants): void {
            MenuSync::run();
            $names = PermissionCatalog::allPermissionNames();
            foreach ($names as $name) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('permissions')->whereIn('name', $names)->update(['deleted_at' => null]);
            $ids = DB::table('permissions')->whereNull('deleted_at')->pluck('id', 'name');
            foreach (self::MODULES as $target => $source) {
                foreach (['access', 'view', 'create', 'edit', 'delete'] as $action) {
                    $sourceId = $ids[$source.'.'.$action] ?? null;
                    $targetId = $ids[$target.'.'.$action];
                    if ($sourceId === null) {
                        continue;
                    }
                    foreach (DB::table('tenant_permissions')->where('permission_id', $sourceId)->pluck('tenant_id') as $tenantId) {
                        DB::table('tenant_permissions')->insertOrIgnore(['tenant_id' => $tenantId, 'permission_id' => $targetId,
                            'created_at' => now(), 'updated_at' => now()]);
                        $affectedTenants[$tenantId] = true;
                    }
                    // Category deletion is new. Make it assignable within the
                    // existing tenant ceiling, but require an explicit grant.
                    if ($action === 'delete') {
                        continue;
                    }
                    foreach (DB::table('role_permissions')->where('permission_id', $sourceId)->pluck('role_id') as $roleId) {
                        DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $targetId]);
                    }
                    foreach (DB::table('user_permission_overrides')->where('permission_id', $sourceId)->get() as $row) {
                        DB::table('user_permission_overrides')->insertOrIgnore([
                            'user_id' => $row->user_id, 'permission_id' => $targetId, 'type' => $row->type,
                            'granted_by' => $row->granted_by, 'granted_at' => $row->granted_at,
                        ]);
                    }
                }
            }
        });
        foreach (User::withoutGlobalScopes()->select('id')->lazyById(200) as $user) {
            $user->flushPermissionCache();
        }
        foreach (array_keys($affectedTenants) as $tenantId) {
            Cache::forget(Tenant::entitlementCacheKey((int) $tenantId));
        }
    }

    public function down(): void
    {
        // Retain permission choices administrators made after this upgrade.
    }
};
