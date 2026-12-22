<?php

use App\Models\Lookups\GrnStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * One supplier per product.
 *
 * A product is bought from at most one supplier (products.supplier_id, which
 * may stay empty: not every business records suppliers). The same goods from
 * two suppliers are two products. The product's supplier prices are one row
 * in product_suppliers, for that supplier.
 *
 * The supplier each product gets:
 *
 *  1. VISVAM TRADERS (the products loaded from database/data/visvam-traders/): the
 *     supplier its source row names (visvams_import_rows), always.
 *  2. Otherwise the one supplier with prices on it. A product priced for
 *     several gets the one it was last received from on a confirmed GRN, else
 *     the one priced first; the prices of the others are dropped and listed in
 *     the log so the product can be split by hand.
 *  3. Otherwise the one supplier that picked it on its own under the old
 *     "What this supplier handles".
 *
 * "What this supplier handles" (departments, main categories, sub categories
 * and single products picked on the supplier) is replaced by the product's own
 * supplier, so its four tables are dropped.
 */
return new class extends Migration
{
    private const HANDLED_TABLES = [
        'supplier_products' => ['product_id', 'products'],
        'supplier_sub_categories' => ['sub_category_id', 'sub_categories'],
        'supplier_main_categories' => ['main_category_id', 'main_categories'],
        'supplier_departments' => ['department_id', 'departments'],
    ];

    public function up(): void
    {
        $this->addSupplierColumn();

        $visvams = $this->fromVisvamsImport();
        [$priced, $several] = $this->fromSupplierPrices();
        $picked = $this->fromHandledProducts();
        $dropped = $this->dropOtherSuppliersPrices();

        if (! $this->hasIndex('product_suppliers', 'product_suppliers_product_unique')) {
            Schema::table('product_suppliers', fn (Blueprint $table) => $table->unique('product_id', 'product_suppliers_product_unique'));
        }

        foreach (array_keys(self::HANDLED_TABLES) as $table) {
            Schema::dropIfExists($table);
        }

        $summary = [
            'from_visvams_import' => $visvams,
            'from_supplier_prices' => $priced,
            'from_handled_products' => $picked,
            'had_several_suppliers' => count($several),
            'other_supplier_prices_dropped' => $dropped,
        ];
        Log::info('One supplier per product', $summary);

        if ($several !== []) {
            Log::warning('Products that had prices from several suppliers now have one. Enter each other supplier\'s goods as a product of their own.', [
                'products' => $several,
            ]);
            if (app()->runningInConsole()) {
                fwrite(STDERR, count($several)." product(s) had prices from several suppliers and now keep one (see the log for the list). Enter each other supplier's goods as a product of their own.\n");
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::HANDLED_TABLES) as $name => [$column, $references]) {
            if (Schema::hasTable($name)) {
                continue;
            }

            Schema::create($name, function (Blueprint $table) use ($column, $references): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
                $table->foreignId($column)->constrained($references)->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['supplier_id', $column]);
                $table->index([$column, 'supplier_id']);
            });
        }

        if ($this->hasIndex('product_suppliers', 'product_suppliers_product_unique')) {
            Schema::table('product_suppliers', fn (Blueprint $table) => $table->dropUnique('product_suppliers_product_unique'));
        }

        if (! Schema::hasColumn('products', 'supplier_id')) {
            return;
        }

        // Dropping it rebuilds the table on SQLite; let the reporting views be.
        $sqlite = DB::getDriverName() === 'sqlite';
        if ($sqlite) {
            DB::statement('DROP INDEX IF EXISTS products_supplier_id_index');
            DB::statement('PRAGMA legacy_alter_table=ON');
        }

        try {
            Schema::table('products', fn (Blueprint $table) => $sqlite
                ? $table->dropColumn('supplier_id')
                : $table->dropConstrainedForeignId('supplier_id'));
        } finally {
            if ($sqlite) {
                DB::statement('PRAGMA legacy_alter_table=OFF');
            }
        }
    }

    private function addSupplierColumn(): void
    {
        if (Schema::hasColumn('products', 'supplier_id')) {
            return;
        }

        // Laravel adds a foreign key to a SQLite table by rebuilding it, which
        // SQLite refuses for a table a reporting view reads. SQLite can add the
        // column and its key together, without rebuilding.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE products ADD COLUMN supplier_id INTEGER REFERENCES suppliers(id) ON DELETE SET NULL');
            DB::statement('CREATE INDEX products_supplier_id_index ON products (supplier_id)');

            return;
        }

        Schema::table('products', function (Blueprint $table): void {
            $table->foreignId('supplier_id')->nullable()->after('sub_category_id')->constrained('suppliers')->nullOnDelete();
        });
    }

    /** VISVAM: the supplier each item's source row names; a later import wins. */
    private function fromVisvamsImport(): int
    {
        if (! Schema::hasTable('visvams_import_rows')) {
            return 0;
        }

        $assigned = [];
        DB::table('visvams_import_rows')
            ->join('products', 'products.id', '=', 'visvams_import_rows.product_id')
            ->join('suppliers', 'suppliers.id', '=', 'visvams_import_rows.supplier_id')
            ->whereColumn('products.tenant_id', 'visvams_import_rows.tenant_id')
            ->whereColumn('suppliers.tenant_id', 'visvams_import_rows.tenant_id')
            ->orderBy('visvams_import_rows.id')
            ->select(['visvams_import_rows.id', 'visvams_import_rows.product_id', 'visvams_import_rows.supplier_id'])
            ->chunkById(5000, function ($rows) use (&$assigned): void {
                foreach ($rows as $row) {
                    $assigned[(int) $row->product_id] = (int) $row->supplier_id;
                }
            }, 'visvams_import_rows.id', 'id');

        $this->assign($assigned);

        return count($assigned);
    }

    /**
     * Products with prices from live suppliers of their own workspace.
     *
     * @return array{0: int, 1: array<int, array{product_id: int, sku: string|null, kept: int, dropped: array<int, int>}>}
     */
    private function fromSupplierPrices(): array
    {
        $candidates = [];
        DB::table('product_suppliers')
            ->join('products', 'products.id', '=', 'product_suppliers.product_id')
            ->join('suppliers', 'suppliers.id', '=', 'product_suppliers.supplier_id')
            ->whereNull('products.supplier_id')
            ->whereNull('suppliers.deleted_at')
            ->whereColumn('suppliers.tenant_id', 'products.tenant_id')
            ->orderBy('product_suppliers.id')
            ->select(['product_suppliers.id', 'product_suppliers.product_id', 'product_suppliers.supplier_id'])
            ->chunkById(5000, function ($rows) use (&$candidates): void {
                foreach ($rows as $row) {
                    $candidates[(int) $row->product_id][] = (int) $row->supplier_id;
                }
            }, 'product_suppliers.id', 'id');

        $several = array_filter($candidates, fn (array $suppliers): bool => count(array_unique($suppliers)) > 1);
        $lastReceived = $this->lastReceivedFrom(array_keys($several));
        $skus = $several === [] ? [] : DB::table('products')->whereIn('id', array_keys($several))->pluck('sku', 'id')->all();

        $assigned = [];
        $report = [];
        foreach ($candidates as $productId => $suppliers) {
            $suppliers = array_values(array_unique($suppliers));
            $received = $lastReceived[$productId] ?? null;
            // Priced first = lowest row id = first in the list.
            $chosen = $received !== null && in_array($received, $suppliers, true) ? $received : $suppliers[0];
            $assigned[$productId] = $chosen;

            if (count($suppliers) > 1) {
                $report[] = [
                    'product_id' => $productId,
                    'sku' => $skus[$productId] ?? null,
                    'kept' => $chosen,
                    'dropped' => array_values(array_diff($suppliers, [$chosen])),
                ];
            }
        }

        $this->assign($assigned);

        return [count($assigned), $report];
    }

    /**
     * The supplier each product was last received from on a confirmed GRN.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, int>
     */
    private function lastReceivedFrom(array $productIds): array
    {
        $last = [];
        foreach (array_chunk($productIds, 500) as $chunk) {
            $rows = DB::table('grn_items')
                ->join('grns', 'grns.id', '=', 'grn_items.grn_id')
                ->whereIn('grn_items.product_id', $chunk)
                ->where('grns.grn_status_id', GrnStatus::CONFIRMED)
                ->whereNotNull('grns.supplier_id')
                ->orderByDesc('grn_items.id')
                ->get(['grn_items.product_id', 'grns.supplier_id']);

            foreach ($rows as $row) {
                $last[(int) $row->product_id] ??= (int) $row->supplier_id;
            }
        }

        return $last;
    }

    /** The one live supplier that picked a still-unassigned product on its own. */
    private function fromHandledProducts(): int
    {
        if (! Schema::hasTable('supplier_products')) {
            return 0;
        }

        $assigned = DB::table('supplier_products')
            ->join('products', 'products.id', '=', 'supplier_products.product_id')
            ->join('suppliers', 'suppliers.id', '=', 'supplier_products.supplier_id')
            ->whereNull('products.supplier_id')
            ->whereNull('suppliers.deleted_at')
            ->whereColumn('suppliers.tenant_id', 'products.tenant_id')
            ->groupBy('supplier_products.product_id')
            ->havingRaw('COUNT(DISTINCT supplier_products.supplier_id) = 1')
            ->selectRaw('supplier_products.product_id, MIN(supplier_products.supplier_id) AS supplier_id')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->product_id => (int) $row->supplier_id])
            ->all();

        $this->assign($assigned);

        return count($assigned);
    }

    /** Supplier prices that are not for the product's own supplier go. */
    private function dropOtherSuppliersPrices(): int
    {
        return DB::table('product_suppliers')
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                ->from('products')
                ->whereColumn('products.id', 'product_suppliers.product_id')
                ->whereColumn('products.supplier_id', 'product_suppliers.supplier_id'))
            ->delete();
    }

    /** @param  array<int, int>  $supplierByProduct */
    private function assign(array $supplierByProduct): void
    {
        $bySupplier = [];
        foreach ($supplierByProduct as $productId => $supplierId) {
            $bySupplier[$supplierId][] = $productId;
        }

        foreach ($bySupplier as $supplierId => $productIds) {
            foreach (array_chunk($productIds, 1000) as $chunk) {
                DB::table('products')->whereIn('id', $chunk)->update(['supplier_id' => $supplierId]);
            }
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index): bool => $index['name'] === $name);
    }
};
