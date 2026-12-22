<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_database_backups', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->string('tenant_name');
            $table->string('tenant_slug');
            $table->string('environment');
            $table->unsignedBigInteger('central_admin_id')->nullable();
            $table->string('reason');
            $table->string('status')->default('saved');
            $table->string('source_name')->nullable();
            $table->string('path');
            $table->unsignedBigInteger('bytes');
            $table->string('sha256', 64);
            $table->json('summary');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_database_backups');
    }
};
