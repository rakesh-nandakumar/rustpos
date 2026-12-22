<?php

use App\Models\Catalog\SubCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Backfill department_id for existing sub categories
        // Each sub category gets the department from its main category
        DB::statement('
            UPDATE sub_categories sc
            LEFT JOIN main_categories mc ON sc.main_category_id = mc.id
            SET sc.department_id = mc.department_id
            WHERE sc.department_id IS NULL
            AND mc.department_id IS NOT NULL
        ');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Set department_id back to null for sub categories that were backfilled
        DB::statement('
            UPDATE sub_categories
            SET department_id = NULL
            WHERE department_id IS NOT NULL
        ');
    }
};
