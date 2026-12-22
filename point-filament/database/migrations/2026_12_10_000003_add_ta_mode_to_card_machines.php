<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('card_machines', function (Blueprint $table) {
            $table->boolean('is_ta_machine')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('card_machines', function (Blueprint $table) {
            $table->dropColumn('is_ta_machine');
        });
    }
};
