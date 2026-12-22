<?php

use App\Models\Central\Tenant;
use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Administration → Approval Passwords: each user's own passwords, one per
 * category (App\Services\ApprovalPasswords::categories()). A category decides
 * what its passwords approve: an Administrator password approves anything that
 * asks for one; a Discount approval password only a till discount beyond the
 * cashier limit. Whoever's password is entered is recorded as the approver.
 *
 * Every workspace limited to a list of modules is entitled to the menu (one
 * with no list may use everything already). Roles that may already approve
 * going below the cashier limit (`pos_discount_codes.create`) may manage the
 * passwords too.
 */
return new class extends Migration
{
    private const ACTIONS = ['access', 'create', 'edit', 'delete'];

    public function up(): void
    {
        if (! Schema::hasTable('approval_passwords')) {
            Schema::create('approval_passwords', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                // Whose password it is: the approver recorded when it is used.
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                // What it approves: one of ApprovalPasswords::categories().
                $table->string('category', 30);
                // Keyed hash of the workspace and the password, so the password
                // can be looked up (and so must be unique in the workspace).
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

        // A workspace with no entitlement rows may use everything; giving it
        // rows would limit it to these. Only workspaces already limited to a
        // list are given them.
        foreach (DB::table('tenant_permissions')->whereNotIn('permission_id', $ids)->distinct()->pluck('tenant_id') as $tenantId) {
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
        Schema::dropIfExists('approval_passwords');

        // Keep the catalog permissions and any later role assignments.
    }
};
