<?php

use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\Grn;
use App\Models\Inventory\GrnItem;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\GrnStatus;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\StockMovement;
use App\Services\Ai\OrderRecommendationEngine;
use App\Services\PurchaseOrderService;
use Database\Seeders\LookupSeeder;
use Illuminate\Support\Carbon;

/**
 * Direct, fine-grained fixtures (raw StockMovement/BranchStock/StockBatch
 * rows, precise created_at timestamps) rather than going through the POS —
 * the engine's maths need exact control over "how many days ago" a sale
 * happened, which a real checkout flow doesn't expose.
 */
beforeEach(function (): void {
    (new LookupSeeder)->run();
});

function aiEngine(): OrderRecommendationEngine
{
    return app(OrderRecommendationEngine::class);
}

function aiProduct(array $overrides = []): Product
{
    $main = MainCategory::firstOrCreate(['name' => 'Groceries'], ['sort_code' => 'GRO', 'is_active' => true]);

    return Product::create(array_merge([
        'name' => 'Rice 5kg',
        'sku' => 'GRO-RICE-5KG',
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 1200,
        'is_active' => true,
    ], $overrides));
}

/** A `sale` movement `$unitsSold` units, `$daysAgo` days before now. */
function aiSaleMovement(int $branchId, int $productId, float $unitsSold, int $daysAgo): StockMovement
{
    return StockMovement::create([
        'branch_id' => $branchId,
        'product_id' => $productId,
        'movement_type_id' => MovementType::idOf(MovementType::SALE),
        'quantity_before' => 0,
        'quantity_change' => -$unitsSold,
        'quantity_after' => -$unitsSold,
        'created_at' => now()->subDays($daysAgo),
    ]);
}

function aiSetStock(int $branchId, int $productId, float $quantity): void
{
    BranchStock::create(['branch_id' => $branchId, 'product_id' => $productId, 'quantity' => $quantity]);
}

it('recommends a quantity sized to cover lead time, order cover and safety stock from sales velocity', function (): void {
    $branch = testBranch();
    $product = aiProduct();
    $supplier = Supplier::create(['name' => 'Acme Foods', 'credit_limit' => 0, 'lead_time_days' => 7, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);

    // A steady 10/day for the last 30 days — the oldest of these (day 30)
    // is also what sets first_seen_at, so the 7/30/90-day windows land
    // exactly on 7, 30 and 30 (capped) without any divisor distortion.
    for ($i = 1; $i <= 30; $i++) {
        aiSaleMovement($branch->id, $product->id, 10, $i);
    }
    aiSetStock($branch->id, $product->id, 20);

    // Give the supplier purchase history with this product so it's a candidate.
    confirmedGrnFor($supplier, $branch, $product, 50);

    $result = aiEngine()->recommend([
        'branch_id' => $branch->id,
        'supplier_id' => $supplier->id,
        'mode' => OrderRecommendationEngine::MODE_AI,
        'fresh' => true,
    ]);

    $row = collect($result['recommendations'])->firstWhere('product_id', $product->id);
    expect($row)->not->toBeNull();

    // velocity ≈ 10/day; target = 10 * (7 lead + 14 cover + 3 safety) = 240;
    // available = 20 on hand; recommended = 240 - 20 = 220.
    expect($row['velocity_per_day'])->toBeGreaterThan(9.0)->toBeLessThan(11.0);
    expect($row['recommended_quantity'])->toBe(220.0);
    expect($row['lead_time_days'])->toBe(7);
    expect(implode(' ', $row['reasons']))->toContain('Sells ~');
});

it('always includes a product below its reorder level in AI mode, even with zero sales history', function (): void {
    $branch = testBranch();
    $product = aiProduct(['reorder_level' => 25, 'sku' => 'GRO-NOHISTORY']);
    aiSetStock($branch->id, $product->id, 5);

    $result = aiEngine()->recommend([
        'branch_id' => $branch->id,
        'mode' => OrderRecommendationEngine::MODE_AI,
        'fresh' => true,
    ]);

    $row = collect($result['recommendations'])->firstWhere('product_id', $product->id);
    expect($row)->not->toBeNull();
    expect($row['signal'])->toBe(\App\Services\Ai\RecommendationExplainer::SIGNAL_BELOW_REORDER_LEVEL);
    expect($row['below_reorder_level'])->toBeTrue();
    // No velocity signal at all: the zero-velocity reorder floor is
    // 2 × reorder_level = 50, minus 5 on hand = 45.
    expect($row['recommended_quantity'])->toBe(45.0);
});

it('below-reorder-level mode returns only products at or below their own reorder level', function (): void {
    $branch = testBranch();
    $low = aiProduct(['reorder_level' => 20, 'sku' => 'GRO-LOW']);
    $healthy = aiProduct(['reorder_level' => 5, 'sku' => 'GRO-HEALTHY']);
    $unset = aiProduct(['sku' => 'GRO-UNSET']); // no reorder_level at all

    aiSetStock($branch->id, $low->id, 3);
    aiSetStock($branch->id, $healthy->id, 50);
    aiSetStock($branch->id, $unset->id, 0);

    $result = aiEngine()->recommend([
        'branch_id' => $branch->id,
        'mode' => OrderRecommendationEngine::MODE_REORDER_LEVEL,
        'fresh' => true,
    ]);

    $ids = collect($result['recommendations'])->pluck('product_id');
    expect($ids)->toContain($low->id);
    expect($ids)->not->toContain($healthy->id);
    expect($ids)->not->toContain($unset->id);
});

it('uses the product\'s fixed reorder quantity directly in below-reorder-level mode', function (): void {
    $branch = testBranch();
    $product = aiProduct(['reorder_level' => 20, 'reorder_quantity' => 48]);
    aiSetStock($branch->id, $product->id, 3);

    $result = aiEngine()->recommend([
        'branch_id' => $branch->id,
        'mode' => OrderRecommendationEngine::MODE_REORDER_LEVEL,
        'fresh' => true,
    ]);

    $row = collect($result['recommendations'])->firstWhere('product_id', $product->id);
    expect($row['recommended_quantity'])->toBe(48.0);
});

it('deducts quantity already incoming on an open purchase order', function (): void {
    $branch = testBranch();
    $product = aiProduct(['reorder_level' => 30]);
    $supplier = Supplier::create(['name' => 'Acme Foods', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    aiSetStock($branch->id, $product->id, 5);

    $po = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => $supplier->id, 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 40]],
    );
    app(PurchaseOrderService::class)->confirm($po, userWithPermissions()->id);

    $result = aiEngine()->recommend([
        'branch_id' => $branch->id,
        'mode' => OrderRecommendationEngine::MODE_REORDER_LEVEL,
        'fresh' => true,
    ]);

    $row = collect($result['recommendations'])->firstWhere('product_id', $product->id);
    // on_hand(5) + incoming(40) = 45 > reorder_level(30): no longer a candidate at all.
    expect($row)->toBeNull();
});

