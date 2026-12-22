<?php

use App\Filament\Pages\Pos;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\ReturnReason;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\CashMovement;
use App\Models\Sales\HeldSale;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\Till;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\ApprovalPasswords;
use App\Services\BatchService;
use App\Services\CashMovementService;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use App\Services\StockMovementService;
use App\Support\Invoice\InvoiceBusiness;
use App\Support\Invoice\InvoiceDocument;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Refund With Exchange at the till (App\Services\Returns\PosExchange):
 * the return is staged on the bill (quoteExchange), held with it, and booked
 * only by checkout — in the same transaction as the replacement sale.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function exchangeCashier(Branch $branch, string ...$extra): User
{
    $user = userWithPermissions('pos.access', 'pos.checkout', 'pos.cart_discount', 'pos.line_discount', 'isms_returns.create', ...$extra);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function exchangeProduct(Branch $branch, float $price, float $qty = 10): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'EXC'], ['name' => 'EXC', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Exchange item '.uniqid(),
        'sku' => 'EXC-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'is_batch_tracked' => true,
    ]);

    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: $qty, unitCost: 40,
    );
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'EXC-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $price,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    return $product;
}

function exchangeSession(Branch $branch, float $opening = 1000): PosSession
{
    $till = Till::create(['identifier' => 'EXC-'.uniqid(), 'name' => 'Exchange Till', 'branch_id' => $branch->id, 'is_active' => true]);
    session(['pos_till_id' => $till->id]);

    return app(PosSessionService::class)->open(branchId: $branch->id, tillId: $till->id, openingBalance: $opening);
}

/** Calls a POS page action the way the terminal does, with the lot the picker would send. */
function exchangeCall(string $method, mixed ...$args): mixed
{
    $instance = Livewire::test(Pos::class)->instance();

    if (in_array($method, ['completeCheckout', 'holdSale'], true) && isset($args[0]['items'])) {
        $branchId = $instance->resolveBranchId($instance->resolveActiveSession());
        $args[0]['items'] = array_map(function (array $item) use ($branchId): array {
            if (! empty($item['product_id']) && empty($item['batch_id'])) {
                $item['batch_id'] = app(BatchService::class)->sellableFor((int) $item['product_id'], $branchId)->first()?->id;
            }

            return $item;
        }, $args[0]['items']);
    }

    if ($method === 'completeCheckout') {
        $args[0]['employee_ids'] ??= [testEmployeeId()];
    }

    return $instance->{$method}(...$args);
}

function exchangeLine(Product $product, float $qty = 1, array $overrides = []): array
{
    return array_merge([
        'product_id' => $product->id, 'bundle_id' => null, 'name' => $product->name,
        'quantity' => $qty, 'price' => 0, 'vat_rate' => 0, 'batch_id' => null, 'serial_ids' => [],
        'discount_type' => null, 'discount_value' => 0,
    ], $overrides);
}

/** A paid cash sale of `$qty` × `$product`, optionally with a bill discount. */
function exchangeOriginalSale(Product $product, float $qty, float $paid, float $billDiscount = 0, array $line = []): Invoice
{
    $result = exchangeCall('completeCheckout', [
        'items' => [exchangeLine($product, $qty, $line)],
        'payments' => [['method' => 'cash', 'amount' => $paid]],
        'discount' => $billDiscount,
    ]);
    expect($result['ok'])->toBeTrue(implode(' ', $result['errors'] ?? []));

    return Invoice::latest('id')->firstOrFail();
}

function exchangeRequest(Invoice $invoice, float $qty = 1, array $overrides = []): array
{
    return array_merge([
        'request_key' => 'exchange-'.uniqid(),
        'invoice_id' => $invoice->id,
        'lines' => [['invoice_item_id' => $invoice->items()->firstOrFail()->id, 'quantity' => $qty]],
        'reason_code' => ReturnReason::query()->where('triggers_damage', false)->where('requires_note', false)->value('code'),
        'note' => null,
        'add_back_to_stock' => true,
        'in_return_box' => false,
        'stock_reason' => null,
    ], $overrides);
}

