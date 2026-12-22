<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('damages', function (Blueprint $table): void {
            // Historical non-null values may be sale prices or latest GRN prices.
            $table->boolean('cost_verified')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('damages')->where('cost_verified', true)->exists()) {
            throw new RuntimeException('Cannot remove damage cost verification while verified evidence exists.');
        }

        Schema::table('damages', function (Blueprint $table): void {
            $table->dropColumn('cost_verified');
        });
    }
};
