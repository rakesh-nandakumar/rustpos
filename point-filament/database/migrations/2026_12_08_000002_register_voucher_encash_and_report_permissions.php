<?php

use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Registers the permissions behind the voucher cash-out and the voucher
 * reports, and grants each to every tenant, role and user that already holds
 * the permission it grows out of, so nobody loses what they could do:
 *
 *  - `pos.voucher_encash` (cash a voucher out at the till): whoever may
 *    already take cash out of the till drawer.
 *  - `reports_vouchers.*` (Voucher Sales / Voucher Cash-out reports):
 *    whoever may already see and export the vouchers list.
 */
return new class extends Migration
{
    private const SOURCES = [
        'pos.voucher_encash' => 'pos_cash_movements.create',
        'reports_vouchers.access' => 'isms_vouchers.access',
        'reports_vouchers.export' => 'isms_vouchers.export',
    ];

    public function up(): void
    {
        $affectedTenants = [];
        DB::transaction(function () use (&$affectedTenants): void {
            MenuSync::run();
            foreach (self::SOURCES as $target => $source) {
                DB::table('permissions')->insertOrIgnore(['name' => $target, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('permissions')->whereIn('name', array_keys(self::SOURCES))->update(['deleted_at' => null]);
            $ids = DB::table('permissions')->whereNull('deleted_at')->pluck('id', 'name');

            foreach (self::SOURCES as $target => $source) {
                if (! isset($ids[$source])) {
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
                foreach (self::SOURCES as $target => $source) {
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