it('excludes lots expiring before they would be sold from available stock', function (): void {
    $branch = testBranch();
    $product = aiProduct(['reorder_level' => 100, 'is_batch_tracked' => true, 'is_expiry_tracked' => true]);
    aiSetStock($branch->id, $product->id, 50);

    $activeStatus = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE);
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-TEST-1',
        'expiry_date' => now()->addDays(3)->toDateString(),
        'received_quantity' => 30,
        'available_quantity' => 30,
        'batch_cost' => 10,
        'sale_price' => 15,
        'status_id' => $activeStatus,
    ]);

    $result = aiEngine()->recommend([
        'branch_id' => $branch->id,
        'mode' => OrderRecommendationEngine::MODE_REORDER_LEVEL,
        'fresh' => true,
    ]);

    $row = collect($result['recommendations'])->firstWhere('product_id', $product->id);
    expect($row)->not->toBeNull();
    expect($row['expiring'])->toBe(30.0);
    expect(implode(' ', $row['reasons']))->toContain('expire before they would sell');
});

it('flags a product with no sales in a long time as slow-moving and recommends zero', function (): void {
    $branch = testBranch();
    $product = aiProduct(['sku' => 'GRO-SLOW']);
    aiSaleMovement($branch->id, $product->id, 5, 200);
    aiSetStock($branch->id, $product->id, 10);

    $result = aiEngine()->recommend([
        'branch_id' => $branch->id,
        'mode' => OrderRecommendationEngine::MODE_AI,
        'include_zero' => true,
        'fresh' => true,
    ]);

    $row = collect($result['recommendations'])->firstWhere('product_id', $product->id);
    expect($row)->not->toBeNull();
    expect($row['signal'])->toBe(\App\Services\Ai\RecommendationExplainer::SIGNAL_SLOW_MOVING);
    expect($row['recommended_quantity'])->toBe(0.0);

    // Hidden by default (include_zero not set) since there's nothing to act on.
    $default = aiEngine()->recommend([
        'branch_id' => $branch->id,
        'mode' => OrderRecommendationEngine::MODE_AI,
        'fresh' => true,
    ]);
    expect(collect($default['recommendations'])->pluck('product_id'))->not->toContain($product->id);
});

