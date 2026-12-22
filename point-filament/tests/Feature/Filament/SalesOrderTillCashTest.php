<?php

use App\Filament\Resources\SalesOrderResource\Pages\ViewSalesOrder;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderPayment;
use App\Models\User;
use App\Services\CashMovementService;
use App\Services\CurrentContext;
use App\Services\PaymentService;
use App\Services\PosSessionService;
use App\Services\SalesOrderService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Livewire\Livewire;

/**
 * Cash taken against a sales order is in the till drawer the moment it is
 * taken — not when the order is invoiced, which may be another shift or never.
 * These cover the one rule that makes "advance paid" on an order mean the same
 * as it does at the POS: every cash advance is exactly one movement on the
 * session that was open when it was received, refused when none is; and
 * conversion, edits and later payments never count that cash twice or lose it.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function tcUser(Branch $branch): User
{
    $user = userWithPermissions(
        'isms_sales_orders.access', 'isms_sales_orders.view', 'isms_sales_orders.view_all',
        'isms_sales_orders.create', 'isms_sales_orders.edit', 'isms_sales_orders.invoice',
    );
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

/** A Rs. 100 product with a priced, sellable lot of 20 at the branch. */
function tcProduct(Branch $branch): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'TC'], ['name' => 'TC', 'is_active' => true]);

    $product = Product::create([
        'name' => 'Till Cash Item '.uniqid(),
        'sku' => 'TC-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'is_batch_tracked' => true,
    ]);

    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: 20, unitCost: 40,
    );

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'TC-B-'.uniqid(),
        'received_quantity' => 20,
        'available_quantity' => 20,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 100,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    return $product;
}

/** Every ledger row a session holds, oldest first. */
function tillMovements(PosSession $session): Collection
{
    return CashMovement::where('pos_session_id', $session->id)->orderBy('id')->get();
}

/** A Rs. 400 order (4 × Rs. 100) at the branch, with the given advances. */
function tillCashOrder(Branch $branch, array $payments = []): SalesOrder
{
    $customer = Customer::create([
        'business_name' => 'Till Cash Customer '.uniqid(),
        'phone' => '0779999999',
        'is_active' => true,
    ]);

    return app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => tcProduct($branch)->id, 'quantity' => 4]],
        payments: $payments,
    );
}

// ── Taking the advance ────────────────────────────────────────────────────────

it('banks a cash advance into the current till the moment the order is taken', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $session = openTestTill($branch, openingBalance: 1000);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);

    $movements = tillMovements($session);
    expect($movements)->toHaveCount(1);
    expect($movements->first()->type)->toBe(CashMovement::IN);
    expect($movements->first()->source)->toBe(CashMovement::SOURCE_SALE);
    expect((float) $movements->first()->amount)->toBe(150.0);
    expect($movements->first()->note)->toBe("Order {$order->order_number} advance");

    // The drawer reflects it right now — not at some future conversion.
    expect(app(CashMovementService::class)->expectedBalance($session))->toBe(1150.0);
    expect(app(PosSessionService::class)->reconciliation($session->fresh())['sales_cash'])->toBe(150.0);

    // And the advance knows which drawer it went into.
    expect($order->payments->first()->cash_movement_id)->toBe($movements->first()->id);
});

it('refuses a cash advance when no till is connected on this device, leaving nothing behind', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));

    expect(fn () => tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]))
        ->toThrow(RuntimeException::class, 'No till is connected on this device');

    // The whole create rolled back with the refused cash — no half-order.
    expect(SalesOrder::count())->toBe(0);
    expect(SalesOrderPayment::count())->toBe(0);
    expect(CashMovement::count())->toBe(0);
});

it('refuses a cash advance when the connected till has no shift open', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $shift = openTestTill($branch, name: 'Front Till');
    app(PosSessionService::class)->close($shift, closingBalance: 0);

    expect(fn () => tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]))
        ->toThrow(RuntimeException::class, 'Till Front Till is connected but has no shift open');

    expect(SalesOrder::count())->toBe(0);
});

it('refuses any payment — not just cash — without a till connected', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));

    expect(fn () => tillCashOrder($branch, [['method' => PaymentMethod::CARD, 'amount' => 150, 'reference' => 'SLIP-1']]))
        ->toThrow(RuntimeException::class, 'No till is connected on this device');

    expect(SalesOrder::count())->toBe(0);
    expect(SalesOrderPayment::count())->toBe(0);
});

it('takes an order with no payment at all without needing a till', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));

    $order = tillCashOrder($branch);

    expect((float) $order->advance_paid)->toBe(0.0);
    expect(CashMovement::count())->toBe(0);
});

