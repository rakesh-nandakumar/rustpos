<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('approval_passwords')) {
            return;
        }

        Schema::table('approval_passwords', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'password_hash']);
            $table->unique(['tenant_id', 'category', 'password_hash']);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('approval_passwords')) {
            return;
        }

        Schema::table('approval_passwords', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'category', 'password_hash']);
            $table->unique(['tenant_id', 'password_hash']);
        });
    }
};
