<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who created, changed and deleted each department.
 *
 * Guarded: 2026_11_26_000000_complete_department_columns (from the development
 * branch) adds the same three columns, so a server that ran it first — or a new
 * database, which runs both — already has them. Where this ran first, that one
 * skips them in turn.
 */
return new class extends Migration
{
    private const COLUMNS = ['created_by', 'updated_by', 'deleted_by'];

    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('departments', $column)) {
                continue;
            }

            // Laravel adds a foreign key to a SQLite table by rebuilding it;
            // SQLite can add the column and its key together instead.
            if (DB::getDriverName() === 'sqlite') {
                DB::statement("ALTER TABLE departments ADD COLUMN {$column} INTEGER REFERENCES users(id) ON DELETE SET NULL");

                continue;
            }

            Schema::table('departments', fn (Blueprint $table) => $table->foreignId($column)->nullable()->constrained('users')->nullOnDelete());
        }
    }

    public function down(): void
    {
        // Kept: 2026_11_26_000000_complete_department_columns may have added
        // them, and Department (Auditable) cannot be saved without them.
    }
};
