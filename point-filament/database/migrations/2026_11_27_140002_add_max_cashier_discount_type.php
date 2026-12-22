<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_suppliers', 'max_discount_type')) {
            Schema::table('product_suppliers', function (Blueprint $table): void {
                $table->enum('max_discount_type', ['fixed', 'percentage'])
                    ->default('fixed')
                    ->after('max_discount');
            });

            DB::table('product_suppliers')
                ->whereNull('max_discount_type')
                ->orWhereNotIn('max_discount_type', ['fixed', 'percentage'])
                ->update(['max_discount_type' => 'fixed']);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_suppliers', 'max_discount_type')) {
            Schema::table('product_suppliers', fn (Blueprint $table) => $table->dropColumn('max_discount_type'));
        }
    }
};
