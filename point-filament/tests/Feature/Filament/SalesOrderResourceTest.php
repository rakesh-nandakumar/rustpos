<?php

use App\Filament\Resources\CustomOrderResource\Pages\ListCustomOrders;
use App\Filament\Resources\SalesOrderResource;
use App\Filament\Resources\SalesOrderResource\Pages\CreateSalesOrder;
use App\Filament\Resources\SalesOrderResource\Pages\EditSalesOrder;
use App\Filament\Resources\SalesOrderResource\Pages\ListSalesOrders;
use App\Filament\Resources\SalesOrderResource\Pages\ViewSalesOrder;
use App\Mail\SalesOrderCreated;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Returns\CreditNote;
use App\Models\Sales\Invoice;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\User;
use App\Services\AppSettings;
use App\Services\BarcodeLabelService;
use App\Services\CurrentContext;
use App\Services\SalesOrderService;
use App\Services\StockMovementService;
use App\Support\WhatsApp;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * A sales order is its own document, taken before any invoice exists. These
 * tests cover the two properties that separation is for — no stock or invoice
 * until conversion, and a lifecycle of its own — plus custom (made-to-order)
 * lines, the deadline highlight, rep scoping, and the convert/cancel gates.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function soUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_sales_orders.access', 'isms_sales_orders.view', 'isms_sales_orders.view_all',
        'isms_sales_orders.create', 'isms_sales_orders.edit', 'isms_sales_orders.update_status',
        'isms_sales_orders.invoice', 'isms_sales_orders.cancel',
        'isms_custom_orders.access', 'isms_custom_orders.view_all',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function soProduct(float $salePrice = 100, bool $batchTracked = true): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'SO'], ['name' => 'SO', 'is_active' => true]);

    $product = Product::create([
        'name' => 'SO Item '.uniqid(),
        'sku' => 'SO-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        // Batch-tracked by default, matching the legacy behaviour this suite
        // was written against before is_batch_tracked existed as a switch.
        'is_batch_tracked' => $batchTracked,
    ]);
    // The product row no longer carries a price — keep the fixture's choice
    // in memory so soStock()'s lot prices itself from it (the lot IS the price).
    $product->setAttribute('sale_price', $salePrice);

    return $product;
}

function soStock(Product $product, Branch $branch, float $qty): void
{
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: $qty, unitCost: 40,
    );

    // Orders quote their prices from a sellable lot — the lot IS the price.
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'SO-B-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $product->sale_price,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

function soCustomer(?string $email = null, string $phone = '0779999999'): Customer
{
    return Customer::create([
        'business_name' => 'SO Customer '.uniqid(),
        'phone' => $phone,
        'email' => $email,
        'is_active' => true,
    ]);
}

/**
 * @param  array<int, array<string, mixed>>  $lines
 */
function makeSalesOrder(Branch $branch, ?Customer $customer = null, array $lines = [], array $header = []): SalesOrder
{
    $customer ??= soCustomer();

    if ($lines === []) {
        $product = soProduct(salePrice: 100);
        soStock($product, $branch, 20);
        $lines = [['product_id' => $product->id, 'quantity' => 2]];
    }

    return app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id] + $header,
        lines: $lines,
    );
}

