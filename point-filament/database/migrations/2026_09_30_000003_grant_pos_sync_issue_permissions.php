<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Three new permissions ship with the Sale Sync Issues screen:
 *   - pos_sync_issues.access   (see the queue of till sales the server could
 *                               not post, and the sale behind each)
 *   - pos_sync_issues.resolve  (retry one, or post it with a manager's fixes)
 *   - pos_sync_issues.void     (cancel one that should not be posted)
 *
 * `permissions` is a global catalog normally derived from MenuDefinition by
 * PermissionsAndRolesSeeder, but that seeder only touches the fixed SYSTEM
 * roles and never a tenant's entitlement ceiling or its custom roles. A tenant
 * whose entitlements are already configured would otherwise not be entitled to
 * a module it has never heard of — and a sale waiting for review that nobody
 * can open is exactly the failure this screen exists to prevent. So, in one
 * idempotent pass (the precedent is 2026_09_20_000007):
 *
 *   - tenant_permissions: every tenant already entitled to pos.access is
 *     entitled to all three — anyone who can run a till can be sent these sales
 *     back; Master Control can still revoke per tenant.
 *   - role_permissions: every role that already holds pos_cash_movements.create
 *     (today's de-facto "trusted with the till's money" grant) gains all three.
 *     A cashier who cannot withdraw cash is not guessed into resolving sales.
 *     Full-administrator roles bypass permissions and need nothing.
 *
 * insertOrIgnore throughout; down() drops the Permission rows, which cascades
 * to every tenant_permissions / role_permissions row created for them.
 */
return new class extends Migration
{
    private const NEW_PERMISSIONS = [
        'pos_sync_issues.access',
        'pos_sync_issues.resolve',
        'pos_sync_issues.void',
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

        $posAccessId = DB::table('permissions')->where('name', 'pos.access')->value('id');

        if ($posAccessId !== null) {
            $tenantRows = [];
            foreach (DB::table('tenant_permissions')->where('permission_id', $posAccessId)->pluck('tenant_id') as $tenantId) {
                foreach ($permissionIds as $permissionId) {
                    $tenantRows[] = ['tenant_id' => $tenantId, 'permission_id' => $permissionId, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            if ($tenantRows !== []) {
                DB::table('tenant_permissions')->insertOrIgnore($tenantRows);
            }
        }

        $trustedId = DB::table('permissions')->where('name', 'pos_cash_movements.create')->value('id');

        if ($trustedId !== null) {
            $roleRows = [];
            foreach (DB::table('role_permissions')->where('permission_id', $trustedId)->pluck('role_id') as $roleId) {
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
