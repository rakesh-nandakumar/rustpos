<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master Control → Invoice → Business identity → "TIN (Taxpayer Identification
 * Number)".
 *
 * The seller's TIN, printed on the A4 invoice and the 80mm receipt whenever it
 * is filled in. Separate from `invoice_tax_registration_no` (the VAT
 * registration number), which only prints for a VAT-registered tenant: every
 * business has a TIN, VAT-registered or not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->string('invoice_tin')->nullable()->after('invoice_tax_registration_no');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn('invoice_tin');
        });
    }
};