/**
 * Drive the full-screen create terminal's one server boundary — the same
 * createOrder() action a real desk submits to — and return its result. This
 * exercises the exact payload contract (header + lines + advances) the Alpine
 * terminal posts.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function soCreate(Branch $branch, Customer $customer, array $lines, array $overrides = []): array
{
    $instance = Livewire::test(CreateSalesOrder::class)->instance();

    return $instance->createOrder([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'order_date' => now()->toDateString(),
        'status_code' => Status::SO_CONFIRMED,
        'items' => $lines,
        ...$overrides,
    ]);
}

// ── Listing / access ─────────────────────────────────────────────────────────

it('renders the sales order list page for a permitted user', function (): void {
    $this->actingAs(soUser(testBranch()));

    $this->get(tenantUrl('/app/sales-orders'))->assertOk();
});

it('blocks the sales order list without the access permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/sales-orders'))->assertForbidden();
});

it("hides another rep's orders from a user without view_all", function (): void {
    $branch = testBranch();
    $owner = soUser($branch, 'isms_sales_orders.access', 'isms_sales_orders.create');

    $this->actingAs($owner);
    $ownersOrder = makeSalesOrder($branch);

    $otherRep = userWithPermissions('isms_sales_orders.access');
    $otherRep->warehouses()->attach($branch->id);
    $this->actingAs($otherRep);

    Livewire::test(ListSalesOrders::class)->assertCanNotSeeTableRecords([$ownersOrder]);
});

// ── Taking an order ──────────────────────────────────────────────────────────

it('takes an order without payment and without touching stock', function (): void {
    Mail::fake();
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct(salePrice: 200);
    soStock($product, $branch, 10);
    $customer = soCustomer();

    $result = soCreate($branch, $customer, [['product_id' => $product->id, 'quantity' => 3]], [
        'deadline_date' => now()->addDays(10)->toDateString(),
    ]);

    expect($result['ok'])->toBeTrue();

    $order = SalesOrder::firstOrFail();

    expect($order->order_number)->toStartWith('SO-');
    expect((float) $order->net_total)->toBe(600.0);
    expect((float) $order->advance_paid)->toBe(0.0);
    expect($order->paymentStatus->code)->toBe(Status::UNPAID);
    expect($order->status->code)->toBe(Status::SO_CONFIRMED);
    expect($order->isConverted())->toBeFalse();

    // The whole point: nothing has left the shelf, and no invoice exists yet.
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(10.0);
    expect(Invoice::count())->toBe(0);
});

it('prices catalog lines from the catalog, not from the submitted payload', function (): void {
    Mail::fake();
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct(salePrice: 150);
    soStock($product, $branch, 10);

    $order = makeSalesOrder($branch, lines: [
        ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 1],
    ]);

    expect((float) $order->items->first()->unit_price)->toBe(150.0);
    expect((float) $order->net_total)->toBe(300.0);
});

it('requires at least one line before the order can be created', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $customer = soCustomer();

    $result = soCreate($branch, $customer, []);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'])->toContain('A sales order needs at least one line.');
    expect(SalesOrder::count())->toBe(0);
});

it('refuses a sales order for a branch the user cannot access', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct();
    soStock($product, $branch, 10);
    $customer = soCustomer();

    $foreignBranch = Branch::create(['name' => 'Other Branch', 'is_active' => true]);

    $result = soCreate($foreignBranch, $customer, [['product_id' => $product->id, 'quantity' => 1]]);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'])->toContain('Select a branch to take the order in first.');
    expect(SalesOrder::count())->toBe(0);
});

it('queues the staff and customer notification emails when an order is taken', function (): void {
    Mail::fake();
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct();
    soStock($product, $branch, 10);
    $customer = soCustomer(email: 'buyer@example.test');

    $result = soCreate($branch, $customer, [['product_id' => $product->id, 'quantity' => 1]]);

    expect($result['ok'])->toBeTrue();
    Mail::assertQueued(SalesOrderCreated::class, 2);
    Mail::assertQueued(SalesOrderCreated::class, fn ($mail) => $mail->hasTo('buyer@example.test'));
});

it('does not email the customer when they have no address on file', function (): void {
    Mail::fake();
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct();
    soStock($product, $branch, 10);
    $customer = soCustomer();

    $result = soCreate($branch, $customer, [['product_id' => $product->id, 'quantity' => 1]]);

    expect($result['ok'])->toBeTrue();
    Mail::assertQueued(SalesOrderCreated::class, 1);
});

it('still takes the order when the configured notification address is unusable', function (): void {
    Mail::fake();
    // An unfilled deployment placeholder — this used to throw an RFC 2822
    // compliance error after the order had already been committed.
    config()->set('mail.sales_notification_email', '<FILL_IN>');
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct();
    soStock($product, $branch, 10);
    $customer = soCustomer(email: 'buyer@example.test');

    $result = soCreate($branch, $customer, [['product_id' => $product->id, 'quantity' => 1]]);

    expect($result['ok'])->toBeTrue();
    expect(SalesOrder::query()->count())->toBe(1);

    // Only the customer copy goes out; the bad staff address is skipped.
    Mail::assertQueued(SalesOrderCreated::class, 1);
    Mail::assertQueued(SalesOrderCreated::class, fn ($mail) => $mail->hasTo('buyer@example.test'));
});

// ── Custom (made-to-order) lines ─────────────────────────────────────────────

it('accepts a custom line with no product and no stock', function (): void {
    Mail::fake();
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $customer = soCustomer();

    $result = soCreate($branch, $customer, [[
        'is_custom' => true,
        'product_name' => 'Two-tier birthday cake',
        'custom_description' => 'Chocolate sponge, buttercream',
        'custom_specification' => 'Name in gold: "Amara". 10 inch base.',
        'quantity' => 1,
        'unit_price' => 8500,
        'vat_rate' => 0,
    ]]);

    expect($result['ok'])->toBeTrue();

    $item = SalesOrderItem::firstOrFail();

    expect($item->is_custom)->toBeTrue();
    expect($item->product_id)->toBeNull();
    expect($item->product_name)->toBe('Two-tier birthday cake');
    expect($item->custom_specification)->toContain('Amara');
    // A custom line keeps the quoted price — there is no catalog to reprice from.
    expect((float) $item->unit_price)->toBe(8500.0);
    expect((float) $item->salesOrder->net_total)->toBe(8500.0);
});

it('lists custom lines in the custom orders grid and leaves catalog lines out', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct();
    soStock($product, $branch, 10);

    $order = makeSalesOrder($branch, lines: [
        ['product_id' => $product->id, 'quantity' => 1],
        ['is_custom' => true, 'product_name' => 'Engraved trophy', 'quantity' => 2, 'unit_price' => 3000],
    ]);

    $custom = $order->items()->where('is_custom', true)->firstOrFail();
    $catalog = $order->items()->where('is_custom', false)->firstOrFail();

    Livewire::test(ListCustomOrders::class)
        ->assertCanSeeTableRecords([$custom])
        ->assertCanNotSeeTableRecords([$catalog]);
});

it('blocks the custom orders grid without its own access permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_sales_orders.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/custom-orders'))->assertForbidden();
});

// ── Lifecycle ────────────────────────────────────────────────────────────────

it('moves an order along its own statuses', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch);

    app(SalesOrderService::class)->updateStatus($order, Status::SO_IN_PROGRESS);

    expect($order->refresh()->status->code)->toBe(Status::SO_IN_PROGRESS);
});

it('refuses to mark an order invoiced by hand', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch);

    expect(fn () => app(SalesOrderService::class)->updateStatus($order, Status::SO_INVOICED))
        ->toThrow(RuntimeException::class, 'Convert the order into an invoice');
});

it('cancels an open order and then refuses to edit or invoice it', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch);

    app(SalesOrderService::class)->cancel($order, 'Customer changed their mind');

    expect($order->refresh()->status->code)->toBe(Status::SO_CANCELLED);
    expect($order->isOpen())->toBeFalse();
    expect(fn () => app(SalesOrderService::class)->convertToInvoice($order->refresh()))
        ->toThrow(RuntimeException::class, 'cancelled');
});

it('replaces the lines wholesale on edit', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $productA = soProduct(salePrice: 100);
    $productB = soProduct(salePrice: 250);
    soStock($productA, $branch, 10);
    soStock($productB, $branch, 10);

    $order = makeSalesOrder($branch, lines: [['product_id' => $productA->id, 'quantity' => 1]]);

    app(SalesOrderService::class)->update(
        $order,
        header: ['branch_id' => $branch->id, 'customer_id' => $order->customer_id],
        lines: [['product_id' => $productB->id, 'quantity' => 2]],
    );

    $order->refresh()->load('items');

    expect($order->items)->toHaveCount(1);
    expect($order->items->first()->product_id)->toBe($productB->id);
    expect((float) $order->net_total)->toBe(500.0);
});

// ── Advances ─────────────────────────────────────────────────────────────────

it('tracks payment status separately from order status', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
        payments: [['method' => PaymentMethod::CASH, 'amount' => 150]],
    );

    // Order value 400, advance 150 — partially paid, but still only "confirmed"
    // as far as the work itself is concerned.
    expect((float) $order->advance_paid)->toBe(150.0);
    expect((float) $order->balance)->toBe(250.0);
    expect($order->paymentStatus->code)->toBe(Status::PARTIAL);
    expect($order->status->code)->toBe(Status::SO_CONFIRMED);
});

it('allows an advance equal to the order total — a fully paid order', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
        payments: [['method' => PaymentMethod::CASH, 'amount' => 400]],
    );

    expect((float) $order->advance_paid)->toBe(400.0);
    expect((float) $order->balance)->toBe(0.0);
    expect($order->paymentStatus->code)->toBe(Status::PAID);
});

it('rejects an advance payment that exceeds the order total', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    // Rs. 2000 "advance" on a Rs. 400 order must be refused at the door —
    // no invoice could ever settle the excess (overpayment is not allowed
    // anywhere in the system).
    expect(fn () => app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
        payments: [['method' => PaymentMethod::CASH, 'amount' => 2000]],
    ))->toThrow(RuntimeException::class, 'exceed the order total');

    expect(SalesOrder::count())->toBe(0);
});

it('rejects an edit that pushes advances over the revised order total', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
    );

    // Same Rs. 400 order, but now with a 500 advance claimed on update.
    expect(fn () => app(SalesOrderService::class)->update(
        $order,
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
        payments: [['method' => PaymentMethod::CASH, 'amount' => 500]],
    ))->toThrow(RuntimeException::class, 'exceed the order total');

    // The rejected update must not have persisted the bogus advance.
    expect((float) $order->refresh()->advance_paid)->toBe(0.0);
});

it('rejects a credit-note advance whose face value exceeds the order total', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    $cn = CreditNote::create([
        'cn_number' => 'CN-BIG-ADVANCE',
        'customer_id' => $customer->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'amount' => 5000,
        'issued_at' => now(),
    ]);

    expect(fn () => app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
        payments: [['method' => PaymentMethod::CREDIT, 'amount' => $cn->amount, 'credit_note_id' => $cn->id]],
    ))->toThrow(RuntimeException::class, 'exceed the order total');
});

it('records an advance from the view page with the add-payment action', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $order = makeSalesOrder($branch);

    Livewire::test(ViewSalesOrder::class, ['record' => $order->getKey()])
        ->callAction('addPayment', ['method' => PaymentMethod::CASH, 'amount' => 150]);

    $order->refresh();

    expect((float) $order->advance_paid)->toBe(150.0);
    expect((float) $order->balance)->toBe(50.0);
    expect($order->paymentStatus->code)->toBe(Status::PARTIAL);
    expect(AuditLogModel::where('action', 'sales_order.payment_added')->where('subject_id', $order->id)->exists())->toBeTrue();
});

it('refuses an add-payment advance that exceeds the outstanding balance', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $order = makeSalesOrder($branch);

    Livewire::test(ViewSalesOrder::class, ['record' => $order->getKey()])
        ->callAction('addPayment', ['method' => PaymentMethod::CASH, 'amount' => 2000])
        ->assertHasActionErrors(['amount' => 'max']);

    expect((float) $order->refresh()->advance_paid)->toBe(0.0);
});

it('refuses an add-payment advance on a closed order', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch);
    app(SalesOrderService::class)->cancel($order);

    // The action is not even offered on a cancelled order — a closed book can
    // take no more advances.
    Livewire::test(ViewSalesOrder::class, ['record' => $order->getKey()])
        ->assertActionHidden('addPayment');

    expect((float) $order->refresh()->advance_paid)->toBe(0.0);
});

it('records a cheque advance with its cheque details via the add-payment action', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $order = makeSalesOrder($branch);

    Livewire::test(ViewSalesOrder::class, ['record' => $order->getKey()])
        ->callAction('addPayment', [
            'method' => PaymentMethod::CHEQUE,
            'amount' => 200,
            'cheque_number' => 'CHQ-001',
            'cheque_bank' => 'Peoples Bank',
            'cheque_date' => now()->toDateString(),
        ]);

    $payment = $order->refresh()->payments()->first();

    expect($payment)->not->toBeNull();
    expect($payment->method)->toBe(PaymentMethod::CHEQUE);
    expect($payment->cheque_number)->toBe('CHQ-001');
    expect($payment->cheque_bank)->toBe('Peoples Bank');
});

it('requires the cheque details that the selected method mandates', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $order = makeSalesOrder($branch);

    // Cheque advances travel as pending splits at conversion, so the desk must
    // capture the number/bank/date up front — same rule as every other entry
    // point.
    Livewire::test(ViewSalesOrder::class, ['record' => $order->getKey()])
        ->callAction('addPayment', ['method' => PaymentMethod::CHEQUE, 'amount' => 100])
        ->assertHasActionErrors(['cheque_number', 'cheque_bank', 'cheque_date']);

    expect((float) $order->refresh()->advance_paid)->toBe(0.0);
});

it('enforces a custom payment method\'s required fields on an advance', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $order = makeSalesOrder($branch);

    PaymentMethod::create([
        'code' => 'payhere',
        'name' => 'PayHere',
        'requires_reference' => true,
        'is_active' => true,
        'sort_order' => 60,
        'fields' => [
            ['key' => 'approval_code', 'label' => 'Approval code', 'type' => 'text', 'required' => true],
        ],
    ]);

    Livewire::test(ViewSalesOrder::class, ['record' => $order->getKey()])
        ->callAction('addPayment', [
            'method' => 'payhere',
            'amount' => 100,
            'reference' => 'REF-88',
            'custom_fields' => ['approval_code' => 'APP-77'],
        ]);

    $payment = $order->refresh()->payments()->first();

    expect($payment)->not->toBeNull();
    expect($payment->method)->toBe('payhere');
    expect($payment->custom_fields)->toBe(['approval_code' => 'APP-77']);
    expect($payment->reference)->toBe('REF-88');
});

it('rejects a custom-method advance missing a required field', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $order = makeSalesOrder($branch);

    PaymentMethod::create([
        'code' => 'payhere',
        'name' => 'PayHere',
        'requires_reference' => true,
        'is_active' => true,
        'sort_order' => 60,
        'fields' => [
            ['key' => 'approval_code', 'label' => 'Approval code', 'type' => 'text', 'required' => true],
        ],
    ]);

    Livewire::test(ViewSalesOrder::class, ['record' => $order->getKey()])
        ->callAction('addPayment', ['method' => 'payhere', 'amount' => 100])
        ->assertHasActionErrors(['custom_fields.approval_code']);

    expect((float) $order->refresh()->advance_paid)->toBe(0.0);
});

it('refuses an advance on a payment method that has been toggled off', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $order = makeSalesOrder($branch);

    PaymentMethod::findByCode(PaymentMethod::CARD)?->update(['is_active' => false]);

    Livewire::test(ViewSalesOrder::class, ['record' => $order->getKey()])
        ->callAction('addPayment', ['method' => PaymentMethod::CARD, 'amount' => 100])
        ->assertHasActionErrors(['method']);

    expect((float) $order->refresh()->advance_paid)->toBe(0.0);
});

it('carries a custom-method advance through to the invoice split', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    PaymentMethod::create([
        'code' => 'payhere',
        'name' => 'PayHere',
        'requires_reference' => true,
        'is_active' => true,
        'sort_order' => 60,
        'fields' => [
            ['key' => 'approval_code', 'label' => 'Approval code', 'type' => 'text', 'required' => true],
        ],
    ]);

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 4]],
        payments: [[
            'method' => 'payhere',
            'amount' => 400,
            'reference' => 'REF-1',
            'custom_fields' => ['approval_code' => 'APP-77'],
        ]],
    );

    $invoice = app(SalesOrderService::class)->convertToInvoice($order);

    $claim = $invoice->claims()->first();
    expect($claim)->not->toBeNull();
    expect($claim->transaction->paymentMethod->code)->toBe('payhere');
    expect($claim->transaction->custom_fields)->toBe(['approval_code' => 'APP-77']);
    expect($claim->transaction->reference)->toBe('REF-1');
});

// ── Conversion ───────────────────────────────────────────────────────────────

it('converts an order into an invoice, deducting stock and banking advances', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [
            ['product_id' => $product->id, 'quantity' => 3],
            ['is_custom' => true, 'product_name' => 'Bespoke plaque', 'quantity' => 1, 'unit_price' => 500],
        ],
        payments: [['method' => PaymentMethod::CASH, 'amount' => 200]],
    );

    $invoice = app(SalesOrderService::class)->convertToInvoice($order);

    expect($invoice->channel)->toBe('sales_order');
    expect((float) $invoice->net_total)->toBe(800.0);
    expect((float) $invoice->paid_amount)->toBe(200.0);

    // Only the catalog line moved stock; the custom one has none to move.
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(17.0);
    expect($invoice->items()->whereNull('product_id')->count())->toBe(1);

    $order->refresh();
    expect($order->status->code)->toBe(Status::SO_INVOICED);
    expect($order->converted_invoice_id)->toBe($invoice->id);
    expect($order->isOpen())->toBeFalse();
});

it('refuses to convert the same order twice', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch);

    app(SalesOrderService::class)->convertToInvoice($order);

    expect(fn () => app(SalesOrderService::class)->convertToInvoice($order->refresh()))
        ->toThrow(RuntimeException::class, 'already been invoiced');
});

it('keeps a converted order editable but not deletable', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch);

    app(SalesOrderService::class)->convertToInvoice($order);

    // Conversion freezes conversion/payment/cancellation — isOpen() is false —
    // but the order itself stays editable, because update() resyncs its
    // invoice (SalesOrderService::update() -> InvoiceService::resyncFromSalesOrder()).
    $order->refresh();
    expect(SalesOrderResource::canEdit($order))->toBeTrue();
    expect(SalesOrderResource::canDelete($order))->toBeFalse();
});

it('hides the invoice action from a user without the invoice permission', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch, 'isms_sales_orders.access', 'isms_sales_orders.view_all', 'isms_sales_orders.create'));
    $order = makeSalesOrder($branch);

    Livewire::test(ListSalesOrders::class)
        ->assertTableActionHidden('convertToInvoice', $order);
});

it('offers the invoice action to a user who holds the permission', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch);

    Livewire::test(ListSalesOrders::class)
        ->assertTableActionVisible('convertToInvoice', $order);
});

// ── Deadline highlighting ────────────────────────────────────────────────────

it('flags a deadline inside the configured warning window as urgent', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));

    setTenantSettings(['sales_order_deadline_warning_days' => 3]);

    $dueSoon = makeSalesOrder($branch, header: ['deadline_date' => now()->addDays(2)->toDateString()]);
    $dueLater = makeSalesOrder($branch, header: ['deadline_date' => now()->addDays(30)->toDateString()]);
    $overdue = makeSalesOrder($branch, header: ['deadline_date' => now()->subDay()->toDateString()]);

    $resource = SalesOrderResource::class;

    expect($resource::deadlineColor($dueSoon, 3))->toBe('danger');
    expect($resource::deadlineColor($overdue, 3))->toBe('danger');
    expect($resource::deadlineColor($dueLater, 3))->toBe('gray');
});

it('respects a changed warning window from settings', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));

    $order = makeSalesOrder($branch, header: ['deadline_date' => now()->addDays(10)->toDateString()]);
    $resource = SalesOrderResource::class;

    expect($resource::deadlineColor($order, 3))->toBe('gray');
    expect($resource::deadlineColor($order, 14))->toBe('danger');
});

it('stops flagging the deadline once the order is closed', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch, header: ['deadline_date' => now()->subDays(5)->toDateString()]);

    expect(SalesOrderResource::deadlineColor($order, 3))->toBe('danger');

    app(SalesOrderService::class)->cancel($order);

    expect(SalesOrderResource::deadlineColor($order->refresh(), 3))->toBe('gray');
});

// ── Settings (Master Control) ────────────────────────────────────────────────

it('reads the deadline warning window from the landlord settings row', function (): void {
    // The tenant-side "Sales Order Settings" page is gone: the window, the
    // auto-invoice switch and the WhatsApp destination are configured from
    // Master Control now. The tenant app only ever reads them.
    $branch = testBranch();
    $this->actingAs(soUser($branch));

    setTenantSettings(['sales_order_deadline_warning_days' => 7]);

    expect(app(AppSettings::class)->salesOrderDeadlineWarningDays())->toBe(7);
});

it('falls back to the documented defaults when the landlord has set nothing', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));

    setTenantSettings([
        'sales_order_deadline_warning_days' => null,
        'sales_order_auto_invoice' => null,
        'sales_order_whatsapp_target' => null,
    ]);

    $settings = app(AppSettings::class);

    expect($settings->salesOrderDeadlineWarningDays())->toBe(3)
        ->and($settings->salesOrderAutoInvoice())->toBeFalse()
        ->and($settings->salesOrderWhatsappTarget())->toBeNull();
});

it('no longer serves a tenant-side sales order settings page', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_sales_orders.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/settings/sales-orders'))->assertNotFound();
});

// ── Grid rendering ───────────────────────────────────────────────────────────

/** The catalog the grid would fetch for a branch, as the browser receives it. */
function soCatalog(?int $branchId): array
{
    return Livewire::test(CreateSalesOrder::class)->instance()->salesOrderCatalog($branchId);
}

