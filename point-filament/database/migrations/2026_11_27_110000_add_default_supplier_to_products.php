<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The supplier a product is usually bought from. Its Supplier Price and Selling
 * Price are kept on the product (product_suppliers) and fill in a GRN line from
 * that supplier. The product form no longer offers a price list per supplier.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'default_supplier_id')) {
            // Laravel adds a foreign key to a SQLite table by rebuilding it,
            // which SQLite refuses for a table a reporting view reads. SQLite
            // can add the column and its key together, without rebuilding.
            if (DB::getDriverName() === 'sqlite') {
                DB::statement('ALTER TABLE products ADD COLUMN default_supplier_id INTEGER REFERENCES suppliers(id) ON DELETE SET NULL');
            } else {
                Schema::table('products', function (Blueprint $table): void {
                    $table->foreignId('default_supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
                });
            }
        }

        // A product priced for exactly one supplier on the old list gets that
        // supplier as its default, so its GRNs keep filling in. A product
        // priced for several is left for someone to choose: nothing here can
        // tell which of them it is usually bought from.
        DB::table('product_suppliers')
            ->where(fn ($query) => $query->whereNotNull('supplier_price')->orWhereNotNull('sale_price'))
            ->groupBy('product_id')
            ->havingRaw('COUNT(*) = 1')
            ->selectRaw('product_id, MIN(supplier_id) AS supplier_id')
            ->get()
            ->each(fn (object $row) => DB::table('products')
                ->where('id', $row->product_id)
                ->whereNull('default_supplier_id')
                ->update(['default_supplier_id' => $row->supplier_id]));
    }

    public function down(): void
    {
        if (! Schema::hasColumn('products', 'default_supplier_id')) {
            return;
        }

        // Dropping it rebuilds the table on SQLite too; let the view be.
        $sqlite = DB::getDriverName() === 'sqlite';
        if ($sqlite) {
            DB::statement('PRAGMA legacy_alter_table=ON');
        }

        try {
            Schema::table('products', fn (Blueprint $table) => $sqlite
                ? $table->dropColumn('default_supplier_id')
                : $table->dropConstrainedForeignId('default_supplier_id'));
        } finally {
            if ($sqlite) {
                DB::statement('PRAGMA legacy_alter_table=OFF');
            }
        }
    }
};
