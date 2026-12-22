<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a business uses approval passwords (PosSettings::approvalPasswordsEnabled()).
 *
 * Off by default, so the till and GRNs of every business work as they always
 * did. Left on only where approval passwords are already in use: a business
 * that has set one up. Switched on anywhere else (VISVAM's live workspace
 * included), its cashiers would be asked for a password nobody holds yet, so
 * that is a landlord's step in Master Control → POS, after creating one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tenant_settings', 'pos_approval_passwords_enabled')) {
            Schema::table('tenant_settings', function (Blueprint $table): void {
                $table->boolean('pos_approval_passwords_enabled')->default(false);
            });
        }

        $inUse = Schema::hasTable('approval_passwords')
            ? DB::table('approval_passwords')->distinct()->pluck('tenant_id')
            : collect();

        $now = now();

        foreach ($inUse->filter()->unique() as $tenantId) {
            if (DB::table('tenant_settings')->where('tenant_id', $tenantId)->exists()) {
                DB::table('tenant_settings')->where('tenant_id', $tenantId)->update(['pos_approval_passwords_enabled' => true, 'updated_at' => $now]);
            } else {
                DB::table('tenant_settings')->insert(['tenant_id' => $tenantId, 'pos_approval_passwords_enabled' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tenant_settings', 'pos_approval_passwords_enabled')) {
            Schema::table('tenant_settings', fn (Blueprint $table) => $table->dropColumn('pos_approval_passwords_enabled'));
        }
    }
};
