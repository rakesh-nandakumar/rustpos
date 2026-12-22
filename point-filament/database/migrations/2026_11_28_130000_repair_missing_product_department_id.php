<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Restore products.department_id on deployments where the original repair was
 * recorded as applied while the column was still absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'department_id')) {
            if (DB::getDriverName() === 'sqlite') {
                DB::statement('ALTER TABLE products ADD COLUMN department_id INTEGER REFERENCES departments(id) ON DELETE SET NULL');
            } else {
                Schema::table('products', fn (Blueprint $blueprint) => $blueprint->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete());
            }
        }

        DB::table('products')
            ->whereNull('department_id')
            ->whereNotNull('main_category_id')
            ->update(['department_id' => DB::raw('(select main_categories.department_id from main_categories where main_categories.id = products.main_category_id)')]);
    }

    public function down(): void
    {
        // Keep the column and its data; product creation requires it.
    }
};
