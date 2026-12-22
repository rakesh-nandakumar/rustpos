<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Master Control → POS → "Steady cash float": the Open Till dialog suggests
     * the amount the till was last opened with, not the one it was closed with.
     * Off for every business until a landlord switches it on.
     */
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->boolean('pos_steady_cash_float')->default(false)->after('pos_show_extended_close_report');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn('pos_steady_cash_float');
        });
    }
};