it('takes a non-cash advance on a connected till without touching its drawer', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $session = openTestTill($branch);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CARD, 'amount' => 150, 'reference' => 'SLIP-1']]);

    expect((float) $order->advance_paid)->toBe(150.0);
    expect($order->payments->first()->cash_movement_id)->toBeNull();
    expect(tillMovements($session))->toHaveCount(0);
    expect(app(CashMovementService::class)->expectedBalance($session))->toBe(0.0);
});

it('banks only the cash part of a split advance', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $session = openTestTill($branch);

    $order = tillCashOrder($branch, [
        ['method' => PaymentMethod::CASH, 'amount' => 100],
        ['method' => PaymentMethod::CARD, 'amount' => 200, 'reference' => 'SLIP-2'],
    ]);

    expect((float) $order->advance_paid)->toBe(300.0);
    expect(app(CashMovementService::class)->expectedBalance($session))->toBe(100.0);
    expect(tillMovements($session))->toHaveCount(1);
});

it('banks into the till connected on this device, never into another till that happens to be open', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));

    // Two tills at the branch with shifts open; this device is connected to
    // the second (openTestTill() selects the till it opens, so the second
    // call wins the session var).
    $otherSession = openTestTill($branch, name: 'Till A');
    $deviceSession = openTestTill($branch, name: 'Till B');
    expect(app(PosSessionService::class)->activeSessionForDevice()->id)->toBe($deviceSession->id);

    tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);

    expect(tillMovements($deviceSession))->toHaveCount(1);
    expect(tillMovements($otherSession))->toHaveCount(0);
});

it('refuses cash for an order at another branch than the connected till, even when that branch has a shift open', function (): void {
    $branch = testBranch();
    $otherBranch = testBranch(['name' => 'Other Branch']);
    $user = tcUser($branch);
    $user->warehouses()->attach($otherBranch->id);
    $this->actingAs($user);

    $branchSession = openTestTill($branch, name: 'Order Branch Till');
    $deviceSession = openTestTill($otherBranch, name: 'Other Branch Till');
    expect(app(PosSessionService::class)->activeSessionForDevice()->id)->toBe($deviceSession->id);

    expect(fn () => tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]))
        ->toThrow(RuntimeException::class, 'belongs to Other Branch');

    // Nothing was guessed for: neither drawer moved.
    expect(tillMovements($branchSession))->toHaveCount(0);
    expect(tillMovements($deviceSession))->toHaveCount(0);
    expect(SalesOrder::count())->toBe(0);
});

// ── Editing the order ─────────────────────────────────────────────────────────

it('does not bank an unchanged advance again when the order is edited', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $session = openTestTill($branch);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);
    $product = $order->items->first()->product;
    $movementId = $order->payments->first()->cash_movement_id;

    // The edit form resubmits every advance whether or not it changed.
    $order = app(SalesOrderService::class)->update(
        $order,
        header: ['branch_id' => $branch->id, 'customer_id' => $order->customer_id],
        lines: [['product_id' => $product->id, 'quantity' => 5]],
        payments: [['method' => PaymentMethod::CASH, 'amount' => 150, 'received_at' => now()->toDateString()]],
    );

    expect(tillMovements($session))->toHaveCount(1);
    expect(app(CashMovementService::class)->expectedBalance($session))->toBe(150.0);
    expect($order->payments)->toHaveCount(1);
    expect($order->payments->first()->cash_movement_id)->toBe($movementId);
});

it('banks a second advance added on edit and takes a removed one back out of the same open shift', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $session = openTestTill($branch);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 100]]);
    $product = $order->items->first()->product;

    // Add a second cash advance alongside the first.
    $order = app(SalesOrderService::class)->update(
        $order,
        header: ['branch_id' => $branch->id, 'customer_id' => $order->customer_id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
        payments: [
            ['method' => PaymentMethod::CASH, 'amount' => 100],
            ['method' => PaymentMethod::CASH, 'amount' => 50],
        ],
    );

    expect(tillMovements($session))->toHaveCount(2);
    expect(app(CashMovementService::class)->expectedBalance($session))->toBe(150.0);
    expect((float) $order->advance_paid)->toBe(150.0);

    // Now drop the first one. Same shift, drawer still open: the row it made
    // simply disappears, the shift reconciles as if it were never keyed.
    $order = app(SalesOrderService::class)->update(
        $order,
        header: ['branch_id' => $branch->id, 'customer_id' => $order->customer_id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
        payments: [['method' => PaymentMethod::CASH, 'amount' => 50]],
    );

    $movements = tillMovements($session);
    expect($movements)->toHaveCount(1);
    expect((float) $movements->first()->amount)->toBe(50.0);
    expect(app(CashMovementService::class)->expectedBalance($session))->toBe(50.0);
    expect((float) $order->advance_paid)->toBe(50.0);
});