/**
 * Grants the acting user access to another branch, so a test can exercise the
 * multi-branch case: the branch select only unlocks (and only fires its change
 * event) when there is more than one branch to choose between, and the catalog
 * endpoint only serves branches the user may actually order against.
 */
function soAlsoGrant(User $user, Branch $branch): void
{
    $user->warehouses()->syncWithoutDetaching([$branch->id]);
    app(CurrentContext::class)->clearBranchCache();
}

it('serves the product grid its catalog with branch-scoped stock', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct(salePrice: 250);
    soStock($product, $branch, 7);
    $order = makeSalesOrder($branch);

    // The grid renders as an empty shell — the catalog is fetched, never
    // rendered, so an interaction that has nothing to do with it costs nothing
    // here.
    Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
        ->assertSee('fi-sales-order-grid')
        ->assertDontSee('\u0022quantity\u0022:7', escape: false);

    $catalog = soCatalog($branch->id);

    expect($catalog['ok'])->toBeTrue();
    expect(collect($catalog['products'])->firstWhere('id', $product->id))
        ->toMatchArray(['name' => $product->name, 'quantity' => 7.0]);
});

it('rescopes the grid catalog to the branch it is asked for', function (): void {
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);
    $user = soUser($branchA);
    $this->actingAs($user);
    soAlsoGrant($user, $branchB);
    $product = soProduct();
    soStock($product, $branchA, 3);
    soStock($product, $branchB, 9);

    $inA = collect(soCatalog($branchA->id)['products'])->firstWhere('id', $product->id);
    $inB = collect(soCatalog($branchB->id)['products'])->firstWhere('id', $product->id);

    expect($inA['quantity'])->toBe(3.0)
        ->and($inB['quantity'])->toBe(9.0);
});

