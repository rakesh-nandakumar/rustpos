<?php

use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Registers the Unlisted Item Codes master (`isms_unlisted_codes`, Master Data)
 * and the Unlisted Item Sales report (`reports_unlisted_sales`, Reports), and
 * grants them to every tenant, role and user that already holds the permission
 * each one grows out of:
 *
 *  - the codes: whoever may set up main categories - a code is filed under
 *    them, and is the same kind of catalogue housekeeping;
 *  - the report: whoever may see the Discount Report, the nearest line-level
 *    sales report.
 */
return new class extends Migration
{
    private const SOURCES = [
        'isms_unlisted_codes.access' => 'isms_main_categories.access',
        'isms_unlisted_codes.create' => 'isms_main_categories.create',
        'isms_unlisted_codes.edit' => 'isms_main_categories.edit',
        'isms_unlisted_codes.delete' => 'isms_main_categories.delete',
        'reports_unlisted_sales.access' => 'reports_item_discount_wise_sales.access',
        'reports_unlisted_sales.export' => 'reports_item_discount_wise_sales.export',
    ];

    public function up(): void
    {
        $affectedTenants = [];

        DB::transaction(function () use (&$affectedTenants): void {
            MenuSync::run();

            foreach (array_keys(self::SOURCES) as $target) {
                DB::table('permissions')->insertOrIgnore(['name' => $target, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('permissions')->whereIn('name', array_keys(self::SOURCES))->update(['deleted_at' => null]);
            $ids = DB::table('permissions')->whereNull('deleted_at')->pluck('id', 'name');

            foreach (self::SOURCES as $target => $source) {
                if (! isset($ids[$source], $ids[$target])) {
                    continue;
                }

                foreach (['tenant_permissions' => 'tenant_id', 'role_permissions' => 'role_id'] as $table => $ownerColumn) {
                    foreach (DB::table($table)->where('permission_id', $ids[$source])->pluck($ownerColumn) as $ownerId) {
                        $row = [$ownerColumn => $ownerId, 'permission_id' => $ids[$target]];
                        if ($table === 'tenant_permissions') {
                            $row += ['created_at' => now(), 'updated_at' => now()];
                            $affectedTenants[$ownerId] = true;
                        }
                        DB::table($table)->insertOrIgnore($row);
                    }
                }
            }

            // A user granted (or refused) the source permission directly gets
            // the same decision on what grows out of it.
            foreach (User::withoutGlobalScopes()->lazyById(200) as $user) {
                $effective = $user->computeEffectivePermissionNames()->all();
                $inherited = $user->inheritedPermissionNames()->all();
                $overrides = $user->permissionOverrideLists();

                foreach (self::SOURCES as $target => $source) {
                    if (! isset($ids[$target])) {
                        continue;
                    }

                    $type = null;
                    if (in_array($source, $overrides['revoke'], true)) {
                        $type = 'deny';
                    } elseif (in_array($source, $effective, true)
                        && (! in_array($target, $inherited, true) || in_array($source, $overrides['grant'], true))) {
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
        // Preserve subsequent permission decisions.
    }
};
