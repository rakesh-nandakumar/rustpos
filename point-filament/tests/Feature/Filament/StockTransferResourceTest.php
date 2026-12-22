<?php

use App\Filament\Resources\StockTransferResource\Pages\CreateStockTransfer;
use App\Filament\Resources\StockTransferResource\Pages\ListStockTransfers;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Inventory\StockTransfer;
use App\Models\Lookups\Status;
use App\Models\Lookups\StockTransferReason;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 4 (docs/migration-plan.md) — ported from StockTransferController
 * (logic was inline, no dedicated service — reproduced verbatim in
 * StockTransferResource::apply()/reverse()). Covers the two-sided stock
 * movement (out at source, in at destination), the from!=to rule, and
 * delete reversal.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function transferUser(Branch $branch): User
{
    $user = userWithPermissions(
        'isms_stock_transfer.access', 'isms_stock_transfer.create', 'isms_stock_transfer.delete',
        'isms_stock_transfer.outward_internal', 'isms_stock_transfer.outward_external',
        'isms_stock_transfer.inward_internal', 'isms_stock_transfer.inward_external',
    );
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function transferProduct(): Product
{
    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);

    return Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 100,
    ]);
}

/**
 * An active consignment of the product at the source branch — transfers now
 * name the lot being moved, so fixtures with no lot cannot transfer.
 */
