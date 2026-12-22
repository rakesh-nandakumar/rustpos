<?php

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Inventory\Grn;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\InvoiceService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot-pricing migration verification (docs/migration-plan.md Verification
 * list — the six end-to-end behaviours that make the "the lot IS the price"
 * contract real). These sit at the service layer on purpose: the choke point
 * (InvoiceService::withAuthoritativePrice) and the GRN lot creation
 * (GrnService::confirm) are the two places the whole migration hinges on, and
 * the backfill migration (2026_08_18_000003) is exercised directly by
 * requiring it, mirroring AllBranchAccessTest's migration test pattern.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function lotPricingUser(Branch $branch, bool $override = false): User
{
    $permissions = ['isms_grn.access', 'isms_grn.confirm', 'isms_invoices.access', 'isms_invoices.create'];
    if ($override) {
        $permissions[] = 'inventory_batches.override';
    }
    $user = userWithPermissions(...$permissions);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function lotPricingProduct(bool $batchTracked = true): Product
{
    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);

    return Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-'.uniqid(), 'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        // Batch-tracked by default — this suite is specifically about lot
        // identity, FEFO/override and per-branch lot isolation, which only
        // apply when it's on.
        'is_batch_tracked' => $batchTracked,
    ]);
}

/** Confirm a one-line GRN against the product and return it with its lot. */
function lotPricingGrn(Branch $branch, Product $product, float $qty, float $salePrice, User $user): array
{
    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id, 'supplier_id' => null],
        lines: [['product_id' => $product->id, 'quantity' => $qty, 'unit_cost' => 60, 'sale_price' => $salePrice]],
    );

    app(GrnService::class)->confirm($grn, $user->id);

    return [$grn->refresh(), StockBatch::where('grn_id', $grn->id)->firstOrFail()];
}

it('a confirmed GRN creates a lot for a plain product and never touches the product row', function (): void {
    $branch = testBranch();
    $user = lotPricingUser($branch);
    $this->actingAs($user);
    $product = lotPricingProduct();

    // The product price columns are gone now; restore them so the "product
    // row is never the price" contract is checked against a real value — a
    // product carrying a stale 100 on file must stay 100 no matter what the
    // GRN prices its lots at.
    $hadPrices = Schema::hasColumns('products', ['sale_price', 'purchase_price']);
    if (! $hadPrices) {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('sale_price', 10, 2)->nullable()->after('vat_rate');
            $table->decimal('purchase_price', 10, 2)->nullable()->after('sale_price');
        });
    }

    try {
        DB::table('products')->where('id', $product->id)->update(['sale_price' => 100]);

        [$grn, $lot] = lotPricingGrn($branch, $product, 10, 250, $user);

        expect(Grn::find($grn->id)->items()->count())->toBe(1);
        expect(StockBatch::where('product_id', $product->id)->count())->toBe(1);
        expect((float) $lot->available_quantity)->toBe(10.0);
        expect((float) $lot->received_quantity)->toBe(10.0);
        expect((float) $lot->sale_price)->toBe(250.0);
        expect((float) $lot->batch_cost)->toBe(60.0);
        expect($lot->status->code)->toBe(Status::BATCH_ACTIVE);
        // The product row is not the price anymore — it must be untouched.
        expect((float) DB::table('products')->where('id', $product->id)->value('sale_price'))->toBe(100.0);
    } finally {
        if (! $hadPrices) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn(['sale_price', 'purchase_price']);
            });
        }
    }
});

it('two GRNs at different prices produce two lots, and a sale prices each line from its own lot', function (): void {
    $branch = testBranch();
    $user = lotPricingUser($branch, override: true);
    $this->actingAs($user);
    $product = lotPricingProduct();

    [$grnA, $lotA] = lotPricingGrn($branch, $product, 10, 100, $user);
    [$grnB, $lotB] = lotPricingGrn($branch, $product, 10, 150, $user);

    expect((float) $lotA->sale_price)->toBe(100.0);
    expect((float) $lotB->sale_price)->toBe(150.0);
    expect((int) $lotA->id)->not->toBe((int) $lotB->id);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'pos', 'branch_id' => $branch->id, 'customer_id' => null],
        lines: [
            ['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 999, 'batch_id' => $lotA->id],
            ['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 999, 'batch_id' => $lotB->id],
        ],
    );

    $items = $invoice->items()->orderBy('id')->get();
    expect($items)->toHaveCount(2);
    expect((float) $items[0]->unit_price)->toBe(100.0);
    expect((int) $items[0]->stock_batch_id)->toBe((int) $lotA->id);
    expect((float) $items[1]->unit_price)->toBe(150.0);
    expect((int) $items[1]->stock_batch_id)->toBe((int) $lotB->id);
    expect((float) $lotA->refresh()->available_quantity)->toBe(9.0);
    expect((float) $lotB->refresh()->available_quantity)->toBe(9.0);
    expect((float) $invoice->total)->toBe(250.0);
});

