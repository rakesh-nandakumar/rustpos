<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('pos_session_id')->nullable()->constrained('pos_sessions')->nullOnDelete()->after('branch_id');
            $table->index('pos_session_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropForeign(['pos_session_id']);
            $table->dropIndex(['pos_session_id']);
            $table->dropColumn('pos_session_id');
        });
    }
};
