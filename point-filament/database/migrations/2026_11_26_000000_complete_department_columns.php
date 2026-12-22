<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The columns Departments reads and writes but was never given: the product
 * form requires products.department_id, and Department (Auditable) stamps who
 * created and changed it. Without them no product and no department can be
 * saved. Guarded, because a server may already have been given them by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addReference('products', 'department_id', 'departments');

        foreach (['created_by', 'updated_by', 'deleted_by'] as $column) {
            $this->addReference('departments', $column, 'users');
        }

        // A product belongs to the department of its main category.
        DB::table('products')
            ->whereNull('department_id')
            ->whereNotNull('main_category_id')
            ->update(['department_id' => DB::raw('(select main_categories.department_id from main_categories where main_categories.id = products.main_category_id)')]);
    }

    public function down(): void
    {
        // Kept: they may have been there before this migration, and the
        // product form cannot be saved without them.
    }

    private function addReference(string $table, string $column, string $references): void
    {
        if (Schema::hasColumn($table, $column)) {
            return;
        }

        // Laravel adds a foreign key to a SQLite table by rebuilding it, which
        // SQLite refuses for a table a reporting view reads. SQLite can add the
        // column and its key together, without rebuilding anything.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("ALTER TABLE {$table} ADD COLUMN {$column} INTEGER REFERENCES {$references}(id) ON DELETE SET NULL");

            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->foreignId($column)->nullable()->constrained($references)->nullOnDelete());
    }
};
