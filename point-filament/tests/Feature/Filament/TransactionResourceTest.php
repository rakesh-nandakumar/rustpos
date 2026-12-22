<?php

use App\Filament\Resources\TransactionResource\Pages\CreateTransaction;
use App\Filament\Resources\TransactionResource\Pages\ListTransactions;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Customers\CustomerCreditBalance;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Returns\CreditNote;
use App\Models\Sales\Invoice;
use App\Models\Sales\Transaction;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 6 (docs/migration-plan.md) — ported from Isms\TransactionController +
 * PaymentService. Covers the create-with-allocations flow (leftover → credit
 * note), the pending → approved → utilized / rejected cheque lifecycle through
 * the row actions, the delete recompute, and the ownership-scoped list + CSV
 * export gate.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function transactionUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_transactions.access', 'isms_transactions.view', 'isms_transactions.view_all',
        'isms_transactions.create', 'isms_transactions.approve', 'isms_transactions.reject',
        'isms_transactions.export', 'isms_transactions.delete',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function transactionProduct(): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'TXN'], ['name' => 'TXN', 'is_active' => true]);

    return Product::create([
        'name' => 'Txn Product '.uniqid(),
        'sku' => 'TXN-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 100,
    ]);
}

function transactionCustomer(): Customer
{
    return Customer::create([
        'business_name' => 'Txn Customer '.uniqid(),
        'phone' => '0762222222',
        'is_active' => true,
    ]);
}

/**
 * An unpaid invoice, created through InvoiceService so numbering/balances are real.
 */
function unpaidTransactionInvoice(Branch $branch, Product $product, Customer $customer, float $price = 100): Invoice
{
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: 50, unitCost: 40,
    );

    // The lot IS the price: InvoiceService reprices from the sellable lot.
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'TXN-B-'.uniqid(),
        'received_quantity' => 50,
        'available_quantity' => 50,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $price,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    return app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => $price]],
    );
}

it('renders the transactions list page for a permitted user', function (): void {
    $this->actingAs(transactionUser(testBranch()));

    $this->get(tenantUrl('/app/transactions'))->assertOk();
});

it('blocks the transactions list without the access permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/transactions'))->assertForbidden();
});

