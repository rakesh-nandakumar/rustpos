<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Exceptions\CheckoutRejected;
use App\Models\AuditLog as AuditLogModel;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Invoice;
use App\Models\Sales\QueuedSale;
use App\Services\Pos\QueuedSaleDiagnoser;
use App\Services\Pos\QueuedSaleResolver;
use App\Services\PosSessionService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

/**
 * A manager fixing the till sales the server refused. The customer has already
 * left with the goods and a receipt, so what is tested is that each fix makes
 * the BOOKS match what happened at the till — and that a fix which cannot work
 * changes nothing at all.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    // About what a manager does with a parked sale, so the server must not
    // heal it first (QueuedSaleAutoResolutionTest covers that).
    config(['pos.auto_resolve_sync_issues' => false]);
});

/** Rings up the last unit twice from two "tills"; returns [posted, parked]. */
function spLastUnitTwice($test, $branch, $cashier, $session, $product): array
{
    $line = spLine($product, qty: 1, price: 100);

    $first = spSend($test, $session, [$line], 100);
    $second = spSend($test, $session, [$line], 100);

    return [$first, $second];
}

it('adds the missing stock and posts the sale the second till made', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch, 50);
    $product = spStockedProduct($branch, price: 100, qty: 1);

    [$first, $parked] = spLastUnitTwice($this, $branch, $cashier, $session, $product);

    expect($first->status)->toBe(QueuedSale::POSTED)
        ->and($parked->status)->toBe(QueuedSale::NEEDS_REVIEW);

    $manager = spManager($branch);
    $this->actingAs($manager);

    $diagnosis = app(QueuedSaleDiagnoser::class)->diagnose($parked);
    expect($diagnosis['blocking'])->toBeTrue()
        ->and($diagnosis['shortfalls'])->toBe([0 => 1.0]);

    $invoice = app(QueuedSaleResolver::class)->resolve($parked, $manager, [
        'fix_stock' => true,
        'note' => 'Stock count was out; second till did sell it.',
    ]);

    $parked->refresh();

    expect($parked->status)->toBe(QueuedSale::RESOLVED)
        ->and($parked->invoice_id)->toBe($invoice->id)
        ->and($parked->resolved_by)->toBe($manager->id)
        ->and($invoice->created_by)->toBe($cashier->id)
        ->and($invoice->uuid)->toBe($parked->uuid)
        ->and((float) $invoice->paid_amount)->toBe(100.0)
        ->and(Invoice::count())->toBe(2)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(0.0)
        ->and(StockAdjustment::count())->toBe(1)
        ->and(StockAdjustment::first()->note)->toContain('Offline sale sync correction')
        ->and((float) CashMovement::where('pos_session_id', $session->id)->where('source', CashMovement::SOURCE_SALE)->sum('amount'))->toBe(200.0)
        ->and(AuditLogModel::where('action', 'queued_sale.resolved')->count())->toBe(1);
});

it('will not resolve the same sale twice', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    [, $parked] = spLastUnitTwice($this, $branch, $cashier, $session, $product);

    $manager = spManager($branch);
    $this->actingAs($manager);
    $resolver = app(QueuedSaleResolver::class);

    $resolver->resolve($parked, $manager, ['fix_stock' => true, 'note' => 'first time']);

    expect(fn () => $resolver->resolve($parked->refresh(), $manager, ['fix_stock' => true, 'note' => 'again']))
        ->toThrow(RuntimeException::class, 'not waiting for review');

    expect(Invoice::count())->toBe(2)->and(StockAdjustment::count())->toBe(1);
});

it('changes nothing when the fix cannot work', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    [, $parked] = spLastUnitTwice($this, $branch, $cashier, $session, $product);

    $manager = spManager($branch);
    $this->actingAs($manager);

    // The manager does not tick "add the missing stock", so there is still
    // nothing to sell and the sale is refused again.
    expect(fn () => app(QueuedSaleResolver::class)->resolve($parked, $manager, ['note' => 'tried without stock']))
        ->toThrow(RuntimeException::class);

    $parked->refresh();

    expect($parked->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and($parked->invoice_id)->toBeNull()
        ->and($parked->error)->not->toBeNull()
        ->and(Invoice::count())->toBe(1)
        ->and(StockAdjustment::count())->toBe(0)
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(0.0);
});