it('serves the priced lot for the branch asked for even when the ambient context branch differs', function (): void {
    // Regression: soUser() binds CurrentContext to the branch it's given (as
    // login/till binding does for a real session); picking a *different*
    // branch on the order form used to silently lose the price, because
    // BatchService::priceRangesFor()/frontLotId() ANDed the explicit branch
    // against BranchScope's ambient one instead of bypassing it (unlike
    // sellableFor()).
    //
    // Asserted against the fetched payload because that payload IS the
    // add-to-cart contract: the grid resolves the lot from `products[].lots`
    // with no round trip (see the view's addToCart), so a lot missing here is
    // a product that cannot be ordered, not merely one shown without a price.
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);
    $user = soUser($branchA);
    $this->actingAs($user);
    soAlsoGrant($user, $branchB);
    $product = soProduct(salePrice: 180);
    soStock($product, $branchB, 5);

    // Ambient branch A has never received it: no lot, so nothing to sell.
    $inA = collect(soCatalog($branchA->id)['products'])->firstWhere('id', $product->id);
    expect($inA['lot_count'])->toBe(0)
        ->and($inA['lots'])->toBe([]);

    // Branch B has, at 180 — asking for it must bring the lot with it.
    $inB = collect(soCatalog($branchB->id)['products'])->firstWhere('id', $product->id);
    expect($inB['lot_count'])->toBe(1)
        ->and($inB['lots'][0]['price'])->toBe(180.0);
});

