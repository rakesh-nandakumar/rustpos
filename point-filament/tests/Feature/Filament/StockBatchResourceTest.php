<?php

use App\Filament\Resources\StockBatchResource\Pages\ListStockBatches;
use App\Models\AuditLog as AuditLogModel;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\BatchService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 4 (docs/migration-plan.md) — ported from StockBatchController.
 * Read-only + recall only (batches are only ever created via GRN).
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function batchUser(): User
{
    return userWithPermissions(
        'inventory_batches.access',
        'inventory_batches.view',
        'inventory_batches.recall',
        'inventory_batches.deactivate',
    );
}

function testStockBatch(): StockBatch
{
    $branch = testBranch();
    auth()->user()->warehouses()->attach($branch->id);
    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 100,
    ]);

    return StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-000001', 'available_quantity' => 5, 'received_quantity' => 5,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

it('renders the stock batch list page for a permitted user', function (): void {
    $this->actingAs(batchUser());

    $this->get(tenantUrl('/app/stock-batches'))->assertOk();
});

it('recalls a batch and audits it', function (): void {
    $this->actingAs(batchUser());
    $batch = testStockBatch();

    Livewire::test(ListStockBatches::class)
        ->callTableAction('recall', $batch, data: ['reason' => 'quality_issue'])
        ->assertHasNoTableActionErrors();

    expect($batch->fresh()->status->code)->toBe(Status::BATCH_RECALLED);
    expect(AuditLogModel::where('action', 'batch.recalled')->where('subject_id', $batch->id)->exists())->toBeTrue();
});

