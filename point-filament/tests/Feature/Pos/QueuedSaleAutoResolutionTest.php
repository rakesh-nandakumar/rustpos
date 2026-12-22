<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Filament\Pages\Pos;
use App\Models\AuditLog as AuditLogModel;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Invoice;
use App\Models\Sales\QueuedSale;
use App\Services\Pos\QueuedSaleAutoResolver;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Till sales the server refuses only because its books were out of step with
 * what happened at the till are posted by the server itself: no manager is
 * asked, and none is paged. What is a decision (a discount beyond the cashier's
 * limit, a price far from the receipt) still waits for a manager.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    config(['pos.auto_resolve_sync_issues' => true]);
});

it('posts the second sale itself when two tills sold the last unit', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $manager = spManager($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch, 50);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    $line = spLine($product, qty: 1, price: 100);

    $first = spSend($this, $session, [$line], 100);
    $second = spSend($this, $session, [$line], 100)->refresh();

    expect($first->status)->toBe(QueuedSale::POSTED)
        ->and($second->status)->toBe(QueuedSale::RESOLVED)
        ->and($second->invoice_id)->not->toBeNull()
        // No manager did it, and the row says so.
        ->and($second->resolved_by)->toBeNull()
        ->and($second->resolution['automatic'])->toBeTrue()
        ->and($second->error)->toBeNull()
        ->and(Invoice::count())->toBe(2)
        ->and(StockAdjustment::count())->toBe(1)
        ->and(StockAdjustment::first()->note)->toContain('Offline sale sync correction')
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(0.0)
        // Its cash is in the drawer like the other sale's.
        ->and((float) CashMovement::where('pos_session_id', $session->id)->where('source', CashMovement::SOURCE_SALE)->sum('amount'))->toBe(200.0)
        ->and(AuditLogModel::where('action', 'queued_sale.auto_resolved')->count())->toBe(1)
        // Nobody was paged about something that needed no decision.
        ->and($manager->fresh()->notifications->count())->toBe(0)
        ->and(QueuedSale::query()->needingReview()->count())->toBe(0);
});

it('opens a lot itself for a product the branch never received', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $main = MainCategory::firstOrCreate(['sort_code' => 'SYN'], ['name' => 'Sync', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Never received '.uniqid(),
        'sku' => 'NRV-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => 0,
        'is_batch_tracked' => true,
    ]);

    $sale = spSend($this, $session, [spLine($product, qty: 2, price: 100)], 200)->refresh();
    $lot = StockBatch::where('product_id', $product->id)->sole();

    expect($sale->status)->toBe(QueuedSale::RESOLVED)
        ->and((float) $lot->sale_price)->toBe(100.0)
        ->and((float) $lot->available_quantity)->toBe(0.0)
        ->and(Invoice::count())->toBe(1);
});

it('sells from the next lot when the lot the sale named is no longer there', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 5);
    $named = StockBatch::where('product_id', $product->id)->sole();
    $line = spLine($product, qty: 1, price: 100);

    $other = StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'B-OTHER-'.uniqid(),
        'received_quantity' => 5,
        'available_quantity' => 5,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 100,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    // The lot the till named was switched off before the sale reached the server.
    $named->update(['status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_INACTIVE)]);

    $sale = spSend($this, $session, [$line], 100)->refresh();

    expect($sale->status)->toBe(QueuedSale::RESOLVED)
        ->and((float) $other->refresh()->available_quantity)->toBe(4.0)
        ->and((float) $named->refresh()->available_quantity)->toBe(5.0)
        ->and(StockAdjustment::count())->toBe(0);
});

it('honours a small price move itself, so the invoice is what the customer paid', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 104, qty: 10);

    // Quoted 100 when the till loaded; the lot now says 104 (a 3.8 % move).
    $sale = spSend($this, $session, [spLine($product, qty: 1, price: 100)], 100)->refresh();
    $invoice = Invoice::sole();

    expect($sale->status)->toBe(QueuedSale::RESOLVED)
        ->and((float) $invoice->net_total)->toBe(100.0)
        ->and((float) $invoice->paid_amount)->toBe(100.0)
        ->and($sale->resolution['overrides']['honour_receipt_total'])->toBeTrue();
});

it('honours a receipt above the system price whatever the gap, as it costs the business nothing', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 50, qty: 10);

    // The customer paid 100 for a lot that now says 50 (a 100 % gap, the dear way).
    $sale = spSend($this, $session, [spLine($product, qty: 1, price: 100)], 100)->refresh();
    $invoice = Invoice::sole();

    expect($sale->status)->toBe(QueuedSale::RESOLVED)
        ->and((float) $invoice->net_total)->toBe(50.0)
        ->and($invoice->note)->toContain('charged 50')
        // The drawer physically took 100: 50 as the sale, 50 noted for refund.
        ->and((float) CashMovement::where('pos_session_id', $session->id)->where('type', CashMovement::IN)->sum('amount'))->toBe(100.0);
});