it('refuses to serve a catalog for a branch the user cannot access', function (): void {
    // The grid only ever asks for a branch its own (already scoped) picker
    // offered, so this is the backstop for a hand-crafted call.
    $mine = testBranch(['name' => 'Mine']);
    $theirs = testBranch(['name' => 'Theirs']);
    $this->actingAs(soUser($mine));
    $product = soProduct(salePrice: 500);
    soStock($product, $theirs, 10);

    $result = soCatalog($theirs->id);

    expect($result['ok'])->toBeFalse()
        ->and($result['products'])->toBe([])
        ->and($result['branchId'])->toBeNull();
});

it('serves nothing at all when no branch is asked for', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    soStock(soProduct(salePrice: 100), $branch, 4);

    // Nothing is priced without a branch, so the grid shows the pick-a-branch
    // prompt rather than a wall of unpriced cards.
    expect(soCatalog(null)['products'])->toBe([]);
});

it('exposes each product barcode in the catalog payload, alongside its sku', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct(salePrice: 250);
    Product::where('id', $product->id)->update(['barcode' => '9781234567897']);
    soStock($product, $branch, 5);

    $entry = collect(soCatalog($branch->id)['products'])->firstWhere('id', $product->id);

    expect($entry['sku'])->toBe($product->sku)
        ->and($entry['barcode'])->toBe('9781234567897');
});

