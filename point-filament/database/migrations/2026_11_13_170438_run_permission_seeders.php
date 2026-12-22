<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Artisan::call('menu:sync');
        Artisan::call('db:seed', ['--class' => 'PermissionsAndRolesSeeder']);
        Artisan::call('db:seed', ['--class' => 'AccessControlSeeder']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Seeders cannot be rolled back
    }
};
