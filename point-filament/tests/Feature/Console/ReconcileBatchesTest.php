<?php

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;

/**
 * The reconciliation sweep behind `batches:reconcile` (the counterpart of the
 * opening-lots backfill for post-migration drift): the lot ledger is the
 * physical truth, branch_stock is the derived counter. Covers the clean
 * agreement case, report-only drift, the --fix correction, and unpriced
 * opening lots for orphan stock with no lot on file.
 */
beforeEach(function (): void {
    (new LookupSeeder)->run();
});

function reconcileProduct(): Product
{
    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);

    return Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-'.uniqid(), 'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 100,
    ]);
}

function reconcileLot(Branch $branch, Product $product, float $available): StockBatch
{
    return StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-REC-'.uniqid(),
        'received_quantity' => $available, 'available_quantity' => $available,
        'sale_price' => 100, 'batch_cost' => 60,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

it('succeeds silently when the lot ledger and branch_stock agree', function (): void {
    $branch = testBranch();
    $product = reconcileProduct();
    reconcileLot($branch, $product, 10.0);
    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 10]);

    $this->artisan('batches:reconcile')
        ->assertSuccessful()
        ->expectsOutputToContain('in agreement');
});

it('reports drift without touching anything unless --fix is given', function (): void {
    $branch = testBranch();
    $product = reconcileProduct();
    reconcileLot($branch, $product, 10.0);
    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 7.5]);

    $this->artisan('batches:reconcile')
        ->assertExitCode(1)
        ->expectsOutputToContain('Drift');

    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(7.5);

    $this->artisan('batches:reconcile --fix')
        ->assertSuccessful()
        ->expectsOutputToContain('Corrected 1 drifted pair(s).');

    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(10.0);
});

it('opens an unpriced lot for stock on the books with no lot on file', function (): void {
    $branch = testBranch();
    $product = reconcileProduct();
    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 5]);

    $this->artisan('batches:reconcile --fix')->assertSuccessful();

    $lot = StockBatch::where('product_id', $product->id)->firstOrFail();
    expect((float) $lot->available_quantity)->toBe(5.0);
    // Deliberately unpriced: per the lot-pricing contract, a consignment
    // with no price on file cannot be sold until a receipt prices it.
    expect($lot->sale_price)->toBeNull();
    expect($lot->status->code)->toBe(Status::BATCH_ACTIVE);
    expect($lot->notes)->toContain('batches:reconcile');
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(5.0);
});

it('runs the sweep per tenant so fixed rows land in their own tenant', function (): void {
    $tenant = currentTestTenant();
    $branch = testBranch();
    $product = reconcileProduct();
    reconcileLot($branch, $product, 10.0);
    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 6.0]);

    $this->artisan('batches:reconcile --fix')->assertSuccessful();

    expect(app(CurrentContext::class)->runForTenant($tenant, fn () => (float) BranchStock::where('product_id', $product->id)->value('quantity')))->toBe(10.0);
});
