<?php

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\CurrentContext;
use App\Services\SalesOrderService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

/**
 * SalesOrderService::quoteLot() reconciled two things after the kamiz-dev
 * merge (2026-08-24): its own new out-of-stock "quote from the latest
 * receipt, batch_id null" fallback, and this branch's pre-existing
 * batch-tracking-OFF unified-pool logic plus the front-lot/override
 * permission gate — both of which the incoming rewrite had dropped
 * (unconflicted, so git never flagged it). This file is the coverage that
 * was missing for all three at the SalesOrderService layer specifically
 * (LotPricingMigrationTest exercises the equivalent InvoiceService/POS path,
 * which this merge never touched).
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function qlUser(Branch $branch, string ...$permissions): \App\Models\User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_sales_orders.access', 'isms_sales_orders.create',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function qlProduct(bool $batchTracked): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'QL'], ['name' => 'QL', 'is_active' => true]);

    return Product::create([
        'name' => 'Quote Item '.uniqid(),
        'sku' => 'QL-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'is_batch_tracked' => $batchTracked,
    ]);
}

function qlCustomer(): Customer
{
    return Customer::create([
        'business_name' => 'Quote Customer '.uniqid(),
        'phone' => '0771112222',
        'is_active' => true,
    ]);
}

it('quotes a non-tracked product from the unified pool, ignoring a stale non-front batch_id', function (): void {
    $branch = Branch::create(['name' => 'Quote Branch', 'is_active' => true]);
    $this->actingAs(qlUser($branch));
    $product = qlProduct(batchTracked: false);

    $older = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'POOL-OLD', 'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 80, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    // created_at has only second precision, so two rows created back-to-back
    // in the same test can tie — force the ordering explicitly so the
    // "latest wins" assertion below isn't a coin flip.
    $older->forceFill(['created_at' => now()->subHour()])->saveQuietly();
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: 5, unitCost: 40,
    );
    $latest = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'POOL-NEW', 'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 120, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: 5, unitCost: 60,
    );

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => qlCustomer()->id],
        // A stale/crafted line naming the OLDER lot — the unified-pool branch
        // must ignore it (no per-lot choice exists for a non-tracked product)
        // and price from the latest receipt instead, with no override grant.
        lines: [['product_id' => $product->id, 'quantity' => 1, 'batch_id' => $older->id]],
    );

    $item = $order->items->sole();
    expect((float) $item->unit_price)->toBe(120.0)
        ->and($item->stock_batch_id)->toBe($latest->id);
});

it('quotes a non-tracked product from its latest receipt when nothing is currently in stock', function (): void {
    $branch = Branch::create(['name' => 'Quote Branch', 'is_active' => true]);
    $this->actingAs(qlUser($branch));
    $product = qlProduct(batchTracked: false);

    // Fully sold out: a real batch row with zero available quantity.
    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'POOL-GONE', 'available_quantity' => 0, 'received_quantity' => 5,
        'sale_price' => 90, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => qlCustomer()->id],
        lines: [['product_id' => $product->id, 'quantity' => 1]],
    );

    $item = $order->items->sole();
    expect((float) $item->unit_price)->toBe(90.0)
        ->and($item->stock_batch_id)->toBeNull();
});

it('quotes a batch-tracked product from its latest receipt when nothing is currently in stock', function (): void {
    $branch = Branch::create(['name' => 'Quote Branch', 'is_active' => true]);
    $this->actingAs(qlUser($branch));
    $product = qlProduct(batchTracked: true);

    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'B-GONE', 'available_quantity' => 0, 'received_quantity' => 5,
        'sale_price' => 150, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => qlCustomer()->id],
        lines: [['product_id' => $product->id, 'quantity' => 1]],
    );

    $item = $order->items->sole();
    expect((float) $item->unit_price)->toBe(150.0)
        ->and($item->stock_batch_id)->toBeNull();
});

it('refuses a batch-tracked, non-front lot selection without the override permission', function (): void {
    $branch = Branch::create(['name' => 'Quote Branch', 'is_active' => true]);
    $this->actingAs(qlUser($branch));
    $product = qlProduct(batchTracked: true);

    $front = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'FRONT', 'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 100, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::where('id', $front->id)->update(['created_at' => now()->subDays(3)]);
    $back = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BACK', 'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 100, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    expect(fn () => app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => qlCustomer()->id],
        lines: [['product_id' => $product->id, 'quantity' => 1, 'batch_id' => $back->id]],
    ))->toThrow(RuntimeException::class, 'is not the next lot to sell from');
});

it('allows a batch-tracked, non-front lot selection with the override permission', function (): void {
    $branch = Branch::create(['name' => 'Quote Branch', 'is_active' => true]);
    $this->actingAs(qlUser($branch, 'isms_sales_orders.access', 'isms_sales_orders.create', 'inventory_batches.override'));
    $product = qlProduct(batchTracked: true);

    $front = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'FRONT', 'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 100, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    StockBatch::where('id', $front->id)->update(['created_at' => now()->subDays(3)]);
    $back = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BACK', 'available_quantity' => 5, 'received_quantity' => 5,
        'sale_price' => 110, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => qlCustomer()->id],
        lines: [['product_id' => $product->id, 'quantity' => 1, 'batch_id' => $back->id]],
    );

    $item = $order->items->sole();
    expect($item->stock_batch_id)->toBe($back->id)
        ->and((float) $item->unit_price)->toBe(110.0);
});

it('lists out-of-stock products after the ones on the shelf, each group keeping name order', function (): void {
    $branch = Branch::create(['name' => 'Order Branch', 'is_active' => true]);
    $this->actingAs(qlUser($branch));

    $make = function (string $name, ?int $available) use ($branch): Product {
        $product = qlProduct(batchTracked: true);
        $product->forceFill(['name' => $name])->saveQuietly();

        if ($available !== null) {
            StockBatch::create([
                'branch_id' => $branch->id, 'product_id' => $product->id,
                'internal_batch_number' => 'B-'.uniqid(), 'available_quantity' => $available, 'received_quantity' => 5,
                'sale_price' => 100, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
            ]);
        }

        return $product;
    };

    // Alphabetically "A-…" would lead: it is the out-of-stock one (a priced
    // lot, all sold — quote-only). "B-…" and "D-…" are on the shelf; "C-…"
    // has never been priced at all.
    $make('A-Sold Out', 0);
    $make('B-On Shelf', 5);
    $make('C-Never Priced', null);
    $make('D-On Shelf', 3);

    $names = collect(app(\App\Services\SalesOrderCatalogService::class)->forBranch($branch->id))
        ->pluck('name')
        ->all();

    expect($names)->toBe(['B-On Shelf', 'D-On Shelf', 'A-Sold Out', 'C-Never Priced']);
});