it('values an exchange at what was actually paid, discounts included, without booking anything', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    exchangeSession($branch);
    $shirt = exchangeProduct($branch, 1000);
    // 2 × 1000 less 10% on the line, less 200 off the bill: 1600 paid in all.
    $original = exchangeOriginalSale($shirt, 2, 1600, 200, ['discount_type' => 'percentage', 'discount_value' => 10]);
    expect((float) $original->net_total)->toBe(1600.0);

    $result = exchangeCall('quoteExchange', exchangeRequest($original, 1));

    expect($result['ok'])->toBeTrue()
        ->and($result['exchange']['amount'])->toBe(800.0)
        ->and($result['exchange']['invoice_number'])->toBe($original->invoice_number)
        ->and($result['exchange']['lines'][0]['amount'])->toBe(800.0)
        ->and(ReturnDoc::count())->toBe(0);
});

it('books the return and the replacement sale together, deducting the return amount', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    $session = exchangeSession($branch, 1000);
    $small = exchangeProduct($branch, 1000);
    $large = exchangeProduct($branch, 1500);
    $original = exchangeOriginalSale($small, 1, 1000);
    $stockBefore = (float) BranchStock::where('product_id', $small->id)->value('quantity');
    $drawerBefore = app(CashMovementService::class)->expectedBalance($session);

    $quote = exchangeCall('quoteExchange', exchangeRequest($original))['exchange'];
    $result = exchangeCall('completeCheckout', [
        'items' => [exchangeLine($large)],
        'payments' => [['method' => 'cash', 'amount' => 500]],
        'exchange' => $quote,
    ]);

    expect($result['ok'])->toBeTrue(implode(' ', $result['errors'] ?? []));

    $sale = Invoice::latest('id')->firstOrFail();
    $return = ReturnDoc::query()->with('refundMethod')->firstOrFail();

    // One return, linked to the replacement sale; no money left the drawer
    // for it, and only the 500 difference came in.
    expect($return->exchange_invoice_id)->toBe($sale->id)
        ->and((float) $return->refund_amount)->toBe(1000.0)
        ->and($return->refundMethod->code)->toBe('exchange')
        ->and((float) $sale->net_total)->toBe(1500.0)
        ->and((float) $sale->paid_amount)->toBe(1500.0)
        ->and((float) $sale->balance)->toBe(0.0)
        ->and((float) BranchStock::where('product_id', $small->id)->value('quantity'))->toBe($stockBefore + 1)
        ->and(app(CashMovementService::class)->expectedBalance($session))->toBe($drawerBefore + 500)
        ->and(CashMovement::where('source', CashMovement::SOURCE_REFUND)->count())->toBe(0);

    $tenders = $sale->claims()->with('transaction.method')->get()
        ->mapWithKeys(fn ($claim) => [$claim->transaction->method->code => (float) $claim->amount])->all();
    expect($tenders)->toBe(['exchange' => 1000.0, 'cash' => 500.0])
        ->and(PaymentMethod::where('code', 'exchange')->value('is_active'))->toBeTruthy();
});

it('refuses a replacement that does not cover the return amount, says how much more to buy, and books nothing', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    exchangeSession($branch);
    $item = exchangeProduct($branch, 1000);
    $cheaper = exchangeProduct($branch, 400);
    $original = exchangeOriginalSale($item, 1, 1000);
    $quote = exchangeCall('quoteExchange', exchangeRequest($original))['exchange'];

    $result = exchangeCall('completeCheckout', [
        'items' => [exchangeLine($cheaper)],
        'payments' => [],
        'exchange' => $quote,
    ]);

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'][0])->toContain('600.00 more has to be bought')
        ->and(ReturnDoc::count())->toBe(0)
        ->and(Invoice::count())->toBe(1);
});

