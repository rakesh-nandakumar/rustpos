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
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->enum('transfer_type', ['internal', 'external'])->default('internal')->after('id');
            $table->string('to_external_name')->nullable()->after('to_branch_id');
            $table->unsignedBigInteger('to_branch_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropColumn(['transfer_type', 'to_external_name']);
            $table->unsignedBigInteger('to_branch_id')->nullable(false)->change();
        });
    }
};
