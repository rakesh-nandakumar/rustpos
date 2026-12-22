<?php

use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Registers the Cheque Writer menu (`cheque_writer`, `cheque_accounts`) and
 * turns it on for every tenant.
 *
 * Tenants: all of them, whatever else they are entitled to. A tenant with no
 * entitlement rows has no ceiling and already reaches every module; it is left
 * with none, because giving it these rows alone would become its ceiling and
 * shut it out of everything else.
 *
 * People: full administrators have it at once. A role or user that may record
 * supplier payments - who already writes the cheques - gets the matching
 * permission; anyone else is given it in Roles or Users.
 */
return new class extends Migration
{
    private const SOURCES = [
        'cheque_writer.access' => 'isms_supplier_payments.access',
        'cheque_writer.create' => 'isms_supplier_payments.create',
        'cheque_writer.reprint' => 'isms_supplier_payments.create',
        'cheque_writer.cancel' => 'isms_supplier_payments.delete',
        'cheque_writer.export' => 'isms_supplier_payments.export',
        'cheque_accounts.access' => 'isms_supplier_payments.access',
        'cheque_accounts.create' => 'isms_supplier_payments.create',
        'cheque_accounts.edit' => 'isms_supplier_payments.edit',
        'cheque_accounts.delete' => 'isms_supplier_payments.delete',
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            MenuSync::run();

            foreach (array_keys(self::SOURCES) as $target) {
                DB::table('permissions')->insertOrIgnore(['name' => $target, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('permissions')->whereIn('name', array_keys(self::SOURCES))->update(['deleted_at' => null]);
            $ids = DB::table('permissions')->whereNull('deleted_at')->pluck('id', 'name');

            // Every tenant that has a ceiling, not only those with supplier payments.
            foreach (DB::table('tenant_permissions')->distinct()->pluck('tenant_id') as $tenantId) {
                DB::table('tenant_permissions')->insertOrIgnore(array_map(fn (string $target): array => [
                    'tenant_id' => $tenantId,
                    'permission_id' => $ids[$target],
                    'created_at' => now(),
                    'updated_at' => now(),
                ], array_keys(self::SOURCES)));
            }

            foreach (self::SOURCES as $target => $source) {
                if (! isset($ids[$source])) {
                    continue;
                }
                foreach (DB::table('role_permissions')->where('permission_id', $ids[$source])->pluck('role_id') as $roleId) {
                    DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $ids[$target]]);
                }
            }

            // A user granted (or refused) the source permission directly gets
            // the same decision on what grows out of it.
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

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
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
