<?php

use App\Services\SalesOrderCatalog;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\StorageSetting;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Illuminate\Support\Facades\DB;

/**
 * CRITICAL 0: rendering the product grid (POS terminal and the sales-order
 * picker share this shape) resolves `image_display_url` for every product on
 * the page, which — before this fix — read the encrypted `storage_settings`
 * row and AES-decrypted it FROM SCRATCH on every single call
 * (StorageConfig::resolve() was never cached). A 200-product catalog meant
 * 200 extra queries and 200 decrypt operations on every render, and a render
 * happens on every Livewire round-trip the page makes — not just page load.
 */
beforeEach(function (): void {
    (new LookupSeeder)->run();

    StorageSetting::writeConfig([
        'bucket' => 'vellix-point',
        'region' => 'auto',
        'endpoint' => 'https://account.r2.cloudflarestorage.com',
        'url' => 'https://pub-test.r2.dev',
        'key' => 'k',
        'secret' => 's',
    ], null);
});

it('resolves storage config once per request, not once per product image', function (): void {
    $branch = Branch::create(['name' => 'Perf Branch', 'is_active' => true]);
    $main = MainCategory::firstOrCreate(['sort_code' => 'PERF'], ['name' => 'PERF', 'is_active' => true]);
    $unit = UnitOfMeasure::first();

    $productCount = 40;
    for ($i = 0; $i < $productCount; $i++) {
        $product = Product::create([
            'name' => "Perf Item {$i}",
            'sku' => 'PERF-'.$i,
            'main_category_id' => $main->id,
            'base_unit_id' => $unit->id,
            'is_active' => true,
            'image_url' => "tenants/1/products/perf-{$i}.png",
        ]);

        app(StockMovementService::class)->record(
            branchId: $branch->id, productId: $product->id,
            movementTypeCode: MovementType::PURCHASE, quantityChange: 10, unitCost: 40,
        );

        StockBatch::create([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'internal_batch_number' => 'PERF-B-'.$i,
            'received_quantity' => 10,
            'available_quantity' => 10,
            'reserved_quantity' => 0,
            'damaged_quantity' => 0,
            'sale_price' => 99,
            'batch_cost' => 40,
            'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
        ]);
    }

    // The payload moved out of the form field and into a service when the grid
    // stopped rendering its catalog and started fetching it — same work, same
    // image resolution, now reachable without reflection.
    DB::enableQueryLog();
    $payload = app(SalesOrderCatalog::class)->forBranch($branch->id);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($payload)->toHaveCount($productCount)
        ->and($payload[0]['image_url'])->toBe('https://pub-test.r2.dev/tenants/1/products/perf-0.png');

    $storageQueries = collect($queries)->filter(fn ($q) => str_contains($q['query'], 'storage_settings'));

    // Without the memo this was $productCount (one per image resolved) — with
    // it, resolving the storage config costs exactly one query for the whole
    // page render, however many products are on it.
    expect($storageQueries)->toHaveCount(1);
});
