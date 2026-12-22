<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('return_grns', function (Blueprint $table) {
            $table->dropUnique('return_grns_return_grn_number_unique');
            $table->unique(['tenant_id', 'return_grn_number']);
        });
        Schema::table('income_statement_rollback_archive', function (Blueprint $table) {
            $table->dropUnique('income_statement_archive_source_unique');
            $table->unique(['tenant_id', 'source_table', 'source_id'], 'income_statement_archive_source_unique');
        });
    }

    public function down(): void
    {
        // Reinstating global uniqueness can fail once businesses share document numbers.
        Schema::table('return_grns', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'return_grn_number']);
            $table->unique('return_grn_number');
        });
        Schema::table('income_statement_rollback_archive', function (Blueprint $table) {
            $table->dropUnique('income_statement_archive_source_unique');
            $table->unique(['source_table', 'source_id'], 'income_statement_archive_source_unique');
        });
    }
};
