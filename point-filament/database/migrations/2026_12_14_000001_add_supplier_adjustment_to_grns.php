<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grns', function (Blueprint $table): void {
            $table->string('supplier_adjustment_reason', 200)->nullable();
            $table->string('supplier_adjustment_other_reason', 200)->nullable();
            $table->decimal('supplier_adjustment_amount', 14, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('grns', function (Blueprint $table): void {
            $table->dropColumn(['supplier_adjustment_reason', 'supplier_adjustment_other_reason', 'supplier_adjustment_amount']);
        });
    }
};
