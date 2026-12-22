<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_till_access', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('till_id')->constrained('tills')->cascadeOnDelete();
            $table->primary(['user_id', 'till_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_till_access');
    }
};
