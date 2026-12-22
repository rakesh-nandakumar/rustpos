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
        Schema::table('suppliers', function (Blueprint $table) {
            $table->unsignedBigInteger('department_id')->nullable()->after('notes');
            $table->unsignedBigInteger('main_category_id')->nullable()->after('department_id');
            $table->unsignedBigInteger('sub_category_id')->nullable()->after('main_category_id');
            
            $table->foreign('department_id')->nullable()->references('id')->on('departments')->nullOnDelete();
            $table->foreign('main_category_id')->nullable()->references('id')->on('main_categories')->nullOnDelete();
            $table->foreign('sub_category_id')->nullable()->references('id')->on('sub_categories')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropForeign(['department_id']);
            $table->dropForeign(['main_category_id']);
            $table->dropForeign(['sub_category_id']);
            $table->dropColumn(['department_id', 'main_category_id', 'sub_category_id']);
        });
    }
};
