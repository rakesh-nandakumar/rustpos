<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advance payments become soft-deletable so a voided advance stays visible
 * with a DELETED badge instead of silently vanishing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_order_payments', function (Blueprint $table) {
            $table->softDeletes()->after('updated_at');
        });
    }

    public function down(): void
    {
        Schema::table('sales_order_payments', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
