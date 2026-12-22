<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An employee's last name is optional in the Employee Master: many staff are
 * known by initials and one name ("R. M. Indrani"), held in first_name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('last_name', 100)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('employees')->whereNull('last_name')->update(['last_name' => '']);

        Schema::table('employees', function (Blueprint $table) {
            $table->string('last_name', 100)->nullable(false)->change();
        });
    }
};