it('creates a transaction, settles the allocated invoice, and credits the leftover', function (): void {
    $branch = testBranch();
    $this->actingAs(transactionUser($branch));
    $product = transactionProduct();
    $customer = transactionCustomer();
    $invoice = unpaidTransactionInvoice($branch, $product, $customer, price: 100);
    $cash = PaymentMethod::findByCode(PaymentMethod::CASH);

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'payment_method_id' => $cash->id,
            'amount' => 150,
            'invoice_allocations' => [
                ['invoice_id' => $invoice->id, 'amount' => 100],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect((float) $invoice->fresh()->balance)->toBe(0.0);

    $txn = Transaction::where('customer_id', $customer->id)->first();
    expect($txn)->not->toBeNull();
    expect((float) $txn->used_amount)->toBe(100.0);

    // Leftover 50 becomes exactly ONE credit note + ONE credit-balance entry.
    $cns = CreditNote::where('customer_id', $customer->id)->get();
    expect($cns)->toHaveCount(1);
    expect((float) $cns->first()->amount)->toBe(50.0);
    expect((float) CustomerCreditBalance::where('customer_id', $customer->id)->value('balance'))->toBe(50.0);
});

it('approves a pending cheque and applies it to the invoice paid amount', function (): void {
    $branch = testBranch();
    $this->actingAs(transactionUser($branch));
    $product = transactionProduct();
    $customer = transactionCustomer();
    $invoice = unpaidTransactionInvoice($branch, $product, $customer, price: 100);
    $cheque = PaymentMethod::findByCode(PaymentMethod::CHEQUE);

    $txn = app(PaymentService::class)->createAllocatedTransaction(
        data: [
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'payment_method_id' => $cheque->id,
            'amount' => 100,
            'cheque_number' => 'CHQ-0',
            'cheque_bank' => 'NDB',
            'cheque_date' => now()->addWeek()->toDateString(),
        ],
        allocations: [['invoice_id' => $invoice->id, 'amount' => 100]],
    );

    expect($txn->status?->code)->toBe(Status::PENDING);
    expect((float) $invoice->fresh()->paid_amount)->toBe(0.0);

    Livewire::test(ListTransactions::class)
        ->callTableAction('approve', $txn);

    $txn->refresh();
    expect($txn->status?->code)->toBe(Status::UTILIZED);
    expect((float) $invoice->fresh()->paid_amount)->toBe(100.0);
    expect((float) $invoice->fresh()->balance)->toBe(0.0);
});

it('rejects a pending cheque and adds nothing to the invoice paid amount', function (): void {
    $branch = testBranch();
    $this->actingAs(transactionUser($branch));
    $product = transactionProduct();
    $customer = transactionCustomer();
    $invoice = unpaidTransactionInvoice($branch, $product, $customer, price: 100);
    $cheque = PaymentMethod::findByCode(PaymentMethod::CHEQUE);

    $txn = app(PaymentService::class)->createAllocatedTransaction(
        data: [
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'payment_method_id' => $cheque->id,
            'amount' => 100,
            'cheque_number' => 'CHQ-1',
            'cheque_bank' => 'NDB',
            'cheque_date' => now()->addWeek()->toDateString(),
        ],
        allocations: [['invoice_id' => $invoice->id, 'amount' => 100]],
    );

    Livewire::test(ListTransactions::class)
        ->callTableAction('reject', $txn, data: ['reason' => 'Bounced']);

    $txn->refresh();
    expect($txn->status?->code)->toBe(Status::REJECTED);
    expect((float) $invoice->fresh()->paid_amount)->toBe(0.0);
    expect((float) $invoice->fresh()->balance)->toBe(100.0);
});

it('reverts a confirmed instrument back to pending and undoes the paid amount', function (): void {
    $branch = testBranch();
    $this->actingAs(transactionUser($branch));
    $product = transactionProduct();
    $customer = transactionCustomer();
    $invoice = unpaidTransactionInvoice($branch, $product, $customer, price: 100);
    $cheque = PaymentMethod::findByCode(PaymentMethod::CHEQUE);

    $txn = app(PaymentService::class)->createAllocatedTransaction(
        data: [
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'payment_method_id' => $cheque->id,
            'amount' => 100,
            'cheque_number' => 'CHQ-2',
            'cheque_bank' => 'NDB',
            'cheque_date' => now()->addWeek()->toDateString(),
        ],
        allocations: [['invoice_id' => $invoice->id, 'amount' => 100]],
    );

    app(PaymentService::class)->approveTransaction($txn);
    expect((float) $invoice->fresh()->paid_amount)->toBe(100.0);

    Livewire::test(ListTransactions::class)
        ->callTableAction('revert', $txn);

    $txn->refresh();
    expect($txn->status?->code)->toBe(Status::PENDING);
    expect((float) $invoice->fresh()->paid_amount)->toBe(0.0);
    expect((float) $invoice->fresh()->balance)->toBe(100.0);
});

it('deletes a transaction and recomputes the claimed invoice balance', function (): void {
    $branch = testBranch();
    $this->actingAs(transactionUser($branch));
    $product = transactionProduct();
    $customer = transactionCustomer();
    $invoice = unpaidTransactionInvoice($branch, $product, $customer, price: 100);
    $cash = PaymentMethod::findByCode(PaymentMethod::CASH);

    $txn = app(PaymentService::class)->createAllocatedTransaction(
        data: [
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'payment_method_id' => $cash->id,
            'amount' => 100,
        ],
        allocations: [['invoice_id' => $invoice->id, 'amount' => 100]],
    );

    Livewire::test(ListTransactions::class)
        ->callTableAction('delete', $txn);

    expect(Transaction::withTrashed()->find($txn->id))->not->toBeNull();
    expect((float) $invoice->fresh()->paid_amount)->toBe(0.0);
    expect((float) $invoice->fresh()->balance)->toBe(100.0);
});

it('shows a transaction detail page with the cheque section for cheque payments', function (): void {
    $branch = testBranch();
    $this->actingAs(transactionUser($branch));
    $customer = transactionCustomer();

    $txn = app(PaymentService::class)->createStandalone([
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'payment_method' => PaymentMethod::CHEQUE,
        'amount' => 100,
        'cheque_number' => 'CHQ-3',
        'cheque_bank' => 'NDB',
        'cheque_date' => now()->addWeek()->toDateString(),
    ]);

    $this->get(tenantUrl('/app/transactions/'.$txn->id))
        ->assertOk()
        ->assertSee('CHQ-3');
});

it('exports the transactions CSV only for a user holding the export permission', function (): void {
    $branch = testBranch();
    $product = transactionProduct();
    $customer = transactionCustomer();

    app(PaymentService::class)->createStandalone([
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'payment_method' => PaymentMethod::CASH,
        'amount' => 100,
    ]);

    // With export permission: the streamed CSV is returned.
    $this->actingAs(transactionUser($branch, 'isms_transactions.access', 'isms_transactions.view_all', 'isms_transactions.export'));
    $response = Livewire::test(ListTransactions::class)->instance()->exportCsv();

    expect($response)->toBeInstanceOf(StreamedResponse::class);

    // Without export permission: aborts 403.
    $this->actingAs(transactionUser($branch, 'isms_transactions.access', 'isms_transactions.view_all'));
    expect(fn () => Livewire::test(ListTransactions::class)->instance()->exportCsv())
        ->toThrow(HttpException::class);
});