it('returns a removed advance through the shift that is open now once the original shift has closed', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $firstShift = openTestTill($branch, openingBalance: 0);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);
    $product = $order->items->first()->product;

    // The shift that took the cash closes with it counted in.
    app(PosSessionService::class)->close($firstShift, closingBalance: 150);

    // Next day, a new shift; the customer changes their mind about the deposit.
    $secondShift = openTestTill($branch, openingBalance: 150);

    $order = app(SalesOrderService::class)->update(
        $order,
        header: ['branch_id' => $branch->id, 'customer_id' => $order->customer_id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
        payments: [],
    );

    // The closed shift is history and stays exactly as it was counted.
    expect(tillMovements($firstShift))->toHaveCount(1);
    expect((float) $firstShift->fresh()->closing_balance)->toBe(150.0);

    // The money left the drawer that is open now, as a refund on that shift.
    $refund = tillMovements($secondShift)->first();
    expect($refund)->not->toBeNull();
    expect($refund->type)->toBe(CashMovement::CASH_REFUND);
    expect($refund->source)->toBe(CashMovement::SOURCE_REFUND);
    expect((float) $refund->amount)->toBe(150.0);
    expect($refund->note)->toBe("Order {$order->order_number} advance returned");
    expect(app(CashMovementService::class)->expectedBalance($secondShift))->toBe(0.0);
    expect((float) $order->advance_paid)->toBe(0.0);
});

it('refuses to drop a cash advance from a closed shift while no till is open to return it from', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $shift = openTestTill($branch);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);
    $product = $order->items->first()->product;

    app(PosSessionService::class)->close($shift, closingBalance: 150);

    expect(fn () => app(SalesOrderService::class)->update(
        $order,
        header: ['branch_id' => $branch->id, 'customer_id' => $order->customer_id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
        payments: [],
    ))->toThrow(RuntimeException::class, 'has no shift open');

    // Refused whole: the advance is still on the order.
    expect($order->refresh()->payments)->toHaveCount(1);
    expect((float) $order->advance_paid)->toBe(150.0);
});

// ── Converting the order ──────────────────────────────────────────────────────

it('settles the invoice from the advance at conversion without counting the cash into the till twice', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $session = openTestTill($branch);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);
    expect(tillMovements($session))->toHaveCount(1);

    $invoice = app(SalesOrderService::class)->convertToInvoice($order);

    // The invoice's own books are settled from the advance…
    expect((float) $invoice->paid_amount)->toBe(150.0);
    expect((float) $invoice->balance)->toBe(250.0);
    expect($invoice->claims()->count())->toBe(1);

    // …but the drawer only ever saw that cash once, when it was taken.
    expect(tillMovements($session))->toHaveCount(1);
    expect(app(CashMovementService::class)->expectedBalance($session))->toBe(150.0);
    expect($invoice->pos_session_id)->toBeNull();
});

it('banks the cash once, at receipt, when the tenant auto-invoices every order', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $session = openTestTill($branch);
    setTenantSettings(['sales_order_auto_invoice' => true]);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);

    expect($order->isConverted())->toBeTrue();
    expect((float) $order->invoice->paid_amount)->toBe(150.0);
    expect(tillMovements($session))->toHaveCount(1);
    expect(app(CashMovementService::class)->expectedBalance($session))->toBe(150.0);
});

// ── Paying after conversion ───────────────────────────────────────────────────

it('settles a payment added after invoicing onto the invoice and into the till', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $session = openTestTill($branch);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);
    $invoice = app(SalesOrderService::class)->convertToInvoice($order);
    expect((float) $invoice->balance)->toBe(250.0);

    // The customer comes back and pays the rest in cash at the counter.
    Livewire::test(ViewSalesOrder::class, ['record' => $order->getKey()])
        ->callAction('addPayment', ['method' => PaymentMethod::CASH, 'amount' => 250])
        ->assertHasNoActionErrors();

    $order->refresh();
    $invoice->refresh();

    // Before: the order said "paid" while the invoice still showed 250 owing.
    expect((float) $order->advance_paid)->toBe(400.0);
    expect((float) $order->balance)->toBe(0.0);
    expect((float) $invoice->paid_amount)->toBe(400.0);
    expect((float) $invoice->balance)->toBe(0.0);
    expect($invoice->paymentStatus->code)->toBe(Status::PAID);
    expect($invoice->claims()->count())->toBe(2);

    $movements = tillMovements($session);
    expect($movements)->toHaveCount(2);
    expect((float) $movements->last()->amount)->toBe(250.0);
    expect($movements->last()->note)->toBe("Order {$order->order_number} payment ({$invoice->invoice_number})");
    expect(app(CashMovementService::class)->expectedBalance($session))->toBe(400.0);
});

