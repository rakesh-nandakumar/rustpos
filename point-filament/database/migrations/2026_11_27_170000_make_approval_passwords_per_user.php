<?php

use App\Models\Central\Tenant;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Approval passwords became each user's own, with a category deciding what
 * they approve. A database that ran the first version of
 * 2026_11_27_160000 has one workspace-wide password per place (`purpose`,
 * `password`), which says nothing about whose it is and cannot be carried
 * over: that table is rebuilt empty, and its passwords must be set again per
 * person. A database created since already has the new shape and keeps it.
 *
 * Also grants the four permissions (the first version had `access` and
 * `update`) the same way 2026_11_27_160000 does now, and repairs workspaces
 * the first version wrongly limited to approval passwords alone (see below).
 */
return new class extends Migration
{
    private const ACTIONS = ['access', 'create', 'edit', 'delete'];

    public function up(): void
    {
        if (Schema::hasTable('approval_passwords') && Schema::hasColumn('approval_passwords', 'purpose')) {
            Schema::drop('approval_passwords');
        }

        if (! Schema::hasTable('approval_passwords')) {
            Schema::create('approval_passwords', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('category', 30);
                $table->string('password_hash', 64);
                $table->timestamp('last_used_at')->nullable();
                $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['tenant_id', 'password_hash']);
                $table->unique(['tenant_id', 'user_id', 'category']);
            });
        }

        MenuSync::run();

        $now = now();
        $names = array_map(fn (string $action): string => 'approval_passwords.'.$action, self::ACTIONS);

        foreach ($names as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        }

        $ids = DB::table('permissions')->whereIn('name', $names)->pluck('id');
        $approverId = DB::table('permissions')->where('name', 'pos_discount_codes.create')->value('id');

        // The first version entitled EVERY workspace, which limited one with
        // no entitlement rows (allowed everything) to these alone. Such a
        // workspace now holds nothing but approval_passwords rows: remove
        // them, so it may use everything again.
        $allIds = DB::table('permissions')->whereIn('name', [...$names, 'approval_passwords.update'])->pluck('id');

        foreach (DB::table('tenant_permissions')->whereIn('permission_id', $allIds)->distinct()->pluck('tenant_id') as $tenantId) {
            $other = DB::table('tenant_permissions')->where('tenant_id', $tenantId)->whereNotIn('permission_id', $allIds)->exists();

            if (! $other) {
                DB::table('tenant_permissions')->where('tenant_id', $tenantId)->delete();
                Cache::forget(Tenant::entitlementCacheKey((int) $tenantId));
            }
        }

        // Only workspaces limited to a list are given the new rows.
        foreach (DB::table('tenant_permissions')->whereNotIn('permission_id', $allIds)->distinct()->pluck('tenant_id') as $tenantId) {
            foreach ($ids as $permissionId) {
                DB::table('tenant_permissions')->insertOrIgnore([
                    'tenant_id' => $tenantId, 'permission_id' => $permissionId, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            Cache::forget(Tenant::entitlementCacheKey((int) $tenantId));
        }

        if ($approverId !== null) {
            foreach (DB::table('role_permissions')->where('permission_id', $approverId)->pluck('role_id') as $roleId) {
                foreach ($ids as $permissionId) {
                    DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
                }
            }
        }
    }

    public function down(): void
    {
        // The first version's passwords are gone either way.
    }
};
