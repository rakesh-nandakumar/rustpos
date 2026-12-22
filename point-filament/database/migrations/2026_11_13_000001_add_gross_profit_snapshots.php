<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->string('cost_tracking_mode', 16)->default('optional');
        });
        Schema::table('invoice_items', function (Blueprint $table): void {
            // Null means unverifiable; zero is a verified free acquisition.
            $table->decimal('cogs_total', 18, 6)->nullable();
            $table->decimal('original_net_sales', 18, 6)->nullable();
        });
        Schema::table('return_items', function (Blueprint $table): void {
            $table->decimal('net_sales_reversal', 18, 6)->nullable();
            $table->decimal('verified_cogs_reversal', 18, 6)->nullable();
            $table->decimal('assumed_cogs_reversal', 18, 6)->nullable();
        });
        Schema::table('returns', function (Blueprint $table): void {
            $table->string('request_key', 64)->nullable();
            $table->string('request_hash', 64)->nullable();
            $table->unique(['tenant_id', 'request_key'], 'returns_tenant_request_unique');
        });
    }

    public function down(): void
    {
        Schema::table('returns', function (Blueprint $table): void {
            $table->dropUnique('returns_tenant_request_unique');
            $table->dropColumn(['request_key', 'request_hash']);
        });
        Schema::table('return_items', fn (Blueprint $table) => $table->dropColumn(['net_sales_reversal', 'verified_cogs_reversal', 'assumed_cogs_reversal']));
        Schema::table('invoice_items', fn (Blueprint $table) => $table->dropColumn(['cogs_total', 'original_net_sales']));
        Schema::table('tenant_settings', fn (Blueprint $table) => $table->dropColumn('cost_tracking_mode'));
    }
};