it('settles a payment added on the edit form of an invoiced order onto the invoice and into the till', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $session = openTestTill($branch);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);
    $product = $order->items->first()->product;
    $invoice = app(SalesOrderService::class)->convertToInvoice($order);
    expect((float) $invoice->balance)->toBe(250.0);

    // The edit form resubmits the banked advance untouched and adds a new one.
    $order = app(SalesOrderService::class)->update(
        $order->refresh(),
        header: ['branch_id' => $branch->id, 'customer_id' => $order->customer_id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
        payments: [
            ['method' => PaymentMethod::CASH, 'amount' => 150, 'received_at' => now()->toDateString()],
            ['method' => PaymentMethod::CASH, 'amount' => 100],
        ],
    );

    $invoice->refresh();

    expect((float) $order->advance_paid)->toBe(250.0);
    expect((float) $order->balance)->toBe(150.0);
    expect((float) $invoice->paid_amount)->toBe(250.0);
    expect((float) $invoice->balance)->toBe(150.0);
    expect($invoice->paymentStatus->code)->toBe(Status::PARTIAL);
    expect($invoice->claims()->count())->toBe(2);

    // The original advance kept its ledger row; the new one made exactly one more.
    $movements = tillMovements($session);
    expect($movements)->toHaveCount(2);
    expect((float) $movements->last()->amount)->toBe(100.0);
    expect($movements->last()->note)->toBe("Order {$order->order_number} payment ({$invoice->invoice_number})");
    expect(app(CashMovementService::class)->expectedBalance($session))->toBe(250.0);
});

it('still refuses to remove or change a payment banked on the invoice from the edit form', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $session = openTestTill($branch);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);
    $product = $order->items->first()->product;
    app(SalesOrderService::class)->convertToInvoice($order);

    expect(fn () => app(SalesOrderService::class)->update(
        $order->refresh(),
        header: ['branch_id' => $branch->id, 'customer_id' => $order->customer_id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
        payments: [['method' => PaymentMethod::CASH, 'amount' => 100]],
    ))->toThrow(RuntimeException::class, 'cannot be changed or removed');

    expect($order->refresh()->payments)->toHaveCount(1);
    expect(tillMovements($session))->toHaveCount(1);
});

it('leaves the till alone when a payment is taken from the invoice page instead', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $session = openTestTill($branch);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);
    $invoice = app(SalesOrderService::class)->convertToInvoice($order);

    // Settled through the invoice's own add-payment path (ViewInvoice) —
    // the invoice books it, but the drawer is the sales order section's job.
    app(PaymentService::class)->settleInvoice($invoice, [['method' => PaymentMethod::CASH, 'amount' => 250]]);

    expect((float) $invoice->refresh()->balance)->toBe(0.0);
    expect(tillMovements($session))->toHaveCount(1);
    expect(app(CashMovementService::class)->expectedBalance($session))->toBe(150.0);
});

it('refuses a cash payment on an invoiced order when no till is open, changing neither document', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    $shift = openTestTill($branch);

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);
    $invoice = app(SalesOrderService::class)->convertToInvoice($order);

    app(PosSessionService::class)->close($shift, closingBalance: 150);

    expect(fn () => app(SalesOrderService::class)->recordPayment($order->refresh(), [
        'method' => PaymentMethod::CASH,
        'amount' => 250,
    ]))->toThrow(RuntimeException::class, 'has no shift open');

    expect((float) $order->refresh()->balance)->toBe(250.0);
    expect((float) Invoice::find($invoice->id)->balance)->toBe(250.0);
    expect($order->payments)->toHaveCount(1);
});

it('shows which till took each cash advance on the order page', function (): void {
    $branch = testBranch();
    $this->actingAs(tcUser($branch));
    openTestTill($branch, name: 'Counter Till 3');

    $order = tillCashOrder($branch, [['method' => PaymentMethod::CASH, 'amount' => 150]]);

    Livewire::test(ViewSalesOrder::class, ['record' => $order->getKey()])
        ->assertSee('Counter Till 3');
});
