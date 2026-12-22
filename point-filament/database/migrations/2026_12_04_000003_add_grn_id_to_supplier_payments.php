<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_payments', function (Blueprint $table): void {
            $table->foreignId('grn_id')->nullable()->after('supplier_id')->constrained('grns')->nullOnDelete();
            $table->index(['tenant_id', 'grn_id']);
        });
    }

    public function down(): void
    {
        Schema::table('supplier_payments', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'grn_id']);
            $table->dropConstrainedForeignId('grn_id');
        });
    }
};
