<?php

use App\Filament\Resources\StockAdjustmentResource\Pages\CreateStockAdjustment;
use App\Filament\Resources\StockAdjustmentResource\Pages\ListStockAdjustments;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\AdjustmentReason;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\CurrentContext;
use App\Support\Quantity;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 4 (docs/migration-plan.md) — ported from StockAdjustmentController.
 * Covers the branch-total vs batch available_quantity distinction, lots
 * carrying serials being rejected, and delete reversal.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function adjustmentUser(Branch $branch): User
{
    $user = userWithPermissions('isms_stock_adjustment.access', 'isms_stock_adjustment.create', 'isms_stock_adjustment.delete');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function adjustmentProduct(): Product
{
    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);

    return Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 100,
    ]);
}

/**
 * An active consignment of the product at the branch — every adjustment now
 * names the lot it corrects, so fixtures with no lot cannot be adjusted.
 */
function adjustmentLot(Branch $branch, Product $product, float $available): StockBatch
{
    return StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-ADJ-'.uniqid(),
        'available_quantity' => $available, 'received_quantity' => $available,
        'sale_price' => 100,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

it('renders the stock adjustment list page for a permitted user', function (): void {
    $this->actingAs(adjustmentUser(testBranch()));

    $this->get(tenantUrl('/app/stock-adjustments'))->assertOk();
});

it('computes the diff against the selected lot for a non-tracked product and posts a movement', function (): void {
    $branch = testBranch();
    $this->actingAs(adjustmentUser($branch));
    $product = adjustmentProduct();
    $reason = AdjustmentReason::first();
    $lot = adjustmentLot($branch, $product, 5.0);

    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 5]);

    Livewire::test(CreateStockAdjustment::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'adjustment_reason_id' => $reason->id,
            'stock_batch_id' => $lot->id,
            'new_stock' => 8,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $adjustment = StockAdjustment::firstOrFail();
    expect((float) $adjustment->before_stock)->toBe(5.0);
    expect((float) $adjustment->diff)->toBe(3.0);
    expect((float) $lot->refresh()->available_quantity)->toBe(8.0);
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(8.0);
    expect(AuditLogModel::where('action', 'stock_adjustment.deleted')->exists())->toBeFalse();
});

it('rejects adjusting a lot that carries serials', function (): void {
    $branch = testBranch();
    $this->actingAs(adjustmentUser($branch));
    $product = adjustmentProduct();
    $reason = AdjustmentReason::first();
    $lot = adjustmentLot($branch, $product, 5.0);

    ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'stock_batch_id' => $lot->id,
        'serial_number' => 'SN-ADJ-001',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);

    Livewire::test(CreateStockAdjustment::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'adjustment_reason_id' => $reason->id,
            'stock_batch_id' => $lot->id,
            'new_stock' => 8,
        ])
        ->call('create')
        ->assertHasFormErrors(['stock_batch_id']);

    expect(StockAdjustment::count())->toBe(0);
});

