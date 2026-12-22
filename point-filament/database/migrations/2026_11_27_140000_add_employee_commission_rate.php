<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employee sales commission: a percentage of each sale the employees on it
 * share, set per workspace in Master Control → POS. The rate in force when a
 * sale is made is kept on each of its employees, so changing the rate later
 * never changes what was already earned.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tenant_settings', 'pos_employee_commission_rate')) {
            Schema::table('tenant_settings', function (Blueprint $table): void {
                // Percent of the sale, e.g. 0.0100 for 0.01%. 0 earns nothing.
                $table->decimal('pos_employee_commission_rate', 7, 4)->default(0);
            });
        }

        if (! Schema::hasColumn('invoice_employees', 'commission_rate')) {
            Schema::table('invoice_employees', function (Blueprint $table): void {
                // The rate when the sale was made. Null: made before commission
                // existed, so it earns none.
                $table->decimal('commission_rate', 7, 4)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoice_employees', 'commission_rate')) {
            Schema::table('invoice_employees', fn (Blueprint $table) => $table->dropColumn('commission_rate'));
        }

        if (Schema::hasColumn('tenant_settings', 'pos_employee_commission_rate')) {
            Schema::table('tenant_settings', fn (Blueprint $table) => $table->dropColumn('pos_employee_commission_rate'));
        }
    }
};