it('resolves a scanned label into an order line through the shared trait endpoint', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct(salePrice: 300);
    $lot = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'SO-LBL-1', 'available_quantity' => 10, 'received_quantity' => 10,
        'sale_price' => 300, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'stock_batch_id' => $lot->id,
        'product_serial_id' => null, 'quantity' => 2, 'unit_id' => $product->base_unit_id,
    ]);

    $result = Livewire::test(CreateSalesOrder::class)->instance()->resolveScan($label->code, $branch->id);

    expect($result['ok'])->toBeTrue()
        ->and($result['product_id'])->toBe($product->id)
        ->and($result['lot']['id'])->toBe($lot->id);
});

it('keeps the create terminal — and so its scan/catalog endpoints — behind the create permission', function (): void {
    // resolveScan(), salesOrderCatalog() and customerContext() each carry
    // their own abort_unless() now (defence against a direct Livewire method
    // call on a stale component snapshot), on top of this page-level gate.
    // Livewire::test()->instance() swallows a mount-time abort silently
    // rather than surfacing it as a catchable exception, which makes the
    // inner checks impractical to isolate from this one in a Pest test — so
    // this asserts the request-level guarantee that actually matters: no
    // permission, no terminal, no matter which of the three endpoints on it
    // a crafted request tries to reach.
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/sales-orders/create'))->assertForbidden();
});

it('serves the same scan endpoint from the edit form, not only the create terminal', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch);
    $product = soProduct(salePrice: 150);
    $lot = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'SO-LBL-2', 'available_quantity' => 10, 'received_quantity' => 10,
        'sale_price' => 150, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    $label = app(BarcodeLabelService::class)->create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'stock_batch_id' => $lot->id,
        'product_serial_id' => null, 'quantity' => 1, 'unit_id' => $product->base_unit_id,
    ]);

    $result = Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
        ->instance()->resolveScan($label->code, $branch->id);

    expect($result['ok'])->toBeTrue()->and($result['product_id'])->toBe($product->id);
});

it('gates customerContext on the same permission mount() already requires', function (): void {
    // customerContext() feeds the create terminal's credit-note advance
    // picker with a named customer's issued notes — a data leak if it were
    // reachable by anyone who could merely view the module. Its own
    // abort_unless() checks the identical permission mount() does
    // (SalesOrderResource::canCreate()), which is deliberately redundant: it
    // is what stops a direct Livewire method call from reaching the data
    // even via a component snapshot minted before mount()'s check ran. That
    // redundancy also means a user who fails mount() never gets a live
    // instance to call it on at all, so the only thing this test can show
    // black-box is the authorized path still works.
    $branch = testBranch();
    $customer = soCustomer();
    CreditNote::create([
        'customer_id' => $customer->id, 'cn_number' => 'CN-CTX-1', 'amount' => 500,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'issued_at' => now(),
    ]);
    $this->actingAs(soUser($branch));

    $context = Livewire::test(CreateSalesOrder::class)->instance()->customerContext($customer->id);

    expect(collect($context['credit_notes'])->pluck('cn_number'))->toContain('CN-CTX-1');
});

it('isolates the grid from Livewire morphs and reads the form branch locally', function (): void {
    // The three halves of the guard that lets add-to-cart skip the server.
    //
    // wire:ignore + a stable key: the server renders no catalog, so Livewire
    // must never morph this subtree — a morph would wipe the fetched products
    // out from under Alpine. The branch-keyed teardown this replaced is now
    // done by loadCatalog() refetching per branch instead.
    //
    // $wire.get on the branch field's state path: a synchronous read of the
    // snapshot the browser already holds, used to ignore clicks while a
    // catalog fetch is in flight. It must name the path that actually exists;
    // a renamed or misderived path reads as "no branch picked" and the grid
    // would go quiet for good.
    //
    // The fetch itself: without it the grid never receives a catalog at all.
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch);

    $html = Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
        ->html();

    expect($html)
        ->toContain('wire:ignore')
        ->toContain('wire:key="sales-order-grid"')
        ->toContain("\$wire.get('data.branch_id')")
        ->toContain('$wire.salesOrderCatalog(');
});

