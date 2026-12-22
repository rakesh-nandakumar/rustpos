<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('main_categories', function (Blueprint $table) {
            $table->dropUnique('main_categories_tenant_id_name_unique');
            $table->unique(
                ['tenant_id', 'department_id', 'name'],
                'main_categories_tenant_department_name_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('main_categories', function (Blueprint $table) {
            $table->dropUnique('main_categories_tenant_department_name_unique');
            $table->unique(['tenant_id', 'name'], 'main_categories_tenant_id_name_unique');
        });
    }
};
