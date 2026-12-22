<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement("
            CREATE VIEW sales_item_summary_view AS
            SELECT
                invoice_items.product_id as id,
                invoice_items.product_name,
                invoice_items.product_sku,
                invoice_items.product_barcode,
                MAX(invoices.created_at) as created_at,
                MAX(main_categories.name) as category,
                SUM(invoice_items.quantity) as total_quantity,
                SUM(invoice_items.line_total - invoice_items.vat_amount + invoice_items.discount_amount) as total_sales,
                SUM(invoice_items.discount_amount) as total_discount,
                SUM(invoice_items.vat_amount) as total_vat,
                SUM(invoice_items.line_total) as net_total
            FROM invoice_items
            JOIN invoices ON invoice_items.invoice_id = invoices.id
            LEFT JOIN products ON invoice_items.product_id = products.id
            LEFT JOIN main_categories ON products.main_category_id = main_categories.id
            WHERE invoices.deleted_at IS NULL
            GROUP BY invoice_items.product_id, invoice_items.product_name, invoice_items.product_sku, invoice_items.product_barcode
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("DROP VIEW IF EXISTS sales_item_summary_view");
    }
};