it('hides recall for an already-recalled batch', function (): void {
    $this->actingAs(batchUser());
    $batch = testStockBatch();
    $batch->update(['status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_RECALLED)]);

    Livewire::test(ListStockBatches::class)
        ->assertTableActionHidden('recall', $batch);
});

it('deactivates a batch, keeping its stock but taking it out of circulation', function (): void {
    $this->actingAs(batchUser());
    $batch = testStockBatch();

    Livewire::test(ListStockBatches::class)
        ->callTableAction('deactivate', $batch, data: ['reason' => 'other', 'reason_detail' => 'Held for supplier query'])
        ->assertHasNoTableActionErrors();

    $batch->refresh();

    expect($batch->status->code)->toBe(Status::BATCH_INACTIVE);
    // Deactivation is a sellability flag, never a stock movement.
    expect((float) $batch->available_quantity)->toBe(5.0);
    expect($batch->notes)->toContain('Held for supplier query');
    expect(AuditLogModel::where('action', 'batch.deactivated')->where('subject_id', $batch->id)->exists())->toBeTrue();
});

it('drops a deactivated batch out of every query that offers lots', function (): void {
    $this->actingAs(batchUser());
    $batch = testStockBatch();
    $batch->update(['sale_price' => 100]);

    $productId = (int) $batch->product_id;
    $branchId = (int) $batch->branch_id;

    expect(app(BatchService::class)->sellableFor($productId, $branchId))->toHaveCount(1);
    expect(app(BatchService::class)->allocate($productId, $branchId, 1))->toHaveCount(1);
    expect(StockBatch::query()->notDeactivated()->whereKey($batch->id)->exists())->toBeTrue();

    app(BatchService::class)->deactivate($batch, 'Parked');

    expect(app(BatchService::class)->sellableFor($productId, $branchId))->toHaveCount(0);
    expect(app(BatchService::class)->allocate($productId, $branchId, 1))->toHaveCount(0);
    expect(app(BatchService::class)->priceRangesFor([$productId], $branchId))->toBe([]);
    expect(StockBatch::query()->active()->whereKey($batch->id)->exists())->toBeFalse();
    expect(StockBatch::query()->notDeactivated()->whereKey($batch->id)->exists())->toBeFalse();
});

it('prices and front-lots a given branch even when it differs from the ambient context branch', function (): void {
    // Regression: priceRangesFor()/frontLotId() used to run under BranchScope
    // (unlike sellableFor()/allocate()), so the explicit $branchId argument
    // got AND'd with CurrentContext's own branch instead of overriding it.
    // A caller passing a branch other than the acting user's ambient one —
    // exactly what the Sales Order form's branch picker does — silently got
    // back "nothing priced" even though the branch it asked about has a
    // priced, active lot.
    $this->actingAs(batchUser());
    $batch = testStockBatch();
    $batch->update(['sale_price' => 250]);
    $productId = (int) $batch->product_id;
    $branchId = (int) $batch->branch_id;

    $otherBranch = testBranch(['name' => 'Elsewhere']);
    app(\App\Services\CurrentContext::class)->setBranch($otherBranch->id);

    expect(app(BatchService::class)->priceRangesFor([$productId], $branchId))
        ->toBe([$productId => ['price_min' => 250.0, 'price_max' => 250.0, 'lot_count' => 1]]);
    expect(app(BatchService::class)->frontLotId($productId, $branchId))->toBe($batch->id);
});

it('reactivates a deactivated batch, and never resurrects an expired one as active', function (): void {
    $this->actingAs(batchUser());

    $live = testStockBatch();
    app(BatchService::class)->deactivate($live);

    Livewire::test(ListStockBatches::class)
        ->callTableAction('reactivate', $live)
        ->assertHasNoTableActionErrors();

    expect($live->fresh()->status->code)->toBe(Status::BATCH_ACTIVE);
    expect(AuditLogModel::where('action', 'batch.reactivated')->where('subject_id', $live->id)->exists())->toBeTrue();

    // A lot whose expiry passed while it was parked comes back expired: the
    // nightly sweep only looks at active lots, so it would never revisit it.
    $stale = StockBatch::create([
        'branch_id' => $live->branch_id, 'product_id' => $live->product_id,
        'internal_batch_number' => 'BATCH-000002', 'available_quantity' => 3, 'received_quantity' => 3,
        'expiry_date' => now()->subDay()->toDateString(),
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    app(BatchService::class)->deactivate($stale);
    app(BatchService::class)->reactivate($stale);

    expect($stale->fresh()->status->code)->toBe(Status::BATCH_EXPIRED);
});

it('offers deactivate only while active, and reactivate only while deactivated', function (): void {
    $this->actingAs(batchUser());
    $batch = testStockBatch();

    Livewire::test(ListStockBatches::class)
        ->assertTableActionVisible('deactivate', $batch)
        ->assertTableActionHidden('reactivate', $batch);

    app(BatchService::class)->deactivate($batch);

    Livewire::test(ListStockBatches::class)
        ->assertTableActionHidden('deactivate', $batch)
        ->assertTableActionVisible('reactivate', $batch);
});

it('never offers deactivate on a recalled batch, so reactivate cannot un-recall it', function (): void {
    $this->actingAs(batchUser());
    $batch = testStockBatch();

    app(BatchService::class)->recall($batch, 'Quality defect');

    // Recall has no inverse. If parking a recalled lot were allowed,
    // deactivate → reactivate would hand it back as active.
    Livewire::test(ListStockBatches::class)
        ->assertTableActionHidden('deactivate', $batch)
        ->assertTableActionHidden('reactivate', $batch);

    expect($batch->fresh()->status->code)->toBe(Status::BATCH_RECALLED);
});

it('never offers deactivate on an expired batch, which is already out of circulation', function (): void {
    $this->actingAs(batchUser());
    $batch = testStockBatch();
    $batch->update(['status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_EXPIRED)]);

    Livewire::test(ListStockBatches::class)
        ->assertTableActionHidden('deactivate', $batch)
        ->assertTableActionHidden('reactivate', $batch);
});

it('keeps a deactivated lot counted in the reconciler so --fix cannot duplicate it', function (): void {
    $this->actingAs(batchUser());
    $batch = testStockBatch();

    BranchStock::query()->updateOrCreate(
        ['branch_id' => $batch->branch_id, 'product_id' => $batch->product_id],
        ['quantity' => 5],
    );

    app(BatchService::class)->deactivate($batch);

    $result = app(BatchService::class)->reconcileQuantities(fix: true);

    expect($result['drift'])->toBe([]);
    expect(StockBatch::query()->where('product_id', $batch->product_id)->count())->toBe(1);
});
