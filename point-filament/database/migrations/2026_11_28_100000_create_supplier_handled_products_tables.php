<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What each supplier handles: the departments, main categories, sub categories
 * and single products picked on the supplier (Master Data → Suppliers), read
 * by the supplier prices on a product so only the suppliers that handle it are
 * offered.
 *
 * Replaced by one supplier per product (2026_12_06_000001), which reads what
 * was picked here and then drops these tables. The links from supplier prices
 * that this migration used to add are read from product_suppliers there
 * instead, so this migration now only creates the tables.
 *
 * Filled straight away from what is already known, for every workspace:
 *
 *  - the one department / main category / sub category a supplier could be
 *    given before (suppliers.department_id, main_category_id, sub_category_id —
 *    kept, but no longer read);
 *  - every supplier price on a product: that supplier handles that product.
 *    For VISVAM (tenants 13 and 14) that is the supplier each item came with
 *    in the 2026-11-27 data set.
 */
return new class extends Migration
{
    private const TABLES = [
        'supplier_departments' => ['department_id', 'departments'],
        'supplier_main_categories' => ['main_category_id', 'main_categories'],
        'supplier_sub_categories' => ['sub_category_id', 'sub_categories'],
        'supplier_products' => ['product_id', 'products'],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name => [$column, $references]) {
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

        $this->carryOverSingleCategories();
    }

    public function down(): void
    {
        foreach (array_reverse(array_keys(self::TABLES)) as $name) {
            Schema::dropIfExists($name);
        }
    }

    /** A supplier's one department, main and sub category become its first picks. */
    private function carryOverSingleCategories(): void
    {
        if (! Schema::hasColumn('suppliers', 'department_id')) {
            return;
        }

        $now = now();
        $columns = [
            'supplier_departments' => ['department_id', 'departments'],
            'supplier_main_categories' => ['main_category_id', 'main_categories'],
            'supplier_sub_categories' => ['sub_category_id', 'sub_categories'],
        ];

        foreach ($columns as $table => [$column, $categories]) {
            if (! Schema::hasColumn('suppliers', $column)) {
                continue;
            }

            DB::table('suppliers')
                ->join($categories, "{$categories}.id", '=', "suppliers.{$column}")
                // A category of another workspace is never carried over.
                ->whereColumn("{$categories}.tenant_id", 'suppliers.tenant_id')
                ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from($table)
                    ->whereColumn("{$table}.supplier_id", 'suppliers.id')
                    ->whereColumn("{$table}.{$column}", "suppliers.{$column}"))
                ->orderBy('suppliers.id')
                ->get(['suppliers.id', 'suppliers.tenant_id', "suppliers.{$column}"])
                ->chunk(500)
                ->each(fn ($rows) => DB::table($table)->insert($rows->map(fn (object $row): array => [
                    'tenant_id' => $row->tenant_id,
                    'supplier_id' => $row->id,
                    $column => $row->{$column},
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all()));
        }
    }
};