it('rolls the stock correction back if the sale still cannot be posted', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    [, $parked] = spLastUnitTwice($this, $branch, $cashier, $session, $product);

    // Something else is wrong with the sale too: its payment method is gone.
    $payload = $parked->payload;
    $payload['payments'][0]['method'] = 'cheque';
    $parked->update(['payload' => $payload]);
    PaymentMethod::where('code', 'cheque')->update(['is_active' => false]);

    $manager = spManager($branch);
    $this->actingAs($manager);

    expect(fn () => app(QueuedSaleResolver::class)->resolve($parked, $manager, ['fix_stock' => true, 'note' => 'fix stock']))
        ->toThrow(CheckoutRejected::class);

    // The stock was corrected inside the same transaction, so it is undone too.
    expect(StockAdjustment::count())->toBe(0)
        ->and((float) StockBatch::where('product_id', $product->id)->value('available_quantity'))->toBe(0.0)
        ->and($parked->refresh()->status)->toBe(QueuedSale::NEEDS_REVIEW);
});

/** A product nobody has received at any branch: no lot, no stock, no price on file. */
function spNeverReceivedProduct(): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'SYN'], ['name' => 'Sync', 'is_active' => true]);

    return Product::create([
        'name' => 'Never received '.uniqid(),
        'sku' => 'NRV-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => 0,
        'is_batch_tracked' => true,
    ]);
}

it('opens a lot and adds the stock for a product the branch never received', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch, 50);
    $product = spNeverReceivedProduct();

    // The till rang it up and the customer left; the server has no lot to sell it from.
    $parked = spSend($this, $session, [spLine($product, qty: 2, price: 100)], 200);

    expect($parked->status)->toBe(QueuedSale::NEEDS_REVIEW)
        ->and(StockBatch::where('product_id', $product->id)->count())->toBe(0);

    $manager = spManager($branch);
    $this->actingAs($manager);

    $diagnosis = app(QueuedSaleDiagnoser::class)->diagnose($parked);
    expect($diagnosis['shortfalls'])->toBe([0 => 2.0]);

    $invoice = app(QueuedSaleResolver::class)->resolve($parked, $manager, [
        'fix_stock' => true,
        'note' => 'Never received at this branch; the customer already left with it.',
    ]);

    $lot = StockBatch::where('product_id', $product->id)->sole();

    expect($parked->refresh()->status)->toBe(QueuedSale::RESOLVED)
        ->and($parked->invoice_id)->toBe($invoice->id)
        ->and((int) $lot->branch_id)->toBe($branch->id)
        ->and($lot->isActive())->toBeTrue()
        // Priced at what the customer paid, as nothing else is on file.
        ->and((float) $lot->sale_price)->toBe(100.0)
        // The two units added were the two sold: the lot ends empty, never below.
        ->and((float) $lot->available_quantity)->toBe(0.0)
        ->and((float) $lot->received_quantity)->toBe(0.0)
        ->and(StockAdjustment::count())->toBe(1)
        ->and(StockAdjustment::first()->note)->toContain('Offline sale sync correction')
        ->and((float) $invoice->paid_amount)->toBe(200.0);
});

it('does not open a second lot beside a product\'s switched-off one', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 5);
    $parked = spSend($this, $session, [spLine($product, qty: 1, price: 100)], 100);

    // The one lot is switched off after the till rang the sale up.
    StockBatch::where('product_id', $product->id)->update(['status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_INACTIVE)]);
    $parked->update(['status' => QueuedSale::NEEDS_REVIEW, 'reason_code' => CheckoutRejected::LOT, 'error' => 'lot gone']);

    $manager = spManager($branch);
    $this->actingAs($manager);

    expect(fn () => app(QueuedSaleResolver::class)->resolve($parked->refresh(), $manager, ['fix_stock' => true, 'note' => 'try to fix']))
        ->toThrow(CheckoutRejected::class, 'switched off or expired');

    expect(StockBatch::where('product_id', $product->id)->count())->toBe(1)
        ->and(StockAdjustment::count())->toBe(0)
        ->and($parked->refresh()->status)->toBe(QueuedSale::NEEDS_REVIEW);
});