it('takes a replacement worth exactly the return amount, with nothing to pay', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    $session = exchangeSession($branch);
    $item = exchangeProduct($branch, 1000);
    $other = exchangeProduct($branch, 1000);
    $original = exchangeOriginalSale($item, 1, 1000);
    $drawer = app(CashMovementService::class)->expectedBalance($session);
    $quote = exchangeCall('quoteExchange', exchangeRequest($original))['exchange'];

    $result = exchangeCall('completeCheckout', ['items' => [exchangeLine($other)], 'payments' => [], 'exchange' => $quote]);

    $sale = Invoice::latest('id')->firstOrFail();
    expect($result['ok'])->toBeTrue(implode(' ', $result['errors'] ?? []))
        ->and((float) $sale->balance)->toBe(0.0)
        ->and((float) ReturnDoc::firstOrFail()->exchange_cash_back)->toBe(0.0)
        ->and(app(CashMovementService::class)->expectedBalance($session))->toBe($drawer);
});

/** A 1000 return staged against a 400 replacement: [session, payload, drawer before]. */
function exchangeShortBill(Branch $branch): array
{
    $session = exchangeSession($branch);
    $original = exchangeOriginalSale(exchangeProduct($branch, 1000), 1, 1000);
    $quote = exchangeCall('quoteExchange', exchangeRequest($original))['exchange'];

    return [
        $session,
        ['items' => [exchangeLine(exchangeProduct($branch, 400))], 'payments' => [], 'exchange' => $quote],
        app(CashMovementService::class)->expectedBalance($session),
    ];
}

/** Gives someone an approval password, and has the business use them. */
function exchangeApprover(string $category, string $digits): User
{
    setTenantSettings(['pos_approval_passwords_enabled' => true]);
    $cashier = auth()->user();
    $manager = userWithPermissions('approval_passwords.create');
    test()->actingAs($manager);
    app(ApprovalPasswords::class)->create(['user_id' => $manager->id, 'category' => $category, 'password' => $digits]);
    test()->actingAs($cashier);

    return $manager;
}

it('gives the uncovered part back in cash with an approval password', function (string $category): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    [$session, $bill, $drawer] = exchangeShortBill($branch);
    $manager = exchangeApprover($category, '4321');

    expect(exchangeCall('verifyExchangeCashBack', '4321'))->toBe(['ok' => true, 'approver' => $manager->name]);

    $bill['exchange'] += ['cash_back' => 600, 'cash_back_password' => '4321'];
    $result = exchangeCall('completeCheckout', $bill);
    expect($result['ok'])->toBeTrue(implode(' ', $result['errors'] ?? []));

    $sale = Invoice::with(\App\Http\Controllers\InvoicePrintController::RELATIONS)->latest('id')->firstOrFail();
    $return = ReturnDoc::firstOrFail();
    $tenders = $sale->claims()->with('transaction.method')->get()
        ->mapWithKeys(fn ($claim) => [$claim->transaction->method->code => (float) $claim->amount])->all();

    expect($tenders)->toBe(['exchange' => 400.0])
        ->and((float) $sale->balance)->toBe(0.0)
        ->and((float) $return->refund_amount)->toBe(1000.0)
        ->and((float) $return->exchange_cash_back)->toBe(600.0)
        ->and($return->exchange_invoice_id)->toBe($sale->id)
        ->and((float) CashMovement::where('source', CashMovement::SOURCE_REFUND)->where('return_id', $return->id)->sum('amount'))->toBe(600.0)
        ->and(app(CashMovementService::class)->expectedBalance($session))->toBe($drawer - 600)
        ->and(AuditLog::where('action', 'approval_password.used')->count())->toBe(1);

    $doc = InvoiceDocument::fromInvoice($sale, InvoiceBusiness::fromSettings([]));
    expect($doc->exchange['cashBack'])->toBe(600.0)
        ->and(view('invoices.print.thermal80', ['doc' => $doc])->render())->toContain('CASH GIVEN BACK');

    // The money is out of the drawer: the sale stands as it is.
    expect(exchangeCall('amendSale', $sale->id)['ok'])->toBeFalse()
        ->and(exchangeCall('salePayment', $sale->id)['can_edit'])->toBeFalse()
        ->and(exchangeCall('updateSalePayment', $sale->id, ['payments' => [['method' => 'cash', 'amount' => 400]]])['ok'])->toBeFalse();
})->with([ApprovalPasswords::RETURN_APPROVAL, ApprovalPasswords::ADMINISTRATOR]);

