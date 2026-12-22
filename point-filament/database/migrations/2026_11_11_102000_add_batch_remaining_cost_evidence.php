<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_batches', function (Blueprint $table): void {
            $table->decimal('cost_remaining_amount', 18, 2)->nullable();
            $table->decimal('cost_remaining_quantity', 16, 4)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('stock_batches')->whereNotNull('cost_remaining_amount')->orWhereNotNull('cost_remaining_quantity')->exists()) {
            throw new RuntimeException('Cannot remove remaining inventory cost evidence while it contains data.');
        }
        Schema::table('stock_batches', function (Blueprint $table): void {
            $table->dropColumn(['cost_remaining_amount', 'cost_remaining_quantity']);
        });
    }
};
