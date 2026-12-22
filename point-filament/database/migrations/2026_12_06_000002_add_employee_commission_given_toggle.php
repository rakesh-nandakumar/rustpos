<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Employee commission becomes the workspace's own call: a "give commission"
 * switch and the rate, both editable from HRIS (Employee Master and Employee
 * Invoices). Master Control's "Employee commission (sale points)" stays the
 * gate for the feature as a whole.
 *
 * The rate now defaults to 0.05%. Existing workspaces keep what they earn:
 * one with a rate set keeps giving commission at that rate; one that never
 * set a rate has the switch off and the rate field filled in at 0.05%, so
 * nothing starts paying until someone turns it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tenant_settings', 'pos_employee_commission_given')) {
            Schema::table('tenant_settings', function (Blueprint $table): void {
                $table->boolean('pos_employee_commission_given')->default(true);
            });

            DB::table('tenant_settings')->where('pos_employee_commission_rate', '<=', 0)->update([
                'pos_employee_commission_given' => false,
                'pos_employee_commission_rate' => 0.05,
            ]);
        }

        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->decimal('pos_employee_commission_rate', 7, 4)->default(0.05)->change();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->decimal('pos_employee_commission_rate', 7, 4)->default(0)->change();
        });

        if (Schema::hasColumn('tenant_settings', 'pos_employee_commission_given')) {
            DB::table('tenant_settings')->where('pos_employee_commission_given', false)->update(['pos_employee_commission_rate' => 0]);

            Schema::table('tenant_settings', fn (Blueprint $table) => $table->dropColumn('pos_employee_commission_given'));
        }
    }
};
