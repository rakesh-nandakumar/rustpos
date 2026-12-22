<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('return_grns', function (Blueprint $table): void {
            $table->boolean('credit_eligible')->default(false);
            $table->index(['tenant_id', 'branch_id', 'supplier_id', 'credit_eligible'], 'return_grns_credit_lookup');
        });

        Schema::table('grns', function (Blueprint $table): void {
            $table->json('prn_credit_details')->nullable();
        });

        Schema::create('grn_prn_credits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->foreignId('grn_id')->constrained('grns')->restrictOnDelete();
            $table->foreignId('return_grn_id')->constrained('return_grns')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->index(['return_grn_id', 'released_at']);
            $table->unique(['grn_id', 'return_grn_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grn_prn_credits');
        Schema::table('grns', function (Blueprint $table): void {
            $table->dropColumn('prn_credit_details');
        });
        Schema::table('return_grns', function (Blueprint $table): void {
            $table->dropIndex('return_grns_credit_lookup');
            $table->dropColumn('credit_eligible');
        });
    }
};
