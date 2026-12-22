<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->text('invoice_note')->nullable();
            $table->string('invoice_footer_phone')->nullable();
            $table->text('invoice_footer_addr')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn(['invoice_note', 'invoice_footer_phone', 'invoice_footer_addr']);
        });
    }
};
