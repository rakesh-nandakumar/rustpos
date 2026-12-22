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
        Schema::table('custom_invoice_templates', function (Blueprint $table) {
            $table->json('layout')->nullable()->after('divider_style')
                ->comment('Drag-and-drop element layout for the Figma-like invoice designer');
            $table->string('paper_size')->default('thermal80')->after('layout')
                ->comment('thermal80 or a4 — the paper stock the layout is designed for');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('custom_invoice_templates', function (Blueprint $table) {
            $table->dropColumn(['layout', 'paper_size']);
        });
    }
};
