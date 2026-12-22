<?php

use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Registers the Card Machines menu (module `pos_card_machines`) and grants its
 * permissions to every tenant, role and user that already holds the till
 * permission each one grows out of, so whoever runs the tills' cash today can
 * run the card machines too:
 *
 *  - access / view / export: whoever may see the till cash movements;
 *  - create / edit / settle / adjust: whoever may move cash in and out of a
 *    till.
 *
 * `delete` is only entitled to those tenants, never granted to a role: a
 * machine is retired by switching it off, and deleting one is left to someone
 * given it on purpose.
 */
return new class extends Migration
{
    private const SOURCES = [
        'pos_card_machines.access' => 'pos_cash_movements.access',
        'pos_card_machines.view' => 'pos_cash_movements.access',
        'pos_card_machines.export' => 'pos_cash_movements.export',
        'pos_card_machines.create' => 'pos_cash_movements.create',
        'pos_card_machines.edit' => 'pos_cash_movements.create',
        'pos_card_machines.settle' => 'pos_cash_movements.create',
        'pos_card_machines.adjust' => 'pos_cash_movements.create',
    ];

    /** Entitled to the tenant only (the ceiling), granted to no role or user. */
    private const TENANT_ONLY = [
        'pos_card_machines.delete' => 'pos_cash_movements.create',
    ];

    public function up(): void
    {
        $affectedTenants = [];
        $all = self::SOURCES + self::TENANT_ONLY;

        DB::transaction(function () use (&$affectedTenants, $all): void {
            MenuSync::run();

            foreach (array_keys($all) as $target) {
                DB::table('permissions')->insertOrIgnore(['name' => $target, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('permissions')->whereIn('name', array_keys($all))->update(['deleted_at' => null]);
            $ids = DB::table('permissions')->whereNull('deleted_at')->pluck('id', 'name');

            foreach ($all as $target => $source) {
                if (! isset($ids[$source], $ids[$target])) {
                    continue;
                }

                $tables = ['tenant_permissions' => 'tenant_id'];
                if (isset(self::SOURCES[$target])) {
                    $tables['role_permissions'] = 'role_id';
                }

                foreach ($tables as $table => $ownerColumn) {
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
