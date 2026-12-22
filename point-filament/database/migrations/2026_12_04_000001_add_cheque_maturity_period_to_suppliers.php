<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table): void {
            $table->string('cheque_maturity_period', 20)->nullable();
            $table->unsignedSmallInteger('cheque_maturity_custom_value')->nullable();
            $table->string('cheque_maturity_custom_unit', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table): void {
            $table->dropColumn([
                'cheque_maturity_period',
                'cheque_maturity_custom_value',
                'cheque_maturity_custom_unit',
            ]);
        });
    }
};
