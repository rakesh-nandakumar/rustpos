<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tenant-wide "quarantine" for archived (TA) invoices: while set, every
     * account in the tenant is treated as a TA user and the archived invoices
     * pages are hidden. Per-user `is_ta_user` flags are never touched, so
     * releasing restores the tenant exactly as it was.
     */
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->boolean('is_ta_quarantined')->default(false);
            $table->timestamp('ta_quarantined_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['is_ta_quarantined', 'ta_quarantined_at']);
        });
    }
};
