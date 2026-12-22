<?php

use App\Services\MenuSync;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        MenuSync::run();
    }

    public function down(): void
    {
        // Keep the reconciled menu in place on rollback.
    }
};
