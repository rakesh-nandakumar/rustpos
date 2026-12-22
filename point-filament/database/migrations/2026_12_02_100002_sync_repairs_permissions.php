<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

return new class extends Migration
{
    public function up(): void
    {
        if (Artisan::call('menu:sync') !== 0) {
            throw new RuntimeException('Failed to sync the menu and permission catalog.');
        }
    }

    public function down(): void
    {
        // Menu and permission catalog synchronization is not reversible.
    }
};
