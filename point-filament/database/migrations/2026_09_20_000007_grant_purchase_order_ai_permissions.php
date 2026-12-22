<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Three new permissions ship with this feature:
 *   - isms_purchase_orders.confirm      (the new draft→confirmed PO step)
 *   - isms_purchase_orders.ai_recommend (the "AI Recommendations" button on
 *                                        the PO create page)
 *   - isms_ai_recommendations.access    (the standalone AI Recommendations
 *                                        hub page)
 *
 * `permissions` is a global catalog (not tenant-scoped) and would normally
 * be derived from MenuDefinition by PermissionsAndRolesSeeder, but that
 * seeder's role sync only touches the fixed SYSTEM roles (Full
 * Administrator, Manager, Auditor, Sales Person) — none of which currently
 * hold any isms_purchase_orders permission, so it has nothing to extend.
 * The real Purchasing access in this system lives on tenant-defined CUSTOM
 * roles, which a menu/seeder change never touches (see
 * memory: "access-control.json is a stale snapshot"). This migration
 * extends those directly, everywhere, in one pass:
 *
 *   - tenant_permissions: every tenant already entitled to
 *     isms_purchase_orders.access is entitled to all three new permissions
 *     — a tenant that could use Purchasing at all can use its AI and
 *     confirmation step too; Master Control can still revoke it per tenant
 *     afterwards.
 *   - role_permissions: every role that already holds
 *     isms_purchase_orders.send — today's de-facto "can move a PO forward"
 *     grant — gains confirm, ai_recommend and isms_ai_recommendations.access.
 *     A role that only views/creates POs (no send) is left untouched rather
 *     than guessed at.
 *
 * Idempotent (insertOrIgnore throughout) and fully reversible: down() drops
 * the three Permission rows, which cascades to every tenant_permissions /
 * role_permissions row this migration (or anyone else) created for them.
 */
return new class extends Migration
{
    private const NEW_PERMISSIONS = [
        'isms_purchase_orders.confirm',
        'isms_purchase_orders.ai_recommend',
        'isms_ai_recommendations.access',
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::NEW_PERMISSIONS as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('name', self::NEW_PERMISSIONS)
            ->pluck('id', 'name');

        // Entitle every tenant already entitled to isms_purchase_orders.access.
        $accessPermissionId = DB::table('permissions')->where('name', 'isms_purchase_orders.access')->value('id');

        if ($accessPermissionId !== null) {
            $entitledTenantIds = DB::table('tenant_permissions')
                ->where('permission_id', $accessPermissionId)
                ->pluck('tenant_id');

            $tenantRows = [];
            foreach ($entitledTenantIds as $tenantId) {
                foreach ($permissionIds as $permissionId) {
                    $tenantRows[] = ['tenant_id' => $tenantId, 'permission_id' => $permissionId, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            if ($tenantRows !== []) {
                DB::table('tenant_permissions')->insertOrIgnore($tenantRows);
            }
        }

        // Grant every role that already holds isms_purchase_orders.send.
        $sendPermissionId = DB::table('permissions')->where('name', 'isms_purchase_orders.send')->value('id');

        if ($sendPermissionId !== null) {
            $roleIds = DB::table('role_permissions')
                ->where('permission_id', $sendPermissionId)
                ->pluck('role_id');

            $roleRows = [];
            foreach ($roleIds as $roleId) {
                foreach ($permissionIds as $permissionId) {
                    $roleRows[] = ['role_id' => $roleId, 'permission_id' => $permissionId];
                }
            }
            if ($roleRows !== []) {
                DB::table('role_permissions')->insertOrIgnore($roleRows);
            }
        }
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('name', self::NEW_PERMISSIONS)->delete();
    }
};