it('gives no cash back without a password that approves it, or for another amount', function (array $cash, string $says): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    [$session, $bill, $drawer] = exchangeShortBill($branch);
    exchangeApprover(ApprovalPasswords::RETURN_APPROVAL, '4321');
    exchangeApprover(ApprovalPasswords::DISCOUNT, '8765');

    $bill['exchange'] += $cash;
    $result = exchangeCall('completeCheckout', $bill);

    expect($result['ok'])->toBeFalse()
        ->and($result['reason'])->toBe('exchange_cash_back')
        ->and($result['errors'][0])->toContain($says)
        ->and(ReturnDoc::count())->toBe(0)
        ->and(Invoice::count())->toBe(1)
        ->and(app(CashMovementService::class)->expectedBalance($session))->toBe($drawer);
})->with([
    'no password' => [['cash_back' => 600], 'needs a valid'],
    'a wrong password' => [['cash_back' => 600, 'cash_back_password' => '0000'], 'needs a valid'],
    'a password for something else' => [['cash_back' => 600, 'cash_back_password' => '8765'], 'cannot approve this'],
    'more than is left over' => [['cash_back' => 900, 'cash_back_password' => '4321'], 'is now 600.00'],
    'less than is left over' => [['cash_back' => 100, 'cash_back_password' => '4321'], 'is now 600.00'],
]);

it('asks for no password where the business does not use them', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    [$session, $bill, $drawer] = exchangeShortBill($branch);

    $bill['exchange'] += ['cash_back' => 600];

    expect(exchangeCall('completeCheckout', $bill)['ok'])->toBeTrue()
        ->and(app(CashMovementService::class)->expectedBalance($session))->toBe($drawer - 600);
});

it('never keeps the approval with a held bill', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    [, $bill] = exchangeShortBill($branch);

    $bill['exchange'] += ['cash_back' => 600, 'cash_back_password' => '4321'];
    expect(exchangeCall('holdSale', $bill)['ok'])->toBeTrue()
        ->and(HeldSale::firstOrFail()->exchange)->not->toHaveKeys(['cash_back', 'cash_back_password']);
});

it('never spends one return on two sales', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    exchangeSession($branch);
    $item = exchangeProduct($branch, 1000);
    $other = exchangeProduct($branch, 1500);
    $original = exchangeOriginalSale($item, 1, 1000);
    $quote = exchangeCall('quoteExchange', exchangeRequest($original))['exchange'];
    $cart = ['items' => [exchangeLine($other)], 'payments' => [['method' => 'cash', 'amount' => 500]], 'exchange' => $quote];

    expect(exchangeCall('completeCheckout', $cart)['ok'])->toBeTrue();

    // The same staged exchange again (a second held copy, a replayed request).
    $again = exchangeCall('completeCheckout', $cart);
    // A fresh request for the same goods: they have already come back.
    $fresh = exchangeCall('completeCheckout', [...$cart, 'exchange' => [...$quote, 'request_key' => 'another-key']]);

    expect($again['ok'])->toBeFalse()
        ->and($fresh['ok'])->toBeFalse()
        ->and(ReturnDoc::count())->toBe(1)
        ->and(Invoice::count())->toBe(2);
});

