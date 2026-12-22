<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Filament\Pages\Pos;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\Sales\QueuedSale;
use App\Services\InvoiceService;
use App\Services\Pos\QueuedSaleDiagnoser;
use App\Services\PosSettings;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * "Cashiers may pick any lot" (Master Control -> POS, on by default).
 *
 * A batch-tracked product can sit on the shelf as several lots at different
 * prices. The till used to let only the next lot to sell be picked (unless the
 * cashier held `inventory_batches.override`), so a second scan of the same
 * product could not be taken from the other lot and a sale could not be split
 * across lots. With the switch on - the default - the lot named on each line
 * is the cashier's choice, and everything else about it (the right branch and
 * product, an active lot, enough stock, a price) is still enforced.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    // About which sales are parked for a manager, so the server must not heal
    // them first (QueuedSaleAutoResolutionTest covers that).
    config(['pos.auto_resolve_sync_issues' => false]);
});

/**
 * A product with two priced lots: an older one (the next lot to sell) and a
 * newer one at a different price. Returns [product, older, newer].
 *
 * @return array{0: Product, 1: StockBatch, 2: StockBatch}
 */
function flTwoLots(Branch $branch, float $olderPrice = 100, float $newerPrice = 130, float $olderQty = 5, float $newerQty = 5): array
{
    $product = spStockedProduct($branch, price: $olderPrice, qty: $olderQty);
    $older = StockBatch::where('product_id', $product->id)->firstOrFail();
    StockBatch::where('id', $older->id)->update(['created_at' => now()->subDays(10)]);

    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: $newerQty,
        unitCost: 40,
    );

    $newer = StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'B-NEWER-'.uniqid(),
        'received_quantity' => $newerQty,
        'available_quantity' => $newerQty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $newerPrice,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    return [$product, $older->refresh(), $newer];
}

it('is on by default, so a cashier without the override grant can pick any lot', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    spOpenShift($branch);

    expect(app(PosSettings::class)->freeLotSelection())->toBeTrue();
    expect(Livewire::test(Pos::class)->viewData('canOverrideBatch'))->toBeTrue();
});

it('hands the terminal a locked picker only when the switch is off and the cashier has no override grant', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    spOpenShift($branch);
    setTenantSettings(['pos_free_lot_selection' => false]);

    expect(app(PosSettings::class)->freeLotSelection())->toBeFalse();
    expect(Livewire::test(Pos::class)->viewData('canOverrideBatch'))->toBeFalse();

    $this->actingAs(spCashier($branch, 'pos.access', 'pos.checkout', 'inventory_batches.override'));
    expect(Livewire::test(Pos::class)->viewData('canOverrideBatch'))->toBeTrue();
});

it('sells from the newer lot at its own price, leaving the next-to-sell lot untouched', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    [$product, $older, $newer] = flTwoLots($branch);

    $sale = spSend($this, $session, [spLine($product, qty: 2, price: 130, overrides: ['batch_id' => $newer->id])], 260);

    expect($sale->status)->toBe(QueuedSale::POSTED);

    $item = InvoiceItem::firstOrFail();
    expect((int) $item->stock_batch_id)->toBe($newer->id)
        ->and((float) $item->unit_price)->toBe(130.0)
        ->and((float) $newer->refresh()->available_quantity)->toBe(3.0)
        ->and((float) $older->refresh()->available_quantity)->toBe(5.0);
});

it('splits one sale across two lots, each line at its own lot\'s price', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    [$product, $older, $newer] = flTwoLots($branch);

    // Three from the older lot at 100, two from the newer one at 130.
    $sale = spSend($this, $session, [
        spLine($product, qty: 3, price: 100, overrides: ['batch_id' => $older->id]),
        spLine($product, qty: 2, price: 130, overrides: ['batch_id' => $newer->id]),
    ], 560);

    expect($sale->status)->toBe(QueuedSale::POSTED);

    $invoice = Invoice::firstOrFail();
    expect(InvoiceItem::where('invoice_id', $invoice->id)->count())->toBe(2)
        ->and((float) $invoice->total)->toBe(560.0)
        ->and((float) $older->refresh()->available_quantity)->toBe(2.0)
        ->and((float) $newer->refresh()->available_quantity)->toBe(3.0)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(5.0);
});