function transferLot(Branch $branch, Product $product, float $available): StockBatch
{
    return StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-TRF-'.uniqid(),
        'available_quantity' => $available, 'received_quantity' => $available,
        'sale_price' => 100, 'batch_cost' => 50,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

it('creates one stock transfer for each product added in keyboard mode', function (): void {
    $fromBranch = testBranch();
    $toBranch = Branch::create(['name' => 'Keyboard Branch', 'is_active' => true]);
    $this->actingAs(transferUser($fromBranch));

    $first = transferProduct();
    $second = Product::create([
        'name' => 'Silver Ring', 'sku' => 'JWL-GEN-002',
        'main_category_id' => $first->main_category_id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 80,
    ]);
    $firstLot = transferLot($fromBranch, $first, 10);
    $secondLot = transferLot($fromBranch, $second, 20);
    $reason = StockTransferReason::first();
    BranchStock::create(['branch_id' => $fromBranch->id, 'product_id' => $first->id, 'quantity' => 10]);
    BranchStock::create(['branch_id' => $fromBranch->id, 'product_id' => $second->id, 'quantity' => 20]);

    Livewire::test(CreateStockTransfer::class)
        ->fillForm([
            'transfer_type' => 'internal',
            'from_branch_id' => $fromBranch->id,
            'to_branch_id' => $toBranch->id,
            'reason_id' => $reason->id,
            'items' => [
                ['product_id' => $first->id, 'stock_batch_id' => $firstLot->id, 'serial_ids' => [], 'quantity' => 3],
                ['product_id' => $second->id, 'stock_batch_id' => $secondLot->id, 'serial_ids' => [], 'quantity' => 5],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(StockTransfer::count())->toBe(2);
    expect((float) $firstLot->refresh()->available_quantity)->toBe(7.0);
    expect((float) $secondLot->refresh()->available_quantity)->toBe(15.0);
});

it('renders the stock transfer list page for a permitted user', function (): void {
    $this->actingAs(transferUser(testBranch()));

    $this->get(tenantUrl('/app/stock-transfers'))->assertOk();
});

it('moves stock from the source branch to the destination branch', function (): void {
    $fromBranch = testBranch();
    $toBranch = Branch::create(['name' => 'Branch Two', 'is_active' => true]);
    $this->actingAs(transferUser($fromBranch));
    $product = transferProduct();
    $reason = StockTransferReason::first();
    $lot = transferLot($fromBranch, $product, 10.0);

    BranchStock::create(['branch_id' => $fromBranch->id, 'product_id' => $product->id, 'quantity' => 10]);

    Livewire::test(CreateStockTransfer::class)
        ->fillForm([
            'from_branch_id' => $fromBranch->id,
            'to_branch_id' => $toBranch->id,
            'reason_id' => $reason->id,
            'items' => [[
                'product_id' => $product->id,
                'stock_batch_id' => $lot->id,
                'serial_ids' => [],
                'quantity' => 4,
            ]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    // Ground-truth check across both branches — the acting user is only
    // scoped to $fromBranch, so this must bypass BranchStock's own
    // BranchScope rather than see it through the (deliberately restricted)
    // eyes of the acting user.
    expect((float) BranchStock::withoutGlobalScope(BranchScope::class)->where('branch_id', $fromBranch->id)->where('product_id', $product->id)->value('quantity'))->toBe(6.0);
    expect((float) BranchStock::withoutGlobalScope(BranchScope::class)->where('branch_id', $toBranch->id)->where('product_id', $product->id)->value('quantity'))->toBe(4.0);
    // The lot ledger moves with the stock: 4 left the source lot and landed
    // on a destination lot carrying the same price.
    expect((float) $lot->refresh()->available_quantity)->toBe(6.0);
    $destination = StockBatch::withoutGlobalScope(BranchScope::class)->where('branch_id', $toBranch->id)->where('product_id', $product->id)->firstOrFail();
    expect((float) $destination->available_quantity)->toBe(4.0);
    expect((float) $destination->sale_price)->toBe(100.0);
});

it('adds a non-batch transfer to the destination unified pool', function (): void {
    $fromBranch = testBranch();
    $toBranch = Branch::create(['name' => 'Branch Two', 'is_active' => true]);
    $this->actingAs(transferUser($fromBranch));
    $product = transferProduct();
    $product->update(['is_batch_tracked' => false]);
    $reason = StockTransferReason::first();

    $sourceLot = transferLot($fromBranch, $product, 4.0);
    $destinationLot = transferLot($toBranch, $product, 6.0);
    BranchStock::create(['branch_id' => $fromBranch->id, 'product_id' => $product->id, 'quantity' => 4]);
    BranchStock::create(['branch_id' => $toBranch->id, 'product_id' => $product->id, 'quantity' => 6]);

    Livewire::test(CreateStockTransfer::class)
        ->fillForm([
            'from_branch_id' => $fromBranch->id,
            'to_branch_id' => $toBranch->id,
            'reason_id' => $reason->id,
            'items' => [[
                'product_id' => $product->id,
                'stock_batch_id' => $sourceLot->id,
                'serial_ids' => [],
                'quantity' => 4,
            ]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $destinationLots = StockBatch::withoutGlobalScope(BranchScope::class)
        ->where('branch_id', $toBranch->id)
        ->where('product_id', $product->id)
        ->get();

    expect($destinationLots)->toHaveCount(1)
        ->and($destinationLots->sole()->id)->toBe($destinationLot->id)
        ->and((float) $destinationLots->sole()->available_quantity)->toBe(10.0);

    Livewire::test(ListStockTransfers::class)
        ->callTableAction('delete', StockTransfer::firstOrFail())
        ->assertHasNoTableActionErrors();

    expect((float) $sourceLot->refresh()->available_quantity)->toBe(4.0)
        ->and((float) $destinationLot->refresh()->available_quantity)->toBe(6.0);
});

it('rejects transferring to the same branch', function (): void {
    $branch = testBranch();
    $this->actingAs(transferUser($branch));
    $product = transferProduct();
    $reason = StockTransferReason::first();

    Livewire::test(CreateStockTransfer::class)
        ->fillForm([
            'from_branch_id' => $branch->id,
            'to_branch_id' => $branch->id,
            'reason_id' => $reason->id,
            'items' => [[
                'product_id' => $product->id,
                'serial_ids' => [],
                'quantity' => 4,
            ]],
        ])
        ->call('create')
        ->assertHasFormErrors(['to_branch_id']);

    expect(StockTransfer::count())->toBe(0);
});

it('reverses both sides of the transfer on delete', function (): void {
    $fromBranch = testBranch();
    $toBranch = Branch::create(['name' => 'Branch Two', 'is_active' => true]);
    $user = transferUser($fromBranch);
    $this->actingAs($user);
    $product = transferProduct();
    $reason = StockTransferReason::first();
    $lot = transferLot($fromBranch, $product, 10.0);

    BranchStock::create(['branch_id' => $fromBranch->id, 'product_id' => $product->id, 'quantity' => 10]);

    Livewire::test(CreateStockTransfer::class)
        ->fillForm([
            'from_branch_id' => $fromBranch->id, 'to_branch_id' => $toBranch->id,
            'reason_id' => $reason->id,
            'items' => [[
                'product_id' => $product->id, 'stock_batch_id' => $lot->id,
                'serial_ids' => [], 'quantity' => 4,
            ]],
        ])
        ->call('create');

    $transfer = StockTransfer::firstOrFail();

    Livewire::test(ListStockTransfers::class)
        ->callTableAction('delete', $transfer)
        ->assertHasNoTableActionErrors()
        ->assertNotified();

    expect((float) BranchStock::withoutGlobalScope(BranchScope::class)->where('branch_id', $fromBranch->id)->where('product_id', $product->id)->value('quantity'))->toBe(10.0);
    expect((float) BranchStock::withoutGlobalScope(BranchScope::class)->where('branch_id', $toBranch->id)->where('product_id', $product->id)->value('quantity'))->toBe(0.0);
    expect((float) $lot->refresh()->available_quantity)->toBe(10.0);
    expect((float) StockBatch::withoutGlobalScope(BranchScope::class)->where('branch_id', $toBranch->id)->where('product_id', $product->id)->value('available_quantity'))->toBe(0.0);
    expect($transfer->fresh()->trashed())->toBeTrue();
});

it('records outward external transfers as a source stock reduction and reverses them', function (): void {
    $branch = testBranch();
    $this->actingAs(transferUser($branch));
    $product = transferProduct();
    $lot = transferLot($branch, $product, 8);
    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 8]);
    $transfer = \App\Filament\Resources\StockTransferResource::apply([
        'transfer_type' => 'external', 'from_branch_id' => $branch->id,
        'to_external_name' => 'Supplier return', 'product_id' => $product->id,
        'stock_batch_id' => $lot->id, 'quantity' => 3,
        'reason_id' => StockTransferReason::first()->id,
    ]);
    expect((float) BranchStock::withoutGlobalScope(BranchScope::class)->where('branch_id', $branch->id)->where('product_id', $product->id)->value('quantity'))->toBe(5.0);
    \App\Filament\Resources\StockTransferResource::reverse($transfer);
    expect((float) $lot->refresh()->available_quantity)->toBe(8.0);
});

it('receives an inward external transfer into a new destination batch and reverses it', function (): void {
    $branch = testBranch();
    $this->actingAs(transferUser($branch));
    $product = transferProduct();
    $template = transferLot($branch, $product, 4);
    $transfer = \App\Filament\Resources\StockTransferResource::applyInwardExternal([
        'to_branch_id' => $branch->id, 'from_external_name' => 'Supplier',
        'reason_id' => StockTransferReason::first()->id,
        'items' => [['product_id' => $product->id, 'stock_batch_id' => $template->id, 'quantity' => 2]],
    ])[0];
    expect($transfer->destination_stock_batch_id)->not->toBeNull()
        ->and((float) BranchStock::withoutGlobalScope(BranchScope::class)->where('branch_id', $branch->id)->where('product_id', $product->id)->value('quantity'))->toBe(2.0);
    \App\Filament\Resources\StockTransferResource::reverse($transfer);
    expect((float) BranchStock::withoutGlobalScope(BranchScope::class)->where('branch_id', $branch->id)->where('product_id', $product->id)->value('quantity'))->toBe(0.0);
});

it('receives an inward internal transfer and returns its specific destination batch on reversal', function (): void {
    $source = testBranch();
    $destination = Branch::create(['name' => 'Receiving Branch', 'is_active' => true]);
    $this->actingAs(transferUser($source));
    $product = transferProduct();
    $lot = transferLot($source, $product, 7);
    BranchStock::create(['branch_id' => $source->id, 'product_id' => $product->id, 'quantity' => 7]);
    Livewire::test(CreateStockTransfer::class)
        ->fillForm([
            'direction' => 'inward', 'transfer_type' => 'internal',
            'from_branch_id' => $source->id, 'to_branch_id' => $destination->id,
            'reason_id' => StockTransferReason::first()->id,
            'items' => [['product_id' => $product->id, 'stock_batch_id' => $lot->id, 'serial_ids' => [], 'quantity' => 2]],
        ])->call('create')->assertHasNoFormErrors();
    $transfer = StockTransfer::firstOrFail();
    expect($transfer->destination_stock_batch_id)->not->toBeNull();
    \App\Filament\Resources\StockTransferResource::reverse($transfer);
    expect((float) $lot->refresh()->available_quantity)->toBe(7.0);
});

it('creates serial records from external receipt numbers and removes them from on-hand when reversed', function (): void {
    $branch = testBranch();
    $this->actingAs(transferUser($branch));
    $product = transferProduct();
    $product->update(['is_serial_tracked' => true]);
    $transfer = \App\Filament\Resources\StockTransferResource::applyInwardExternal([
        'to_branch_id' => $branch->id, 'from_external_name' => 'Supplier',
        'reason_id' => StockTransferReason::first()->id,
        'items' => [['product_id' => $product->id, 'serial_numbers' => "SN-EXT-001\nSN-EXT-002"]],
    ])[0];
    expect($transfer->serial_ids)->toHaveCount(2)
        ->and((float) $transfer->quantity)->toBe(2.0);
    \App\Filament\Resources\StockTransferResource::reverse($transfer);
    expect(\App\Models\Inventory\ProductSerial::whereIn('id', $transfer->serial_ids)->whereNotNull('branch_id')->count())->toBe(0);
});

/**
 * A shortfall used to escape as an InsufficientStockException, which renders
 * itself as a 422 JSON body — so the screen showed a raw payload instead of a
 * form error. Both guards below must surface as ordinary field errors.
 */
it('reports a branch shortfall as a form error naming the product and branch', function (): void {
    $fromBranch = testBranch();
    $toBranch = Branch::create(['name' => 'Branch Two', 'is_active' => true]);
    $this->actingAs(transferUser($fromBranch));
    $product = transferProduct();
    $reason = StockTransferReason::first();
    $lot = transferLot($fromBranch, $product, 3.0);

    BranchStock::create(['branch_id' => $fromBranch->id, 'product_id' => $product->id, 'quantity' => 3]);

    Livewire::test(CreateStockTransfer::class)
        ->fillForm([
            'from_branch_id' => $fromBranch->id, 'to_branch_id' => $toBranch->id,
            'reason_id' => $reason->id,
            'items' => [[
                'product_id' => $product->id, 'stock_batch_id' => $lot->id,
                'serial_ids' => [], 'quantity' => 5,
            ]],
        ])
        ->call('create')
        ->assertHasFormErrors(['items']);

    // Nothing moved, and no transfer was left half-written.
    expect(StockTransfer::count())->toBe(0);
    expect((float) BranchStock::withoutGlobalScope(BranchScope::class)->where('branch_id', $fromBranch->id)->where('product_id', $product->id)->value('quantity'))->toBe(3.0);
    expect((float) $lot->refresh()->available_quantity)->toBe(3.0);
});

it('reports a lot shortfall against the lot field when the branch total covers it', function (): void {
    $fromBranch = testBranch();
    $toBranch = Branch::create(['name' => 'Branch Two', 'is_active' => true]);
    $this->actingAs(transferUser($fromBranch));
    $product = transferProduct();
    $reason = StockTransferReason::first();

    // The branch holds 10 across two lots, but the lot picked holds only 4 —
    // the branch-level guard passes and BatchService is what catches this.
    $small = transferLot($fromBranch, $product, 4.0);
    transferLot($fromBranch, $product, 6.0);

    BranchStock::create(['branch_id' => $fromBranch->id, 'product_id' => $product->id, 'quantity' => 10]);

    Livewire::test(CreateStockTransfer::class)
        ->fillForm([
            'from_branch_id' => $fromBranch->id, 'to_branch_id' => $toBranch->id,
            'reason_id' => $reason->id,
            'items' => [[
                'product_id' => $product->id, 'stock_batch_id' => $small->id,
                'serial_ids' => [], 'quantity' => 6,
            ]],
        ])
        ->call('create')
        ->assertHasFormErrors(['items']);

    expect(StockTransfer::count())->toBe(0);
    expect((float) $small->refresh()->available_quantity)->toBe(4.0);
    expect((float) BranchStock::withoutGlobalScope(BranchScope::class)->where('branch_id', $fromBranch->id)->where('product_id', $product->id)->value('quantity'))->toBe(10.0);
});
