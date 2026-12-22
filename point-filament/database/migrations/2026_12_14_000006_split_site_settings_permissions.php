<?php

use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SECTION_PERMISSIONS = [
        'site_settings.edit_branding',
        'site_settings.edit_business_details',
        'site_settings.edit_customer_display',
        'site_settings.edit_invoice_footer',
    ];

    private const LEGACY_PERMISSION = 'site_settings.edit';

    public function up(): void
    {
        $tenantIds = DB::table('tenants')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $now = now();

        DB::transaction(function () use ($tenantIds, $now): void {
            MenuSync::run();

            foreach (self::SECTION_PERMISSIONS as $name) {
                DB::table('permissions')->insertOrIgnore([
                    'name' => $name,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            DB::table('permissions')->whereIn('name', self::SECTION_PERMISSIONS)->update(['deleted_at' => null]);

            $targetIds = DB::table('permissions')->whereIn('name', self::SECTION_PERMISSIONS)->pluck('id', 'name');
            $entitlements = [];
            foreach ($tenantIds as $tenantId) {
                foreach ($targetIds as $permissionId) {
                    $entitlements[] = [
                        'tenant_id' => $tenantId,
                        'permission_id' => $permissionId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            if ($entitlements !== []) {
                DB::table('tenant_permissions')->insertOrIgnore($entitlements);
            }

            $legacyId = DB::table('permissions')->where('name', self::LEGACY_PERMISSION)->value('id');
            if ($legacyId !== null) {
                $roleIds = DB::table('role_permissions')->where('permission_id', $legacyId)->pluck('role_id');
                $roleGrants = [];
                foreach ($roleIds as $roleId) {
                    foreach ($targetIds as $permissionId) {
                        $roleGrants[] = ['role_id' => $roleId, 'permission_id' => $permissionId];
                    }
                }
                if ($roleGrants !== []) {
                    DB::table('role_permissions')->insertOrIgnore($roleGrants);
                }

                if (Schema::hasTable('user_permission_overrides')) {
                    $overrides = DB::table('user_permission_overrides')->where('permission_id', $legacyId)->get();
                    $newOverrides = [];
                    foreach ($overrides as $override) {
                        foreach ($targetIds as $permissionId) {
                            $newOverrides[] = [
                                'user_id' => $override->user_id,
                                'permission_id' => $permissionId,
                                'type' => $override->type,
                                'granted_by' => $override->granted_by,
                                'granted_at' => $override->granted_at,
                            ];
                        }
                    }
                    if ($newOverrides !== []) {
                        DB::table('user_permission_overrides')->insertOrIgnore($newOverrides);
                    }
                }

                DB::table('permissions')->where('id', $legacyId)->delete();
            }
        });

        foreach ($tenantIds as $tenantId) {
            Cache::forget(Tenant::entitlementCacheKey($tenantId));
        }
        foreach (User::withoutGlobalScopes()->select('id')->lazyById(200) as $user) {
            $user->flushPermissionCache();
        }
    }

    public function down(): void
    {
        // Keep section-specific grants so tenant administrators' decisions are preserved.
    }
};
