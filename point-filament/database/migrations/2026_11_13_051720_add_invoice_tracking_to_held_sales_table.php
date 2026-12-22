<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('held_sales', function (Blueprint $table) {
            $table->enum('status', ['held', 'resumed', 'discarded'])->default('held')->after('held_at');
            $table->foreignId('invoice_id')->nullable()->after('status')->constrained('invoices')->cascadeOnUpdate()->nullOnDelete();
            $table->timestamp('ended_at')->nullable()->after('invoice_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('held_sales', function (Blueprint $table) {
            $table->dropForeign(['invoice_id']);
            $table->dropColumn(['status', 'invoice_id', 'ended_at']);
        });
    }
};