it('announces a branch change to the grid so it refetches', function (): void {
    // The grid is wire:ignore'd and cannot see a re-render, so the branch
    // select has to tell it. Without this event a rep who switches branch
    // keeps quoting from the previous branch's lots.
    $branchA = testBranch(['name' => 'Branch A']);
    $branchB = testBranch(['name' => 'Branch B']);
    $user = soUser($branchA);
    $this->actingAs($user);
    soAlsoGrant($user, $branchB);
    $order = makeSalesOrder($branchA);

    Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
        ->set('data.branch_id', $branchB->id)
        ->assertDispatched('sales-order-branch-changed', branchId: $branchB->id);
});

it('keeps the grid Alpine component intact and serves every sellable lot', function (): void {
    // Regression: a raw double quote inside the double-quoted x-data
    // attribute truncated the component at the HTML parser, dumping the rest
    // of the Alpine JS as visible text on the page. The toast text is
    // entity-escaped so the attribute survives end to end, and the cart
    // contract keyed on (product, lot) is present inside it.
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct(salePrice: 250);
    $activeStatusId = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE);
    foreach ([
        ['SO-LOT-ONE', 250],
        ['SO-LOT-TWO', 220],
    ] as [$number, $price]) {
        StockBatch::create([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'internal_batch_number' => $number,
            'received_quantity' => 5,
            'available_quantity' => 5,
            'reserved_quantity' => 0,
            'damaged_quantity' => 0,
            'sale_price' => $price,
            'batch_cost' => 40,
            'status_id' => $activeStatusId,
        ]);
    }
    $order = makeSalesOrder($branch);

    $html = Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
        ->assertSee('fi-sales-order-grid')
        ->html();

    // The full x-data attribute must survive: it opens on the grid div and
    // closes on the grid's own class — no stray quote may truncate it early.
    expect(preg_match('/x-data="(.*?)"\s+\{\{--/s', $html, $m) === 1 || preg_match('/x-data="(.*?)"\s+class="fi-sales-order-grid/s', $html, $m) === 1)->toBeTrue();
    expect($m[1])
        ->toContain('formatQtyWithUnit') // a late marker: the component must not end early
        ->toContain('lineFor') // (product, lot) cart identity — multi-lot lines
        // No raw double quote may appear inside the attribute — that is what
        // truncated it at the parser. (The escaped `&quot;${` this used to
        // also assert belonged to the "No price on file" toast, which is gone:
        // an unpriced product is quoted now rather than refused.)
        ->not->toContain('"${');

    // Both sellable lots reach the picker through the fetched catalog.
    $lots = collect(soCatalog($branch->id)['products'])
        ->firstWhere('id', $product->id)['lots'];

    expect(collect($lots)->pluck('batch')->all())
        ->toContain('SO-LOT-ONE')
        ->toContain('SO-LOT-TWO');
});

// ── Terminal rendering ───────────────────────────────────────────────────────

it('rehydrates an existing order into the edit form', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch, lines: [
        ['is_custom' => true, 'product_name' => 'Engraved trophy', 'quantity' => 2, 'unit_price' => 3000],
    ]);

    Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()])
        ->assertFormSet(fn (array $state): bool => $state['items'][0]['product_name'] === 'Engraved trophy'
            && $state['items'][0]['is_custom'] === true);
});

it('renders the order terminal with branch-scoped catalog stock', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct(salePrice: 250);
    soStock($product, $branch, 7);
    soCustomer();

    $products = Livewire::test(CreateSalesOrder::class)->viewData('products');

    expect($products)->toHaveLength(1);
    expect($products[0])->toMatchArray([
        'id' => $product->id,
        'quantity' => 7.0,
        'name' => $product->name,
    ]);
    expect($products[0]['lots'][0]['price'])->toBe(250.0);
});

it('auto-selects the sole branch and lists every sellable lot in the payload', function (): void {
    // The terminal selects the only accessible branch automatically (no
    // blocking picker), and both received consignments are on the payload for
    // the lot picker — the desk never round-trips to the server to quote.
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $product = soProduct(salePrice: 250);
    $activeStatusId = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE);
    foreach ([
        ['SO-LOT-ONE', 250],
        ['SO-LOT-TWO', 220],
    ] as [$number, $price]) {
        StockBatch::create([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'internal_batch_number' => $number,
            'received_quantity' => 5,
            'available_quantity' => 5,
            'reserved_quantity' => 0,
            'damaged_quantity' => 0,
            'sale_price' => $price,
            'batch_cost' => 40,
            'status_id' => $activeStatusId,
        ]);
    }

    $page = Livewire::test(CreateSalesOrder::class);

    expect($page->viewData('branchRequired'))->toBeFalse();
    expect($page->viewData('selectedBranchId'))->toBe($branch->id);
    expect($page->viewData('products')[0]['lots'])->toHaveCount(2);
});

it('keeps the terminal Alpine component intact', function (): void {
    // Regression: a raw double quote inside the double-quoted x-data
    // attribute truncated the grid's component at the HTML parser, dumping the
    // rest of the Alpine JS as visible text on the page. The terminal must
    // survive the same inspection: x-data opens on its root and closes on the
    // root's own class — no stray quote may truncate it early — and the
    // Alpine component (in the @script block) is present whole on the real
    // page render (Livewire pushes @script bodies to the layout, outside the
    // component's own html()).
    $branch = testBranch();
    $this->actingAs(soUser($branch));

    $html = Livewire::test(CreateSalesOrder::class)->html();

    expect(preg_match('/x-data="(.*?)"\s+class="fi-pos fi-create-sales-order/s', $html, $m))->toBe(1);
    expect($m[1])
        ->toContain('salesOrderTerminal')
        ->not->toContain('"${'); // the no-lot notification is entity-escaped, never a raw quote

    $response = $this->get(tenantUrl('/app/sales-orders/create'));
    $page = $response->getContent();
    // Livewire ships @script bodies inside the wire:effects attribute, JSON-
    // and HTML-escaped — quotes show up as &#039; / &quot; there.
    expect($page)
        ->toContain('Alpine.data(&#039;salesOrderTerminal&#039;')
        ->toContain('formatQtyWithUnit') // a late marker: the component must not end early
        ->toContain('cartPayload'); // the createOrder payload contract is present
});

