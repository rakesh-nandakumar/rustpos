<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->string('quotation_number', 30);
            $table->foreignId('branch_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamp('expires_at')->nullable();
            $table->decimal('subtotal', 16, 2)->default(0);
            $table->decimal('vat_total', 16, 2)->default(0);
            $table->decimal('net_total', 16, 2)->default(0);
            $table->text('note')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('converted_invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->timestamp('invoiced_at')->nullable();
            foreach (['created_by', 'updated_by', 'deleted_by'] as $column) {
                $table->foreignId($column)->nullable()->constrained('users')->nullOnDelete();
            }
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'quotation_number']);
            $table->index(['tenant_id', 'branch_id', 'status']);
        });

        Schema::create('quotation_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->foreignId('quotation_id')->constrained('quotations')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('product_name');
            $table->string('product_sku')->nullable();
            $table->string('product_barcode')->nullable();
            $table->decimal('quantity', 12, 4);
            $table->decimal('reference_price', 12, 2);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('vat_rate', 5, 2)->default(0);
            $table->decimal('vat_amount', 16, 2)->default(0);
            $table->decimal('line_total', 16, 2);
            $table->timestamps();
        });

        // A bulk price may need more than two decimal places as a percentage.
        // Retain the full discount amount range used by existing invoice lines.
        // SQLite does not enforce decimal scale; rebuilding its table would
        // temporarily invalidate the existing sales_item_summary_view.
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::table('invoice_items', fn (Blueprint $table) => $table->decimal('discount_value', 26, 14)->default(0)->change());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('quotation_items');
        Schema::dropIfExists('quotations');
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::table('invoice_items', fn (Blueprint $table) => $table->decimal('discount_value', 12, 2)->default(0)->change());
        }
    }
};
