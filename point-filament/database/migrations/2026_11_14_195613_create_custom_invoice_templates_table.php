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
        Schema::create('custom_invoice_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->json('sections'); // Order and visibility of sections (header, items, totals, footer, etc.)
            $table->json('item_columns'); // Which columns to show in items table (name, sku, qty, price, discount, total)
            $table->json('header_fields'); // Which fields to show in header (logo, business name, address, phone, email, etc.)
            $table->json('footer_fields'); // Which fields to show in footer (registration, branches, note)
            $table->string('header_background')->default('#111'); // Header background color
            $table->string('header_text_color')->default('#fff'); // Header text color
            $table->string('font_family')->default('Courier New'); // Font family for thermal
            $table->integer('font_size')->default(11); // Font size
            $table->boolean('show_divider_lines')->default(true); // Show ASCII divider lines
            $table->string('divider_style')->default('='); // Divider character (= or -)
            $table->boolean('is_default')->default(false); // Set as tenant default
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('custom_invoice_templates');
    }
};