it('puts the missing stock in a new lot when the manager gives its expiry date', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 5);

    // Its one lot is switched off before the sale reaches the server.
    $old = StockBatch::where('product_id', $product->id)->sole();
    $old->update(['status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_INACTIVE)]);
    $parked = spSend($this, $session, [spLine($product, qty: 1, price: 100)], 100);
    expect($parked->status)->toBe(QueuedSale::NEEDS_REVIEW);

    $manager = spManager($branch);
    $this->actingAs($manager);
    $expiry = now()->addYear()->toDateString();

    app(QueuedSaleResolver::class)->resolve($parked->refresh(), $manager, [
        'fix_stock' => true, 'new_lot_expiry_dates' => [0 => $expiry], 'note' => 'sold from a new delivery',
    ]);

    $new = StockBatch::where('product_id', $product->id)->whereKeyNot($old->id)->sole();

    expect($parked->refresh()->status)->toBe(QueuedSale::RESOLVED)
        ->and($new->expiry_date->toDateString())->toBe($expiry)
        ->and((float) $new->sale_price)->toBe(100.0)
        ->and((float) $new->available_quantity)->toBe(0.0)
        ->and($old->refresh()->isActive())->toBeFalse();
});

it('honours the receipt total when the system price is higher, as a discount', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 120, qty: 10);

    // Quoted 100 at the till; the lot now says 120.
    $parked = spSend($this, $session, [spLine($product, qty: 1, price: 100)], 100);
    expect($parked->status)->toBe(QueuedSale::NEEDS_REVIEW)->and($parked->reason_code)->toBe('price_changed');

    $manager = spManager($branch);
    $this->actingAs($manager);

    $invoice = app(QueuedSaleResolver::class)->resolve($parked, $manager, ['note' => 'Customer was quoted 100.']);

    expect((float) $invoice->net_total)->toBe(100.0)
        ->and((float) $invoice->paid_amount)->toBe(100.0)
        ->and((float) $invoice->balance)->toBe(0.0)
        ->and((float) $invoice->discount)->toBe(20.0)
        ->and($invoice->note)->toContain('Price adjustment');
});

it('honours the receipt total when the system price is lower, banking the excess cash', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 80, qty: 10);

    // The customer paid 100; the lot now says 80.
    $parked = spSend($this, $session, [spLine($product, qty: 1, price: 100)], 100);
    expect($parked->status)->toBe(QueuedSale::NEEDS_REVIEW);

    $manager = spManager($branch);
    $this->actingAs($manager);

    $invoice = app(QueuedSaleResolver::class)->resolve($parked, $manager, ['note' => 'Price was dropped while offline.']);

    expect((float) $invoice->net_total)->toBe(80.0)
        ->and((float) $invoice->paid_amount)->toBe(80.0)
        ->and($invoice->note)->toContain('charged 20');

    // The drawer physically took 100: 80 as the sale, 20 as the price difference.
    $drawer = (float) CashMovement::where('pos_session_id', $session->id)->where('type', CashMovement::IN)->sum('amount');
    expect($drawer)->toBe(100.0);
});

it('posts a sale whose shift was closed without banking its cash into that drawer', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $body = spEnvelope($session, [spLine($product)], 100);

    app(PosSessionService::class)->close($session, 0.0);
    $parked = spSend($this, $session, [spLine($product)], 100, ['sale_id' => $body['sale_id']]);
    expect($parked->reason_code)->toBe('session');

    $manager = spManager($branch);
    $this->actingAs($manager);

    $invoice = app(QueuedSaleResolver::class)->resolve($parked, $manager, ['note' => 'Shift was already closed.']);

    expect($invoice->pos_session_id)->toBeNull()
        ->and($invoice->till_id)->toBe($session->till_id)
        ->and(CashMovement::where('pos_session_id', $session->id)->where('source', CashMovement::SOURCE_SALE)->count())->toBe(0);
});