it('returns the same sale for a retried checkout without booking the return twice', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    exchangeSession($branch);
    $item = exchangeProduct($branch, 1000);
    $other = exchangeProduct($branch, 1500);
    $original = exchangeOriginalSale($item, 1, 1000);
    $quote = exchangeCall('quoteExchange', exchangeRequest($original))['exchange'];
    $cart = ['items' => [exchangeLine($other)], 'payments' => [['method' => 'cash', 'amount' => 500]], 'exchange' => $quote];
    $saleId = '01JF3Z8K9QW4M7T2V5X6Y8B0CD';

    $first = exchangeCall('completeCheckout', $cart, $saleId);
    $retry = exchangeCall('completeCheckout', $cart, $saleId);

    expect($first['ok'])->toBeTrue()
        ->and($retry['ok'])->toBeTrue()
        ->and($retry['receipt']['invoice_id'])->toBe($first['receipt']['invoice_id'])
        ->and(ReturnDoc::count())->toBe(1);
});

it('refuses a bill whose exchange is now worth something else', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    exchangeSession($branch);
    $item = exchangeProduct($branch, 1000);
    $other = exchangeProduct($branch, 1500);
    $original = exchangeOriginalSale($item, 1, 1000);
    $quote = exchangeCall('quoteExchange', exchangeRequest($original))['exchange'];

    $result = exchangeCall('completeCheckout', [
        'items' => [exchangeLine($other)],
        'payments' => [['method' => 'cash', 'amount' => 1000]],
        'exchange' => [...$quote, 'amount' => 500],
    ]);

    expect($result['ok'])->toBeFalse()
        ->and(implode(' ', $result['errors']))->toContain('now give back')
        ->and(ReturnDoc::count())->toBe(0);
});

it('holds an exchange with the bill and brings it back on resume', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    exchangeSession($branch);
    $item = exchangeProduct($branch, 1000);
    $other = exchangeProduct($branch, 1500);
    $original = exchangeOriginalSale($item, 1, 1000);
    $quote = exchangeCall('quoteExchange', exchangeRequest($original))['exchange'];

    $held = exchangeCall('holdSale', ['items' => [exchangeLine($other, 1, ['price' => 1500])], 'exchange' => $quote]);

    expect($held['ok'])->toBeTrue()
        ->and($held['held_sale']['exchange']['invoice_number'])->toBe($original->invoice_number)
        ->and($held['held_sale']['exchange']['amount'])->toBe(1000.0)
        ->and(ReturnDoc::count())->toBe(0);

    $resumed = exchangeCall('resumeSale', HeldSale::firstOrFail()->id);
    $exchange = $resumed['payload']['header']['exchange'];

    expect($resumed['ok'])->toBeTrue()
        ->and($exchange['invoice_id'])->toBe($original->id)
        ->and($exchange['amount'])->toBe(1000.0)
        ->and($exchange['request_key'])->toBe($quote['request_key'])
        ->and($exchange)->not->toHaveKey('error');

    $result = exchangeCall('completeCheckout', [
        'items' => [exchangeLine($other)],
        'payments' => [['method' => 'cash', 'amount' => 500]],
        'exchange' => $exchange,
    ]);
    expect($result['ok'])->toBeTrue()
        ->and(ReturnDoc::firstOrFail()->exchange_invoice_id)->toBe(Invoice::latest('id')->value('id'));
});

it('resumes a held exchange whose goods came back elsewhere with the reason it cannot go through', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    exchangeSession($branch);
    $item = exchangeProduct($branch, 1000);
    $other = exchangeProduct($branch, 1500);
    $original = exchangeOriginalSale($item, 1, 1000);
    $quote = exchangeCall('quoteExchange', exchangeRequest($original))['exchange'];
    exchangeCall('holdSale', ['items' => [exchangeLine($other, 1, ['price' => 1500])], 'exchange' => $quote]);

    // Meanwhile the same goods are refunded in cash at the counter.
    expect(exchangeCall('createReturn', [
        'invoice_id' => $original->id,
        'lines' => [['invoice_item_id' => $original->items()->first()->id, 'quantity' => 1]],
        'refund_method' => 'cash',
    ])['ok'])->toBeTrue();

    $exchange = exchangeCall('resumeSale', HeldSale::firstOrFail()->id)['payload']['header']['exchange'];

    expect($exchange['invoice_id'])->toBe($original->id)
        ->and($exchange['error'])->toContain('returned in full');
});