it('requires a lot and adjusts the lot available_quantity, not the branch total', function (): void {
    $branch = testBranch();
    $this->actingAs(adjustmentUser($branch));
    $product = adjustmentProduct();
    $reason = AdjustmentReason::first();

    $batch = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-000001',
        'available_quantity' => 5, 'received_quantity' => 5,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    // Without a batch selected → rejected.
    Livewire::test(CreateStockAdjustment::class)
        ->fillForm(['branch_id' => $branch->id, 'product_id' => $product->id, 'adjustment_reason_id' => $reason->id, 'new_stock' => 9])
        ->call('create')
        ->assertHasFormErrors(['stock_batch_id']);

    Livewire::test(CreateStockAdjustment::class)
        ->fillForm([
            'branch_id' => $branch->id, 'product_id' => $product->id,
            'adjustment_reason_id' => $reason->id, 'stock_batch_id' => $batch->id, 'new_stock' => 9,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect((float) $batch->refresh()->available_quantity)->toBe(9.0);
});

it('reverses the diff on delete', function (): void {
    $branch = testBranch();
    $user = adjustmentUser($branch);
    $this->actingAs($user);
    $product = adjustmentProduct();
    $reason = AdjustmentReason::first();
    $lot = adjustmentLot($branch, $product, 5.0);

    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 5]);

    Livewire::test(CreateStockAdjustment::class)
        ->fillForm(['branch_id' => $branch->id, 'product_id' => $product->id, 'adjustment_reason_id' => $reason->id, 'stock_batch_id' => $lot->id, 'new_stock' => 8])
        ->call('create');

    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(8.0);
    $adjustment = StockAdjustment::firstOrFail();

    Livewire::test(ListStockAdjustments::class)
        ->callTableAction('delete', $adjustment)
        ->assertHasNoTableActionErrors()
        ->assertNotified();

    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(5.0);
    expect((float) $lot->refresh()->available_quantity)->toBe(5.0);
    expect($adjustment->fresh()->trashed())->toBeTrue();
    expect(AuditLogModel::where('action', 'stock_adjustment.deleted')->where('subject_id', $adjustment->id)->exists())->toBeTrue();
});

it('shows the current active stock of the selected product in the create form', function (): void {
    $branch = testBranch();
    $this->actingAs(adjustmentUser($branch));
    $product = adjustmentProduct();
    $reason = AdjustmentReason::first();

    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 5]);

    Livewire::test(CreateStockAdjustment::class)
        ->fillForm(['branch_id' => $branch->id, 'product_id' => $product->id, 'adjustment_reason_id' => $reason->id, 'new_stock' => 8])
        ->assertSee(Quantity::format(5, $product->baseUnit));
});

it('adjusts a product at a branch different from the context branch', function (): void {
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);

    $user = userWithPermissions('isms_stock_adjustment.access', 'isms_stock_adjustment.create', 'isms_stock_adjustment.delete');
    $user->warehouses()->attach([$branchA->id, $branchB->id]);
    app(CurrentContext::class)->setBranch($branchA->id);
    $this->actingAs($user);

    $product = adjustmentProduct();
    $reason = AdjustmentReason::first();

    $batch = StockBatch::create([
        'branch_id' => $branchB->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-B-0001',
        'available_quantity' => 5, 'received_quantity' => 5,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    BranchStock::create(['branch_id' => $branchB->id, 'product_id' => $product->id, 'quantity' => 5]);

    Livewire::test(CreateStockAdjustment::class)
        ->fillForm([
            'branch_id' => $branchB->id,
            'product_id' => $product->id,
            'adjustment_reason_id' => $reason->id,
            'stock_batch_id' => $batch->id,
            'new_stock' => 9,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect((float) $batch->refresh()->available_quantity)->toBe(9.0);
    expect((float) BranchStock::quantityFor($branchB->id, $product->id))->toBe(9.0);
});

it('rejects a batch that does not belong to the selected branch', function (): void {
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);

    $user = userWithPermissions('isms_stock_adjustment.access', 'isms_stock_adjustment.create', 'isms_stock_adjustment.delete');
    $user->warehouses()->attach([$branchA->id, $branchB->id]);
    app(CurrentContext::class)->setBranch($branchA->id);
    $this->actingAs($user);

    $product = adjustmentProduct();
    $reason = AdjustmentReason::first();

    $batchAtA = StockBatch::create([
        'branch_id' => $branchA->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-A-0001',
        'available_quantity' => 5, 'received_quantity' => 5,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    Livewire::test(CreateStockAdjustment::class)
        ->fillForm([
            'branch_id' => $branchB->id,
            'product_id' => $product->id,
            'adjustment_reason_id' => $reason->id,
            'stock_batch_id' => $batchAtA->id,
            'new_stock' => 9,
        ])
        ->call('create')
        ->assertHasFormErrors(['stock_batch_id']);

    expect(StockAdjustment::count())->toBe(0);
});