it('refuses a lot from another branch, another tenant, or an expired lot', function (): void {
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);
    $user = lotPricingUser($branchA, override: true);
    $this->actingAs($user);
    $product = lotPricingProduct();

    [$grn, $lotA] = lotPricingGrn($branchA, $product, 10, 100, $user);

    $expired = StockBatch::create([
        'branch_id' => $branchA->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-EXP-'.uniqid(),
        'received_quantity' => 5, 'available_quantity' => 5,
        'sale_price' => 100, 'batch_cost' => 60,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_EXPIRED),
    ]);

    // Another branch's lot.
    expect(fn () => app(InvoiceService::class)->create(
        header: ['channel' => 'pos', 'branch_id' => $branchB->id, 'customer_id' => null],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100, 'batch_id' => $lotA->id]],
    ))->toThrow(RuntimeException::class, 'does not belong to this branch');

    // An expired lot.
    expect(fn () => app(InvoiceService::class)->create(
        header: ['channel' => 'pos', 'branch_id' => $branchA->id, 'customer_id' => null],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100, 'batch_id' => $expired->id]],
    ))->toThrow(RuntimeException::class, 'is not available for sale');

    // Another tenant's lot — the tenant-scoped lookup resolves it to null, the
    // same IDOR guard the `exists:stock_batches,id` validation rule cannot
    // provide on its own.
    $otherTenant = Tenant::create(['name' => 'Other Tenant', 'slug' => 'other-tenant-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    $foreignLot = app(CurrentContext::class)->runForTenant($otherTenant, function () use ($product): StockBatch {
        $branch = Branch::create(['name' => 'Foreign Branch', 'is_active' => true]);

        return StockBatch::create([
            'branch_id' => $branch->id, 'product_id' => $product->id,
            'internal_batch_number' => 'BATCH-FGN-'.uniqid(),
            'received_quantity' => 5, 'available_quantity' => 5,
            'sale_price' => 100, 'batch_cost' => 60,
            'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
        ]);
    });

    expect(fn () => app(InvoiceService::class)->create(
        header: ['channel' => 'pos', 'branch_id' => $branchA->id, 'customer_id' => null],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100, 'batch_id' => $foreignLot->id]],
    ))->toThrow(RuntimeException::class, 'no sellable lot');
});

it('reprises a tampered unit_price from the selected lot', function (): void {
    $branch = testBranch();
    $user = lotPricingUser($branch, override: true);
    $this->actingAs($user);
    $product = lotPricingProduct();

    [$grn, $lot] = lotPricingGrn($branch, $product, 10, 150, $user);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'pos', 'branch_id' => $branch->id, 'customer_id' => null],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 9999, 'line_total' => 99999, 'batch_id' => $lot->id]],
    );

    $item = $invoice->items()->firstOrFail();
    expect((float) $item->unit_price)->toBe(150.0);
    expect((float) $item->line_total)->toBe(300.0);
    expect((float) $invoice->total)->toBe(300.0);
    expect((float) $lot->refresh()->available_quantity)->toBe(8.0);
});