it('leaves a receipt far below the system price for a manager', function (): void {
    $branch = testBranch();
    $manager = spManager($branch);
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 120, qty: 10);

    // Quoted 100 against a lot that says 120: a 17 % gap is not drift.
    $sale = spSend($this, $session, [spLine($product, qty: 1, price: 100)], 100)->refresh();

    expect($sale->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and($sale->reason_code)->toBe('price_changed')
        ->and($sale->error)->toContain('differs from the')
        ->and(Invoice::count())->toBe(0)
        ->and(StockAdjustment::count())->toBe(0)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(10.0)
        // And the managers are told, as before.
        ->and($manager->fresh()->notifications->count())->toBe(1);
});

it('leaves a discount the cashier was not allowed to give for a manager', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch, 'pos.access', 'pos.checkout'));
    $session = spOpenShift($branch);
    // Also short of stock, which alone would be fixed: the discount is not.
    $product = spStockedProduct($branch, price: 100, qty: 0);
    $line = spLine($product, qty: 1, price: 100, overrides: ['discount_type' => 'fixed', 'discount_value' => 10]);

    $sale = spSend($this, $session, [$line], 90)->refresh();

    expect($sale->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and($sale->reason_code)->toBe('permission')
        ->and(Invoice::count())->toBe(0)
        ->and(StockAdjustment::count())->toBe(0);
});

it('leaves a sale for a shift that closed before it arrived for a manager', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 0);
    $session->update(['cashier_closed_at' => now()]);

    $sale = spSend($this, $session, [spLine($product, qty: 1, price: 100)], 100)->refresh();

    expect($sale->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and(Invoice::count())->toBe(0);
});

it('does nothing when switched off, so every refused sale waits for a manager as before', function (): void {
    config(['pos.auto_resolve_sync_issues' => false]);

    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    $line = spLine($product, qty: 1, price: 100);

    spSend($this, $session, [$line], 100);
    $second = spSend($this, $session, [$line], 100)->refresh();

    expect($second->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and(Invoice::count())->toBe(1);
});

it('posts a shift\'s waiting sales when the Close Till dialog asks for its figures', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch, 50);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    $line = spLine($product, qty: 1, price: 100);

    // Parked before the switch was on, as the two in the field were.
    config(['pos.auto_resolve_sync_issues' => false]);
    spSend($this, $session, [$line], 100);
    $parked = spSend($this, $session, [$line], 100);
    expect($parked->refresh()->status)->toBe(QueuedSale::NEEDS_REVIEW);

    config(['pos.auto_resolve_sync_issues' => true]);
    $result = spPos()->sessionReconciliation();

    expect($result['ok'])->toBeTrue()
        ->and($result['reconciliation']['sync_issues'])->toBe([])
        ->and($parked->refresh()->status)->toBe(QueuedSale::RESOLVED)
        ->and(Invoice::count())->toBe(2);
});

it('closes the till without a manager when its waiting sales only need the books put right', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch, 50);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    $line = spLine($product, qty: 1, price: 100);

    config(['pos.auto_resolve_sync_issues' => false]);
    spSend($this, $session, [$line], 100);
    $parked = spSend($this, $session, [$line], 100);

    config(['pos.auto_resolve_sync_issues' => true]);
    $result = Livewire::test(Pos::class)->instance()->closeSession(null);

    expect($result['ok'])->toBeTrue()
        ->and($parked->refresh()->status)->toBe(QueuedSale::RESOLVED)
        ->and(Invoice::count())->toBe(2)
        // The drawer was counted against both sales' cash: opening 50 + 100 + 100.
        ->and((float) $session->refresh()->closing_balance)->toBe(250.0)
        ->and((float) $session->variance)->toBe(0.0);
});

it('settles only the sales of the shift it is asked about', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $mine = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    $line = spLine($product, qty: 1, price: 100);

    config(['pos.auto_resolve_sync_issues' => false]);
    spSend($this, $mine, [$line], 100);
    $parked = spSend($this, $mine, [$line], 100);
    config(['pos.auto_resolve_sync_issues' => true]);

    expect(app(QueuedSaleAutoResolver::class)->settleSession((int) $mine->id + 999))->toBe(0)
        ->and($parked->refresh()->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and(app(QueuedSaleAutoResolver::class)->settleSession((int) $mine->id))->toBe(1)
        ->and($parked->refresh()->status)->toBe(QueuedSale::RESOLVED);
});