it('keeps an exchange off the back-office refund path', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    exchangeSession($branch);
    $item = exchangeProduct($branch, 1000);
    $original = exchangeOriginalSale($item, 1, 1000);

    $result = exchangeCall('createReturn', [
        'invoice_id' => $original->id,
        'lines' => [['invoice_item_id' => $original->items()->first()->id, 'quantity' => 1]],
        'refund_method' => 'exchange',
    ]);

    expect($result['ok'])->toBeFalse()->and(ReturnDoc::count())->toBe(0);
});

it('refunds a discounted sale at what was paid, not at the list price', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    exchangeSession($branch, 5000);
    $item = exchangeProduct($branch, 1000);
    $original = exchangeOriginalSale($item, 2, 1600, 200, ['discount_type' => 'percentage', 'discount_value' => 10]);

    $result = exchangeCall('createReturn', [
        'invoice_id' => $original->id,
        'lines' => [['invoice_item_id' => $original->items()->first()->id, 'quantity' => 1]],
        'refund_method' => 'cash',
    ]);

    expect($result['ok'])->toBeTrue()
        ->and($result['refund_amount'])->toBe(800.0)
        ->and((float) ReturnDoc::firstOrFail()->total)->toBe(800.0);
});

it('needs the return permission to sell an exchange', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    exchangeSession($branch);
    $item = exchangeProduct($branch, 1000);
    $other = exchangeProduct($branch, 1500);
    $original = exchangeOriginalSale($item, 1, 1000);
    $quote = exchangeCall('quoteExchange', exchangeRequest($original))['exchange'];

    $cashier = userWithPermissions('pos.access', 'pos.checkout');
    $cashier->warehouses()->attach($branch->id);
    $this->actingAs($cashier);

    $result = exchangeCall('completeCheckout', [
        'items' => [exchangeLine($other)],
        'payments' => [['method' => 'cash', 'amount' => 500]],
        'exchange' => $quote,
    ]);

    expect($result['ok'])->toBeFalse()->and(ReturnDoc::count())->toBe(0);
});

it('prints a compact exchange section on the exchange invoice, in 24-hour time', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    exchangeSession($branch);
    $item = exchangeProduct($branch, 1000);
    $other = exchangeProduct($branch, 1500);
    $original = exchangeOriginalSale($item, 1, 1000);
    $quote = exchangeCall('quoteExchange', exchangeRequest($original))['exchange'];
    exchangeCall('completeCheckout', [
        'items' => [exchangeLine($other)],
        'payments' => [['method' => 'cash', 'amount' => 500]],
        'exchange' => $quote,
    ]);

    $sale = Invoice::with(\App\Http\Controllers\InvoicePrintController::RELATIONS)->latest('id')->firstOrFail();
    $sale->forceFill(['created_at' => '2026-12-01 16:35:00'])->save();
    $doc = InvoiceDocument::fromInvoice($sale->refresh(), InvoiceBusiness::fromSettings([]));

    expect($doc->exchange)->not->toBeNull()
        ->and($doc->exchange['originalInvoice'])->toBe($original->invoice_number)
        ->and($doc->exchange['amount'])->toBe(1000.0)
        ->and($doc->exchange['payable'])->toBe(500.0)
        ->and($doc->exchange['returned'][0]['name'])->toBe($item->name)
        ->and($doc->exchange['replacement'][0]['name'])->toBe($other->name)
        ->and($doc->issuedAt)->toBe('01/12/2026 16:35');

    foreach (['invoices.print.thermal80', 'invoices.print.template2.thermal80', 'invoices.print.template3.thermal80', 'invoices.print.a4'] as $view) {
        $html = view($view, ['doc' => $doc])->render();
        expect($html)->toContain('data-inv-exchange')
            ->toContain($original->invoice_number)
            ->toContain('Return amount deducted')
            ->toContain('-1,000.00')
            ->toContain('500.00')
            ->not->toContain(' PM')
            ->not->toContain(' AM');
    }

    // An ordinary sale prints no exchange section.
    $plain = InvoiceDocument::fromInvoice($original->refresh()->load(\App\Http\Controllers\InvoicePrintController::RELATIONS), InvoiceBusiness::fromSettings([]));
    expect($plain->exchange)->toBeNull()
        ->and(view('invoices.print.thermal80', ['doc' => $plain])->render())->not->toContain('data-inv-exchange');
});

