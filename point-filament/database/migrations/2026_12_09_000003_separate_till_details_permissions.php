<?php

use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const NEW_PERMISSIONS = [
        'pos_till_details.access',
        'pos_till_details.close',
    ];

    /** @var array<string, string> New permission => existing shared permission. */
    private const PERMISSION_SOURCES = [
        'pos_till_details.close' => 'pos_cash_movements.create',
    ];

    public function up(): void
    {
        $affectedTenants = [];

        DB::transaction(function () use (&$affectedTenants): void {
            MenuSync::run();

            foreach (self::NEW_PERMISSIONS as $name) {
                DB::table('permissions')->insertOrIgnore([
                    'name' => $name,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $ids = DB::table('permissions')
                ->whereIn('name', array_merge(self::NEW_PERMISSIONS, array_values(self::PERMISSION_SOURCES)))
                ->pluck('id', 'name');

            foreach (self::PERMISSION_SOURCES as $target => $source) {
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

            foreach (User::withoutGlobalScopes()->lazyById(200) as $user) {
                $effective = $user->computeEffectivePermissionNames()->all();
                $inherited = $user->inheritedPermissionNames()->all();
                $overrides = $user->permissionOverrideLists();

                foreach (self::PERMISSION_SOURCES as $target => $source) {
                    $type = null;

                    if (in_array($source, $overrides['revoke'], true)) {
                        $type = 'deny';
                    } elseif (in_array($source, $effective, true)
                        && (! in_array($target, $inherited, true) || in_array($source, $overrides['grant'], true))) {
                        $type = 'allow';
                    }

                    if ($type !== null && isset($ids[$target])) {
                        DB::table('user_permission_overrides')->insertOrIgnore([
                            'user_id' => $user->id,
                            'permission_id' => $ids[$target],
                            'type' => $type,
                            'granted_by' => null,
                            'granted_at' => now(),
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
