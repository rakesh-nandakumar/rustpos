<?php

use App\Services\SalesOrderCatalog;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;

/**
 * CRITICAL 1: batch tracking OFF must bypass lot selection in the sales-order
 * picker exactly as it already does in the POS terminal — batches become an
 * internal receiving detail, priced from the latest GRN/batch, sold against
 * the branch's combined stock.
 */
beforeEach(function (): void {
    (new LookupSeeder)->run();
});

function gridBranch(): Branch
{
    return Branch::create(['name' => 'Grid Branch', 'is_active' => true]);
}

function gridProduct(bool $batchTracked): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'GRD'], ['name' => 'GRD', 'is_active' => true]);

    return Product::create([
        'name' => 'Grid Item '.uniqid(),
        'sku' => 'GRD-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'is_batch_tracked' => $batchTracked,
        'is_active' => true,
    ]);
}

function gridReceive(Product $product, Branch $branch, float $qty, float $price): StockBatch
{
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: $qty, unitCost: $price * 0.6,
    );

    return StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'GRD-B-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $price,
        'batch_cost' => $price * 0.6,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

/**
 * @return array<string, mixed>
 */
function gridPayloadFor(int $branchId): array
{
    // The payload moved out of the form field and into a service when the grid
    // stopped rendering its catalog and started fetching it — same shape, same
    // rules, now reachable without reflection.
    return collect(app(SalesOrderCatalog::class)->forBranch($branchId))->keyBy('id')->all();
}

it('flags each product with its batch-tracking mode and skips the lot picker for products with it off', function (): void {
    $branch = gridBranch();

    $tracked = gridProduct(batchTracked: true);
    gridReceive($tracked, $branch, 10, 100);
    gridReceive($tracked, $branch, 5, 120);

    $untracked = gridProduct(batchTracked: false);
    gridReceive($untracked, $branch, 20, 50);

    $payload = gridPayloadFor($branch->id);

    expect($payload[$tracked->id]['is_batch_tracked'])->toBeTrue()
        ->and($payload[$tracked->id]['lots'])->toHaveCount(2)
        // Batch tracking ON keeps the price RANGE across every receipt.
        ->and($payload[$tracked->id]['price_min'])->toBe(100.0)
        ->and($payload[$tracked->id]['price_max'])->toBe(120.0);

    expect($payload[$untracked->id]['is_batch_tracked'])->toBeFalse()
        // A single price, not a range — the client never shows "Rs 40 – Rs 50"
        // for a unified pool.
        ->and($payload[$untracked->id]['price_min'])->toBe(50.0)
        ->and($payload[$untracked->id]['price_max'])->toBe(50.0);
});

it('prices a non-tracked product from its latest receipt, newest lot first', function (): void {
    $branch = gridBranch();
    $product = gridProduct(batchTracked: false);

    // Two receipts on a non-batch product is legacy/edge-case data — the
    // ordinary path (upsertUnifiedFromGrn) keeps a single running lot — but
    // the grid must still price from the newest one if it ever happens.
    $older = gridReceive($product, $branch, 10, 40);
    $older->forceFill(['created_at' => now()->subHour()])->saveQuietly();
    $latest = gridReceive($product, $branch, 5, 55);

    $payload = gridPayloadFor($branch->id);
    $lots = $payload[$product->id]['lots'];

    expect($lots[0]['id'])->toBe($latest->id)
        ->and($lots[0]['price'])->toBe(55.0)
        ->and($payload[$product->id]['price_min'])->toBe(55.0);
});

it('shows the branch combined stock, not a single lot balance, for a non-tracked product', function (): void {
    $branch = gridBranch();
    $product = gridProduct(batchTracked: false);

    gridReceive($product, $branch, 10, 40);
    gridReceive($product, $branch, 8, 40);

    $payload = gridPayloadFor($branch->id);

    // branch_stock is the combined balance regardless of tracking mode —
    // Product::withStockFor() sums it per branch, not per lot.
    expect($payload[$product->id]['quantity'])->toBe(18.0);
});
