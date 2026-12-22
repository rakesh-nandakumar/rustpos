<?php

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Returns\CreditNote;
use App\Models\Sales\Invoice;
use App\Services\CustomerCreditService;
use App\Services\CreditNoteService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
});

function testCustomer(): Customer
{
    return Customer::create([
        'business_name' => 'Test Customer '.uniqid(),
        'phone' => '0770000000',
        'is_active' => true,
    ]);
}

function createCreditNote(Customer $customer, Branch $branch, float $amount): CreditNote
{
    return CreditNote::create([
        'cn_number' => 'CN-'.uniqid(),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'amount' => $amount,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'issued_at' => now(),
    ]);
}

test('voidAndReclaim voids the credit note', function () {
    $customer = testCustomer();
    $branch = testBranch();
    $creditNote = createCreditNote($customer, $branch, 1000);

    app(CreditNoteService::class)->voidAndReclaim($creditNote, 'Test void');

    $creditNote->refresh();
    expect($creditNote->status->code)->toBe(Status::VOID);
});

test('voidAndReclaim reclaims from customer credit pool', function () {
    $customer = testCustomer();
    $branch = testBranch();
    $creditNote = createCreditNote($customer, $branch, 1000);

    // Add to credit pool
    app(CustomerCreditService::class)->credit($customer, 1000, $creditNote);

    $beforeBalance = app(CustomerCreditService::class)->balance($customer);
    expect($beforeBalance)->toBe(1000.0);

    app(CreditNoteService::class)->voidAndReclaim($creditNote, 'Test void');

    $afterBalance = app(CustomerCreditService::class)->balance($customer);
    expect($afterBalance)->toBe(0.0);
});

test('voidAndReclaim refuses when credit note has been applied', function () {
    $customer = testCustomer();
    $branch = testBranch();
    $creditNote = createCreditNote($customer, $branch, 1000);

    // Add to credit pool
    app(CustomerCreditService::class)->credit($customer, 1000, $creditNote);

    // Apply half of it
    app(CustomerCreditService::class)->debit($customer, 500, $creditNote);

    $creditNote->refresh();
    expect((float) $creditNote->applied_amount)->toBe(500.0);

    // Should refuse void
    expect(fn () => app(CreditNoteService::class)->voidAndReclaim($creditNote, 'Test void'))
        ->throws(\RuntimeException::class, 'Cannot void a credit note that has been applied');
});

test('voidAndReclaim reclaims only remaining balance when pool is drained', function () {
    $customer = testCustomer();
    $branch = testBranch();
    $creditNote = createCreditNote($customer, $branch, 1000);

    // Add to credit pool
    app(CustomerCreditService::class)->credit($customer, 1000, $creditNote);

    // Drain pool with another credit note
    $otherCN = createCreditNote($customer, $branch, 500);
    app(CustomerCreditService::class)->credit($customer, 500, $otherCN);
    app(CustomerCreditService::class)->debit($customer, 1500, $creditNote); // Drain more than CN1

    // Pool should be at 0
    expect(app(CustomerCreditService::class)->balance($customer))->toBe(0.0);

    // Should not throw, just reclaim nothing
    app(CreditNoteService::class)->voidAndReclaim($creditNote, 'Test void');

    // Pool should still be 0
    expect(app(CustomerCreditService::class)->balance($customer))->toBe(0.0);
});

test('voidAndReclaim is idempotent', function () {
    $customer = testCustomer();
    $branch = testBranch();
    $creditNote = createCreditNote($customer, $branch, 1000);

    // Add to credit pool
    app(CustomerCreditService::class)->credit($customer, 1000, $creditNote);

    app(CreditNoteService::class)->voidAndReclaim($creditNote, 'First void');

    // Should not throw on second call
    app(CreditNoteService::class)->voidAndReclaim($creditNote, 'Second void');

    $creditNote->refresh();
    expect($creditNote->status->code)->toBe(Status::VOID);
});

test('voidAndReclaim handles when pool is already at zero', function () {
    $customer = testCustomer();
    $branch = testBranch();
    $creditNote = createCreditNote($customer, $branch, 1000);

    // Add to credit pool
    app(CustomerCreditService::class)->credit($customer, 1000, $creditNote);

    // Drain it
    app(CustomerCreditService::class)->debit($customer, 1000, $creditNote);

    expect(app(CustomerCreditService::class)->balance($customer))->toBe(0.0);

    // Should not throw
    app(CreditNoteService::class)->voidAndReclaim($creditNote, 'Test void');

    expect(app(CustomerCreditService::class)->balance($customer))->toBe(0.0);
});
