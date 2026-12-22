<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_sessions', function (Blueprint $table): void {
            $table->timestamp('cashier_closed_at')->nullable();
            $table->foreignId('cashier_closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('cashier_counted_balance', 12, 2)->nullable();
            $table->decimal('cashier_expected_balance', 12, 2)->nullable();
            $table->text('cashier_close_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pos_sessions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cashier_closed_by');
            $table->dropColumn(['cashier_closed_at', 'cashier_counted_balance', 'cashier_expected_balance', 'cashier_close_note']);
        });
    }
};