it('rounds a whole-unit product up but keeps decimals for a fractional unit', function (): void {
    $branch = testBranch();
    $eachUnit = UnitOfMeasure::where('is_fractional', false)->first() ?? UnitOfMeasure::first();
    $kgUnit = UnitOfMeasure::firstOrCreate(['code' => 'KG_AI_TEST'], ['name' => 'Kilogram (AI test)', 'is_fractional' => true, 'is_active' => true]);

    $piece = aiProduct(['sku' => 'GRO-PIECE', 'base_unit_id' => $eachUnit->id, 'reorder_level' => 100]);
    $bulk = aiProduct(['sku' => 'GRO-BULK', 'base_unit_id' => $kgUnit->id, 'reorder_level' => 100]);

    aiSetStock($branch->id, $piece->id, 3.4);
    aiSetStock($branch->id, $bulk->id, 3.4);

    $result = aiEngine()->recommend([
        'branch_id' => $branch->id,
        'mode' => OrderRecommendationEngine::MODE_REORDER_LEVEL,
        'fresh' => true,
    ]);

    $pieceRow = collect($result['recommendations'])->firstWhere('product_id', $piece->id);
    $bulkRow = collect($result['recommendations'])->firstWhere('product_id', $bulk->id);

    // Zero-velocity floor = 2×100 = 200; available = 3.4 → target 196.6,
    // rounded up to 197 for a whole-unit product, left fractional for kg.
    expect($pieceRow['recommended_quantity'])->toBe(197.0);
    expect($bulkRow['recommended_quantity'])->toBe(196.6);
});

it('scopes candidates to a supplier\'s purchase history, and flags the fallback when there is none', function (): void {
    $branch = testBranch();
    $withHistory = aiProduct(['sku' => 'GRO-WITH-HISTORY', 'reorder_level' => 50]);
    $unrelated = aiProduct(['sku' => 'GRO-UNRELATED', 'reorder_level' => 50]);
    $supplierA = Supplier::create(['name' => 'Supplier A', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    $supplierB = Supplier::create(['name' => 'Supplier B (new)', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);

    aiSetStock($branch->id, $withHistory->id, 5);
    aiSetStock($branch->id, $unrelated->id, 5);
    confirmedGrnFor($supplierA, $branch, $withHistory, 20);

    // Supplier A: scoped to its own purchase history only.
    $forA = aiEngine()->recommend(['branch_id' => $branch->id, 'supplier_id' => $supplierA->id, 'mode' => OrderRecommendationEngine::MODE_REORDER_LEVEL, 'fresh' => true]);
    $idsForA = collect($forA['recommendations'])->pluck('product_id');
    expect($idsForA)->toContain($withHistory->id);
    expect($idsForA)->not->toContain($unrelated->id);
    expect($forA['meta']['supplier_history'])->toBeTrue();

    // Supplier B: no purchase history at all — falls back to every active
    // product and flags it.
    $forB = aiEngine()->recommend(['branch_id' => $branch->id, 'supplier_id' => $supplierB->id, 'mode' => OrderRecommendationEngine::MODE_REORDER_LEVEL, 'fresh' => true]);
    $idsForB = collect($forB['recommendations'])->pluck('product_id');
    expect($idsForB)->toContain($withHistory->id);
    expect($idsForB)->toContain($unrelated->id);
    expect($forB['meta']['supplier_history'])->toBeFalse();
});

it('returns an empty result gracefully when there are no candidate products', function (): void {
    $branch = testBranch();

    $result = aiEngine()->recommend([
        'branch_id' => $branch->id,
        'mode' => OrderRecommendationEngine::MODE_REORDER_LEVEL,
        'fresh' => true,
    ]);

    expect($result['recommendations'])->toBe([]);
    expect($result['meta']['products_analysed'])->toBe(0);
});

/**
 * A confirmed GRN linking $product to $supplier — the minimal fixture the
 * engine's candidate-resolution reads (GrnItem ⋈ Grn.supplier_id, status
 * CONFIRMED), independent of GrnService::confirm()'s full stock-posting
 * side effects.
 */
function confirmedGrnFor(Supplier $supplier, \App\Models\Branch $branch, Product $product, float $quantity): Grn
{
    $grn = Grn::create([
        'grn_number' => 'GRN-TEST-'.uniqid(),
        'branch_id' => $branch->id,
        'supplier_id' => $supplier->id,
        'grn_status_id' => GrnStatus::CONFIRMED,
    ]);

    GrnItem::create([
        'grn_id' => $grn->id,
        'product_id' => $product->id,
        'quantity' => $quantity,
        'unit_cost' => 10,
        'sale_price' => 15,
    ]);

    return $grn;
}