it('selling from a non-FEFO lot requires the inventory_batches.override permission', function (): void {
    $branch = testBranch();
    $product = lotPricingProduct();

    // The first-created lot is the FEFO front (both lots have no expiry, so
    // FIFO by created_at decides). The second lot is NOT the front.
    [$grnA, $frontLot] = lotPricingGrn($branch, $product, 10, 100, lotPricingUser($branch));
    [$grnB, $backLot] = lotPricingGrn($branch, $product, 10, 150, lotPricingUser($branch));

    $plainUser = lotPricingUser($branch);
    $this->actingAs($plainUser);

    expect(fn () => app(InvoiceService::class)->create(
        header: ['channel' => 'pos', 'branch_id' => $branch->id, 'customer_id' => null],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100, 'batch_id' => $backLot->id]],
    ))->toThrow(RuntimeException::class, 'requires the \'override batch selection\' permission');

    // The FEFO front is everyone's default — selling from it needs nothing.
    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'pos', 'branch_id' => $branch->id, 'customer_id' => null],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100, 'batch_id' => $frontLot->id]],
    );
    expect((float) $invoice->items()->firstOrFail()->unit_price)->toBe(100.0);

    // With the permission the back lot is selectable, at its own price.
    $overrideUser = lotPricingUser($branch, override: true);
    $this->actingAs($overrideUser);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'pos', 'branch_id' => $branch->id, 'customer_id' => null],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100, 'batch_id' => $backLot->id]],
    );
    expect((float) $invoice->items()->firstOrFail()->unit_price)->toBe(150.0);
    expect((float) $backLot->refresh()->available_quantity)->toBe(9.0);
});

it('the opening-lots backfill leaves pre-existing stock sellable at the old product price', function (): void {
    $branch = testBranch();
    $user = lotPricingUser($branch);
    $this->actingAs($user);
    $product = lotPricingProduct();

    // Migration 000005 has dropped the product price columns by now, but the
    // backfill's whole point was to copy them onto opening lots while they
    // still existed — so restore them for the duration of the test, exactly
    // the schema state the backfill ran against in production.
    $hadPrices = Schema::hasColumns('products', ['sale_price', 'purchase_price']);
    if (! $hadPrices) {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('sale_price', 10, 2)->nullable()->after('vat_rate');
            $table->decimal('purchase_price', 10, 2)->nullable()->after('sale_price');
        });
    }

    try {
        DB::table('products')->where('id', $product->id)->update(['sale_price' => 100, 'purchase_price' => 60]);

        BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 12.5]);

        $migration = require database_path('migrations/2026_08_18_000003_backfill_opening_lots_from_branch_stock.php');
        $migration->up();

        $lot = StockBatch::where('product_id', $product->id)->firstOrFail();
        expect((float) $lot->available_quantity)->toBe(12.5);
        expect((float) $lot->received_quantity)->toBe(12.5);
        expect((float) $lot->sale_price)->toBe(100.0);
        expect((float) $lot->batch_cost)->toBe(60.0);
        expect($lot->notes)->toBe('Opening balance — pre-lot-pricing migration');
        expect($lot->grn_id)->toBeNull();
        expect($lot->status->code)->toBe(Status::BATCH_ACTIVE);

        // The migrated stock sells at the lot's (old product) price, untouched.
        $invoice = app(InvoiceService::class)->create(
            header: ['channel' => 'pos', 'branch_id' => $branch->id, 'customer_id' => null],
            lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
        );
        expect((float) $invoice->items()->firstOrFail()->unit_price)->toBe(100.0);
        expect((float) $lot->refresh()->available_quantity)->toBe(11.5);
    } finally {
        if (! $hadPrices) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn(['sale_price', 'purchase_price']);
            });
        }
    }
});

it('the sale-price backfill prices unpriced lots at 500.00 and reverses cleanly', function (): void {
    $branch = testBranch();
    $product = lotPricingProduct();
    $this->actingAs(lotPricingUser($branch));

    $unpriced = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-UP-'.uniqid(),
        'received_quantity' => 5, 'available_quantity' => 5,
        'sale_price' => null, 'batch_cost' => 60,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    $priced = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-PR-'.uniqid(),
        'received_quantity' => 5, 'available_quantity' => 5,
        'sale_price' => 777, 'batch_cost' => 60,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $migration = require database_path('migrations/2026_08_20_000001_backfill_stock_batches_sale_price.php');
    $migration->up();

    expect((float) $unpriced->refresh()->sale_price)->toBe(500.0);
    expect((float) $priced->refresh()->sale_price)->toBe(777.0);

    $migration->down();

    expect($unpriced->refresh()->sale_price)->toBeNull();
    expect((float) $priced->refresh()->sale_price)->toBe(777.0);
});