// ── WhatsApp ─────────────────────────────────────────────────────────────────

it('builds a WhatsApp message carrying the whole order', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $customer = soCustomer();
    $order = makeSalesOrder($branch, $customer, [
        ['is_custom' => true, 'product_name' => 'Engraved trophy', 'quantity' => 2, 'unit_price' => 3000,
            'custom_specification' => 'Gold plate, 30cm, "Best Team 2026"'],
    ], ['deadline_date' => now()->addDays(5)->toDateString()]);

    $message = app(SalesOrderService::class)->whatsappMessage($order->refresh());

    expect($message)
        ->toContain($order->order_number)
        ->toContain($customer->business_name)
        ->toContain('Engraved trophy')
        // The workshop needs the customer's exact words, not just a line total.
        ->toContain('Gold plate, 30cm')
        ->toContain($order->deadline_date->format('Y-m-d'))
        ->toContain('Total:');
});

it('hides the WhatsApp button when no destination is configured', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch);

    setTenantSettings(['sales_order_whatsapp_target' => null]);

    expect(app(SalesOrderService::class)->whatsappLink($order))->toBeNull();
});

it('pre-fills the order into a one-to-one chat link', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch);

    setTenantSettings(['sales_order_whatsapp_target' => '0771234567']);

    $link = app(SalesOrderService::class)->whatsappLink($order);

    expect($link)->toStartWith('https://wa.me/94771234567?text=')
        ->and(rawurldecode($link))->toContain($order->order_number);
});

it('opens a group invite without a message, because WhatsApp cannot pre-fill one', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $order = makeSalesOrder($branch);

    setTenantSettings(['sales_order_whatsapp_target' => 'https://chat.whatsapp.com/AbCdEfGhIjK']);

    $settings = app(AppSettings::class);

    expect(app(SalesOrderService::class)->whatsappLink($order))
        ->toBe('https://chat.whatsapp.com/AbCdEfGhIjK')
        ->and($settings->salesOrderWhatsappIsGroup())->toBeTrue();
});

it('rejects a WhatsApp destination that is neither a number nor a link', function (): void {
    expect(WhatsApp::linkForTarget('not a phone', 'hi'))->toBeNull()
        ->and(WhatsApp::linkForTarget('123', 'hi'))->toBeNull();
});

// ── Credit notes as a tender ─────────────────────────────────────────────────

it('takes a part-payment from a credit note and leaves the rest on the note', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    $cn = CreditNote::create([
        'cn_number' => 'CN-SO-PARTIAL',
        'customer_id' => $customer->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'amount' => 500,
        'issued_at' => now(),
    ]);

    // A Rs. 800 order, settling Rs. 200 of it from a Rs. 500 note. The desk
    // chooses the amount — it is not forced to spend the whole note.
    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 8]],
        payments: [['method' => PaymentMethod::CREDIT, 'amount' => 200, 'credit_note_id' => $cn->id]],
    );

    expect((float) $order->net_total)->toBe(800.0)
        ->and((float) $order->advance_paid)->toBe(200.0)
        ->and((float) $order->balance)->toBe(600.0);

    // The note is only drawn down for real at conversion, so it is untouched
    // and still spendable at its full value while the order is open.
    expect($cn->refresh()->remainingAmount())->toBe(500.0);
});

it('refuses a credit-note advance larger than what the note has left', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    openTestTill($branch);
    $product = soProduct(salePrice: 100);
    soStock($product, $branch, 20);
    $customer = soCustomer();

    $cn = CreditNote::create([
        'cn_number' => 'CN-SO-SPENT',
        'customer_id' => $customer->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'amount' => 500,
        // Rs. 450 of it is already gone; only Rs. 50 remains to spend.
        'applied_amount' => 450,
        'issued_at' => now(),
    ]);

    expect(fn () => app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'quantity' => 8]],
        payments: [['method' => PaymentMethod::CREDIT, 'amount' => 300, 'credit_note_id' => $cn->id]],
    ))->toThrow(RuntimeException::class, 'only has Rs. 50.00 left');
});

it('offers a part-used note at what is left on it, not its face value', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $customer = soCustomer();

    $cn = CreditNote::create([
        'cn_number' => 'CN-SO-LABEL',
        'customer_id' => $customer->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'amount' => 500,
        'applied_amount' => 200,
        'issued_at' => now(),
    ]);

    $options = SalesOrderResource::issuedCreditNoteOptions($customer->id);

    expect($options[$cn->id])->toContain('300.00')
        ->and($options[$cn->id])->toContain('left of');
});

it('stops offering a note once it is fully spent', function (): void {
    $branch = testBranch();
    $this->actingAs(soUser($branch));
    $customer = soCustomer();

    $spent = CreditNote::create([
        'cn_number' => 'CN-SO-USED-UP',
        'customer_id' => $customer->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'amount' => 500,
        'applied_amount' => 500,
        'issued_at' => now(),
    ]);

    expect(SalesOrderResource::issuedCreditNoteOptions($customer->id))->not->toHaveKey($spent->id);
});