it('still refuses to take more from a lot than it holds, or from a lot with nothing left', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    [$product, $older, $newer] = flTwoLots($branch, newerQty: 2);

    // The newer lot has 2; selling 3 from it is not something free choice allows.
    $tooMany = spSend($this, $session, [spLine($product, qty: 3, price: 130, overrides: ['batch_id' => $newer->id])], 390);
    expect($tooMany->status)->toBe(QueuedSale::NEEDS_REVIEW);

    // A lot that has run dry is not sellable however it is named.
    StockBatch::where('id', $newer->id)->update(['available_quantity' => 0]);
    $empty = spSend($this, $session, [spLine($product, qty: 1, price: 130, overrides: ['batch_id' => $newer->id])], 130);
    expect($empty->status)->toBe(QueuedSale::NEEDS_REVIEW);

    expect(Invoice::count())->toBe(0)
        ->and((float) $older->refresh()->available_quantity)->toBe(5.0);
});

it('parks a sale from a non-front lot for review when the tenant insists on the next lot to sell', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    [$product, , $newer] = flTwoLots($branch);
    setTenantSettings(['pos_free_lot_selection' => false]);

    $sale = spSend($this, $session, [spLine($product, qty: 1, price: 130, overrides: ['batch_id' => $newer->id])], 130);

    expect($sale->status)->toBe(QueuedSale::NEEDS_REVIEW);

    $this->actingAs(spManager($branch));
    $diagnosis = app(QueuedSaleDiagnoser::class)->diagnose($sale);

    expect(collect($diagnosis['lines'][0]['issues'])->pluck('code')->all())->toContain('not_front_lot');
});

it('does not flag a parked sale for sitting on a non-front lot once the tenant allows picking freely', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    [$product, , $newer] = flTwoLots($branch);
    setTenantSettings(['pos_free_lot_selection' => false]);

    $sale = spSend($this, $session, [spLine($product, qty: 1, price: 130, overrides: ['batch_id' => $newer->id])], 130);
    expect($sale->status)->toBe(QueuedSale::NEEDS_REVIEW);

    // The tenant relaxes the rule while the sale waits for a manager.
    setTenantSettings(['pos_free_lot_selection' => true]);

    $this->actingAs(spManager($branch));
    $diagnosis = app(QueuedSaleDiagnoser::class)->diagnose($sale);

    expect(collect($diagnosis['lines'][0]['issues'])->pluck('code')->all())->not->toContain('not_front_lot')
        ->and($diagnosis['blocking'])->toBeFalse();
});

it('numbers the picker\'s lots in sell order across receipts and leaves out a lot with no stock', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    spOpenShift($branch);
    [$product, $older, $newer] = flTwoLots($branch);

    // A third lot that has sold out: never listed.
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'B-EMPTY-'.uniqid(),
        'received_quantity' => 4,
        'available_quantity' => 0,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 120,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $groups = Livewire::test(Pos::class)->instance()->productLots($product->id, $branch->id);
    $lots = collect($groups)->flatMap(fn (array $group) => $group['lots'])->sortBy('sell_order')->values();

    expect($lots)->toHaveCount(2)
        ->and($lots->pluck('id')->all())->toBe([$older->id, $newer->id])
        ->and($lots->pluck('sell_order')->all())->toBe([0, 1])
        ->and($lots[0]['is_fefo_front'])->toBeTrue()
        ->and($lots[1]['is_fefo_front'])->toBeFalse();
});

it('holds only till sales to their lot\'s own stock: a back-office invoice with no lot picked still falls back to the front lot as before', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    spOpenShift($branch);
    [$product, $older, $newer] = flTwoLots($branch, olderQty: 2, newerQty: 20);

    // No lot named (the back-office invoice form has no lot picker): priced and
    // drawn from the front lot for the whole quantity. Older behaviour, kept -
    // it is the till, where the cashier names the lot, that is held to it.
    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales', 'branch_id' => $branch->id, 'customer_id' => null],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 3, 'unit_price' => 100]],
    );

    expect((int) $invoice->items()->firstOrFail()->stock_batch_id)->toBe($older->id);
});
