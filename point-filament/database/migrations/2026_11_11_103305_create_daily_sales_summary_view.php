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
            CREATE VIEW daily_sales_summary AS
            SELECT 
                DATE(created_at) as id,
                DATE(created_at) as date,
                SUM(net_total) as total_sales,
                SUM(discount) as total_discount,
                SUM(vat_total) as total_vat,
                COUNT(*) as invoice_count,
                SUM(paid_amount) as total_paid,
                SUM(balance) as total_due,
                tenant_id
            FROM invoices
            WHERE deleted_at IS NULL
            GROUP BY DATE(created_at), tenant_id
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("DROP VIEW IF EXISTS daily_sales_summary");
    }
};