// ── Deleting a held sale: an Administrator password, where passwords are used ──

/** A held bill to throw away. */
function exchangeHeldBill(Branch $branch): HeldSale
{
    exchangeSession($branch);
    expect(exchangeCall('holdSale', ['items' => [exchangeLine(exchangeProduct($branch, 400))]])['ok'])->toBeTrue();

    return HeldSale::firstOrFail();
}

it('deletes a held sale only with an Administrator password, where passwords are used', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    $held = exchangeHeldBill($branch);
    $admin = exchangeApprover(ApprovalPasswords::ADMINISTRATOR, '4321');
    exchangeApprover(ApprovalPasswords::RETURN_APPROVAL, '8765');

    foreach ([null, '', '1111'] as $bad) {
        expect(exchangeCall('discardHeldSale', $held->id, $bad)['ok'])->toBeFalse();
    }

    // Someone's password, but not one that approves this.
    $wrong = exchangeCall('discardHeldSale', $held->id, '8765');
    expect($wrong['ok'])->toBeFalse()
        ->and($wrong['errors'][0])->toContain('Return approval')
        ->and($held->fresh()->status)->toBe('held');

    expect(exchangeCall('discardHeldSale', $held->id, '4321')['ok'])->toBeTrue()
        ->and($held->fresh()->status)->toBe('discarded');

    $log = AuditLog::where('action', 'held_sale.discarded')->firstOrFail();
    expect($log->context['approver'])->toBe($admin->name)
        ->and($log->context['approver_id'])->toBe($admin->id)
        ->and(\App\Models\Settings\ApprovalPassword::where('user_id', $admin->id)->first()->last_used_at)->not->toBeNull();
});

it('asks nothing to delete a held sale of whoever manages approval passwords, or where they are not used', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    $held = exchangeHeldBill($branch);

    // The business does not use approval passwords.
    expect(exchangeCall('discardHeldSale', $held->id)['ok'])->toBeTrue();

    $manager = exchangeCashier($branch, 'approval_passwords.access');
    exchangeApprover(ApprovalPasswords::ADMINISTRATOR, '4321');
    $this->actingAs($manager);
    $again = exchangeHeldBill($branch);

    expect(exchangeCall('discardHeldSale', $again->id)['ok'])->toBeTrue()
        ->and($again->fresh()->status)->toBe('discarded');
});

it('tells the till when a held sale needs a password to delete', function (): void {
    $branch = testBranch();
    $this->actingAs(exchangeCashier($branch));
    exchangeSession($branch);

    expect(Livewire::test(Pos::class)->viewData('approvalNeeded')[ApprovalPasswords::POS_HELD_SALE_DELETE] ?? null)->toBeFalse();

    exchangeApprover(ApprovalPasswords::ADMINISTRATOR, '4321');

    expect(Livewire::test(Pos::class)->viewData('approvalNeeded')[ApprovalPasswords::POS_HELD_SALE_DELETE] ?? null)->toBeTrue();
});
