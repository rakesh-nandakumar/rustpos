<?php

use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The day-to-day preferences that moved from Master Control into the tenant's
 * own Administration → Business Settings (formerly Site Settings) get one
 * permission per section: Appearance, Till & checkout, Sales orders and
 * Purchasing. No setting value moves; they stay in their `tenant_settings`
 * columns.
 *
 * Tenants: only those with a ceiling that already lets them open the page
 * (`site_settings.access`) get the new rows. A tenant with no entitlement rows
 * has no ceiling and reaches them already; giving it these rows alone would
 * become its ceiling and shut it out of everything else.
 *
 * People: no role gets them. Full administrators have them at once, so only
 * they can change these settings until they hand a section to someone.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'site_settings.edit_appearance',
        'site_settings.edit_pos',
        'site_settings.edit_sales_orders',
        'site_settings.edit_purchasing',
    ];

    public function up(): void
    {
        $now = now();

        DB::transaction(function () use ($now): void {
            MenuSync::run();

            foreach (self::PERMISSIONS as $name) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('permissions')->whereIn('name', self::PERMISSIONS)->update(['deleted_at' => null]);
            $ids = DB::table('permissions')->whereIn('name', self::PERMISSIONS)->pluck('id')->all();

            $tenantIds = DB::table('tenant_permissions as tp')
                ->join('permissions as p', 'p.id', '=', 'tp.permission_id')
                ->where('p.name', 'site_settings.access')
                ->distinct()
                ->pluck('tp.tenant_id');

            foreach ($tenantIds as $tenantId) {
                DB::table('tenant_permissions')->insertOrIgnore(array_map(fn ($id): array => [
                    'tenant_id' => $tenantId,
                    'permission_id' => $id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $ids));
            }
        });

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            Cache::forget(Tenant::entitlementCacheKey((int) $tenantId));
            Cache::forget(Tenant::settingsCacheKey((int) $tenantId));
        }
        foreach (User::withoutGlobalScopes()->select('id')->lazyById(200) as $user) {
            $user->flushPermissionCache();
        }
    }

    public function down(): void
    {
        // Keep the grants: a business may already have handed sections on.
    }
};