it('lets a manager approve a discount the cashier was not allowed to give', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch, 'pos.access', 'pos.checkout');
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10);
    $line = spLine($product, qty: 1, price: 100, overrides: ['discount_type' => 'fixed', 'discount_value' => 10]);

    $parked = spSend($this, $session, [$line], 90);
    expect($parked->status)->toBe(QueuedSale::NEEDS_REVIEW)->and($parked->reason_code)->toBe('permission');

    $manager = spManager($branch);
    $this->actingAs($manager);

    // Without the manager's approval it is refused again.
    expect(fn () => app(QueuedSaleResolver::class)->resolve($parked, $manager, ['note' => 'no approval']))
        ->toThrow(CheckoutRejected::class);
    expect($parked->refresh()->status)->toBe(QueuedSale::NEEDS_REVIEW);

    $invoice = app(QueuedSaleResolver::class)->resolve($parked, $manager, [
        'skip_discount_permissions' => true,
        'note' => 'Approved the 10 off.',
    ]);

    expect((float) $invoice->net_total)->toBe(90.0)->and($parked->refresh()->status)->toBe(QueuedSale::RESOLVED);
});

it('retries a sale once the cause has been fixed elsewhere', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    [, $parked] = spLastUnitTwice($this, $branch, $cashier, $session, $product);

    $manager = spManager($branch);
    $this->actingAs($manager);

    // Still out of stock: a retry parks it again, without a second alert storm.
    $again = app(QueuedSaleResolver::class)->retry($parked, $manager);
    expect($again->status)->toBe(QueuedSale::NEEDS_REVIEW)->and($again->attempts)->toBe(2);

    // A late GRN tops the lot up.
    $lot = StockBatch::where('product_id', $product->id)->firstOrFail();
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: 5, unitCost: 40, stockBatchId: $lot->id,
    );
    $lot->update(['available_quantity' => 5]);

    $posted = app(QueuedSaleResolver::class)->retry($again, $manager);

    expect($posted->status)->toBe(QueuedSale::POSTED)->and($posted->invoice_id)->not->toBeNull();
});

it('voids a sale with a reason and touches nothing else', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    [, $parked] = spLastUnitTwice($this, $branch, $cashier, $session, $product);

    $manager = spManager($branch);
    $this->actingAs($manager);

    expect(fn () => app(QueuedSaleResolver::class)->void($parked, $manager, 'x'))->toThrow(CheckoutRejected::class);

    app(QueuedSaleResolver::class)->void($parked, $manager, 'Customer brought the goods back.');

    $parked->refresh();

    expect($parked->status)->toBe(QueuedSale::VOIDED)
        ->and($parked->void_reason)->toBe('Customer brought the goods back.')
        ->and($parked->resolved_by)->toBe($manager->id)
        ->and(Invoice::count())->toBe(1)
        ->and(StockAdjustment::count())->toBe(0)
        ->and(AuditLogModel::where('action', 'queued_sale.voided')->count())->toBe(1);

    expect(fn () => app(QueuedSaleResolver::class)->void($parked, $manager, 'again'))->toThrow(RuntimeException::class);
});

it('refuses a user who holds no resolution permission', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 1);
    [, $parked] = spLastUnitTwice($this, $branch, $cashier, $session, $product);

    $viewer = spManager($branch, 'pos_sync_issues.access');
    $this->actingAs($viewer);

    foreach ([
        fn () => app(QueuedSaleResolver::class)->retry($parked, $viewer),
        fn () => app(QueuedSaleResolver::class)->resolve($parked, $viewer, ['note' => 'sneaky']),
        fn () => app(QueuedSaleResolver::class)->void($parked, $viewer, 'sneaky'),
    ] as $attempt) {
        expect($attempt)->toThrow(CheckoutRejected::class, 'permission');
    }

    expect($parked->refresh()->status)->toBe(QueuedSale::NEEDS_REVIEW)->and(Invoice::count())->toBe(1);
});

it('describes what is wrong with each line of a parked sale', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, price: 120, qty: 10);
    $parked = spSend($this, $session, [spLine($product, qty: 2, price: 100)], 200);

    $diagnosis = app(QueuedSaleDiagnoser::class)->diagnose($parked);
    $line = $diagnosis['lines'][0];

    expect($line['issues'])->toHaveCount(1)
        ->and($line['issues'][0]['code'])->toBe('price_changed')
        ->and($line['price_delta'])->toBe(20.0)
        ->and($line['lots'])->toHaveCount(1)
        ->and($line['shortfall'])->toBe(0.0)
        ->and($diagnosis['session']['state'])->toBe('open');
});
