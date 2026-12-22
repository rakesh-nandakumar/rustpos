<?php

use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Department;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Services\CurrentContext;
use App\Services\GrnService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * 2026_12_06_000001: each product gets its one supplier from what the old
 * many-suppliers data says, and the other suppliers' prices go.
 */
beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
    $this->migration = require database_path('migrations/2026_12_06_000001_one_supplier_per_product.php');
});

it('gives each product its one supplier and drops the other suppliers\' prices', function (): void {
    $tenant = currentTestTenant()->id;
    $active = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
    [$alpha, $beta, $gamma, $gone] = array_map(fn (string $name): Supplier => Supplier::create(['name' => $name, 'status_id' => $active]),
        ['Alpha', 'Beta', 'Gamma', 'Gone']);
    $department = Department::create(['name' => 'Migrated', 'is_active' => true]);
    $category = MainCategory::create(['name' => 'Migrated', 'sort_code' => 'MIG', 'department_id' => $department->id, 'is_active' => true]);
    $make = fn (string $sku): Product => Product::create(['name' => $sku, 'sku' => $sku, 'department_id' => $department->id,
        'main_category_id' => $category->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_active' => true]);
    $single = $make('SINGLE');
    $lastFromBeta = $make('LAST-BETA');
    $firstPriced = $make('FIRST-PRICED');
    $picked = $make('PICKED');
    $pickedByTwo = $make('PICKED-TWO');
    $deletedOnly = $make('DELETED-ONLY');
    $visvams = $make('VISVAM');
    $untouched = $make('NONE');

    // Received from Alpha, then from Beta (confirmed); a later Alpha draft does not count.
    $grns = app(GrnService::class);
    $line = fn (): array => [['product_id' => $lastFromBeta->id, 'quantity' => 1, 'unit_cost' => 10, 'sale_price' => 20]];
    $grns->confirm($grns->create(['branch_id' => $this->branch->id, 'supplier_id' => $alpha->id], $line()), auth()->id());
    $grns->confirm($grns->create(['branch_id' => $this->branch->id, 'supplier_id' => $beta->id], $line()), auth()->id());
    $grns->create(['branch_id' => $this->branch->id, 'supplier_id' => $alpha->id], $line());

    // Back to how it was: no products.supplier_id, several prices a product.
    $this->migration->down();
    expect(Schema::hasColumn('products', 'supplier_id'))->toBeFalse()
        ->and(Schema::hasTable('supplier_products'))->toBeTrue();

    $now = now();
    $price = fn (Product $product, Supplier $supplier, float $sale) => DB::table('product_suppliers')->insert(['tenant_id' => $tenant,
        'product_id' => $product->id, 'supplier_id' => $supplier->id, 'sale_price' => $sale, 'max_discount' => 0,
        'created_at' => $now, 'updated_at' => $now]);
    $price($single, $alpha, 100);
    $price($lastFromBeta, $alpha, 101);
    $price($lastFromBeta, $beta, 102);
    $price($firstPriced, $beta, 103);
    $price($firstPriced, $alpha, 104);
    $price($deletedOnly, $gone, 105);
    $price($visvams, $alpha, 106);
    $pick = fn (Product $product, Supplier $supplier) => DB::table('supplier_products')->insert(['tenant_id' => $tenant,
        'supplier_id' => $supplier->id, 'product_id' => $product->id, 'created_at' => $now, 'updated_at' => $now]);
    $pick($picked, $gamma);
    $pick($pickedByTwo, $alpha);
    $pick($pickedByTwo, $beta);
    $pick($single, $beta); // Its price wins over a pick.
    DB::table('supplier_departments')->insert(['tenant_id' => $tenant, 'supplier_id' => $alpha->id, 'department_id' => $department->id,
        'created_at' => $now, 'updated_at' => $now]);
    $run = DB::table('visvams_imports')->insertGetId(['tenant_id' => $tenant, 'import_key' => 'test', 'source_fingerprints' => '{}',
        'source_reports' => '{}', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('visvams_import_rows')->insert(['tenant_id' => $tenant, 'import_id' => $run, 'product_id' => $visvams->id,
        'supplier_id' => $gamma->id, 'source_file' => 'Stock.json', 'source_row' => 1, 'original_data' => '{}',
        'review_flags' => '[]', 'needs_review' => false]);
    $gone->delete();

    Log::spy();
    $this->migration->up();

    $supplierOf = fn (Product $product): ?int => DB::table('products')->where('id', $product->id)->value('supplier_id');
    expect($supplierOf($single))->toBe($alpha->id)
        ->and($supplierOf($lastFromBeta))->toBe($beta->id)
        ->and($supplierOf($firstPriced))->toBe($beta->id)
        ->and($supplierOf($picked))->toBe($gamma->id)
        ->and($supplierOf($pickedByTwo))->toBeNull()
        ->and($supplierOf($deletedOnly))->toBeNull()
        ->and($supplierOf($visvams))->toBe($gamma->id)
        ->and($supplierOf($untouched))->toBeNull();

    // One price row a product, for its own supplier.
    expect(DB::table('product_suppliers')->orderBy('product_id')->pluck('sale_price', 'product_id')->map(fn ($v): float => (float) $v)->all())
        ->toBe([$single->id => 100.0, $lastFromBeta->id => 102.0, $firstPriced->id => 103.0])
        ->and(fn () => $price($single, $beta, 1))->toThrow(QueryException::class);

    foreach (['supplier_products', 'supplier_sub_categories', 'supplier_main_categories', 'supplier_departments'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => collect($context['products'])
        ->pluck('product_id')->sort()->values()->all() === collect([$lastFromBeta->id, $firstPriced->id])->sort()->values()->all());
    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => $message === 'One supplier per product'
        && $context['from_visvams_import'] === 1 && $context['from_supplier_prices'] === 3 && $context['from_handled_products'] === 1
        && $context['had_several_suppliers'] === 2 && $context['other_supplier_prices_dropped'] === 4);
});

it('runs again without changing anything', function (): void {
    expect(Schema::hasColumn('products', 'supplier_id'))->toBeTrue();
    $this->migration->up();
    expect(Schema::hasColumn('products', 'supplier_id'))->toBeTrue()
        ->and(Schema::hasTable('supplier_products'))->toBeFalse();
});
