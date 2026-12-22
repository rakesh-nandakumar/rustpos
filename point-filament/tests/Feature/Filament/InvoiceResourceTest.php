<?php

use App\Exceptions\StockReferenceException;
use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\InvoiceResource\Pages\CreateLegacyInvoice;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Filament\Resources\TAInvoiceResource\Pages\ListTAInvoices;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Customers\Customer;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\InvoiceReversalReason;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Returns\CreditNote;
use App\Models\Sales\Invoice;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\CustomerCreditService;
use App\Services\InvoiceService;
use App\Services\LegacyInvoiceCatalogue;
use App\Services\StockMovementService;
use App\Services\Tenancy\TenantProvisioner;
use App\Support\Invoice\InvoiceBusiness;
use App\Support\Invoice\InvoiceDocument;
use Database\Seeders\InvoiceReversalReasonSeeder;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 5 (docs/migration-plan.md) — ported from Isms\InvoiceController +
 * InvoiceService. Covers checkout totals, catalog repricing, ownership
 * scoping (isms_invoices.view_all), credit-note application, payment
 * recording, order-status transitions, legacy entry, and delete-with-reversal.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

/**
 * Invoice is BranchScoped: bind ONE branch and reuse it everywhere, per the
 * Decisions Log #24 gotcha (a second testBranch() silently hides rows).
 */
function invoiceUser(Branch $branch, string ...$extraPermissions): User
{
    $user = userWithPermissions(
        'isms_invoices.access', 'isms_invoices.view', 'isms_invoices.view_all',
        'isms_invoices.create', 'isms_invoices.edit', 'isms_invoices.delete',
        'isms_invoices.add_payment', 'isms_invoices.update_order_status',
        'isms_invoices.discount',
        ...$extraPermissions,
    );
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function invoiceProduct(float $salePrice = 100, float $vatRate = 0): Product
{
    $main = MainCategory::firstOrCreate(
        ['sort_code' => 'GEN'],
        ['name' => 'General', 'is_active' => true],
    );

    $product = Product::create([
        'name' => 'Widget '.uniqid(),
        'sku' => 'GEN-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => $vatRate,
    ]);
    // The product row no longer carries a price — keep the fixture's choice
    // in memory so stockUp()'s lot prices itself from it (the lot IS the price).
    $product->setAttribute('sale_price', $salePrice);

    return $product;
}

function stockUp(Product $product, Branch $branch, float $quantity): void
{
    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: $quantity,
        unitCost: 50,
    );

    // Checkout prices from a sellable lot — the lot IS the price.
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'INV-B-'.uniqid(),
        'received_quantity' => $quantity,
        'available_quantity' => $quantity,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $product->sale_price,
        'batch_cost' => 50,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

function invoiceCustomer(): Customer
{
    // customers.phone is NOT NULL in the schema — always supply one.
    return Customer::create([
        'business_name' => 'Acme Ltd '.uniqid(),
        'phone' => '0770000000',
        'is_active' => true,
    ]);
}

it('renders the invoice list page for a permitted user', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));

    $this->get(tenantUrl('/app/invoices'))->assertOk();
});

it('refreshes both invoice lists after a new invoice is created or marked TA', function (): void {
    $branch = testBranch();
    currentTestTenant()->update(['is_ta_enabled' => true]);
    $this->actingAs(invoiceUser($branch, 'isms_ta_invoices.access', 'isms_ta_invoices.view', 'isms_ta_invoices.view_all'));
    $product = invoiceProduct();
    stockUp($product, $branch, 10);

    $normalList = Livewire::test(ListInvoices::class)->assertSeeHtml('wire:poll.5s.keep-alive');
    $taList = Livewire::test(ListTAInvoices::class)->assertSeeHtml('wire:poll.5s.keep-alive');

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
    );

    $normalList->call('$refresh')->assertCanSeeTableRecords([$invoice]);
    $taList->call('$refresh')->assertCanNotSeeTableRecords([$invoice]);

    $invoice->update(['is_ta_invoice' => true]);

    $normalList->call('$refresh')->assertCanNotSeeTableRecords([$invoice]);
    $taList->call('$refresh')->assertCanSeeTableRecords([$invoice]);
});

it('creates an invoice through the checkout form, deducting stock and computing totals', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 100, vatRate: 10);
    stockUp($product, $branch, 20);
    $customer = invoiceCustomer();
    // VAT is off by default per tenant (Master Control → Invoice) — this test
    // is specifically about the VAT arithmetic, so it switches it on.
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], ['invoice_vat_enabled' => true]);
    $tenant->unsetRelation('settingsRow');

    Livewire::test(CreateInvoice::class)
        ->fillForm([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'discount' => 0,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 100, 'vat_rate' => 10],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::firstOrFail();

    expect($invoice->channel)->toBe('sales_order');
    expect((float) $invoice->subtotal)->toBe(300.0);
    expect((float) $invoice->vat_total)->toBe(30.0);
    expect((float) $invoice->net_total)->toBe(330.0);
    expect((float) $invoice->balance)->toBe(330.0);
    expect($invoice->paymentStatus->code)->toBe(Status::UNPAID);
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(17.0);
});

it('reprices a tampered unit_price from the catalog instead of trusting the client', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    // Catalog says 100; the submitted line claims 1.
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 10);
    $customer = invoiceCustomer();

    Livewire::test(CreateInvoice::class)
        ->fillForm([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 1, 'vat_rate' => 0],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::firstOrFail();

    expect((float) $invoice->net_total)->toBe(200.0);
    expect((float) $invoice->items()->first()->unit_price)->toBe(100.0);
});

it('settles the invoice fully when payment splits cover the total', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 50);
    stockUp($product, $branch, 10);
    $customer = invoiceCustomer();

    Livewire::test(CreateInvoice::class)
        ->fillForm([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'items' => [['product_id' => $product->id, 'quantity' => 4, 'unit_price' => 50, 'vat_rate' => 0]],
            'payments' => [
                ['method' => 'cash', 'amount' => 100],
                ['method' => 'card', 'amount' => 100],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::firstOrFail();

    expect((float) $invoice->net_total)->toBe(200.0);
    expect((float) $invoice->paid_amount)->toBe(200.0);
    expect((float) $invoice->balance)->toBe(0.0);
    expect($invoice->paymentStatus->code)->toBe(Status::PAID);
});

it('rejects a checkout that would take stock negative', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct();
    stockUp($product, $branch, 2);
    $customer = invoiceCustomer();

    Livewire::test(CreateInvoice::class)
        ->fillForm([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'unit_price' => 100, 'vat_rate' => 0]],
        ])
        ->call('create')
        ->assertHasFormErrors(['items']);

    expect(Invoice::count())->toBe(0);
    // The failed attempt must not have consumed any stock.
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(2.0);
});

it('hides other users invoices from a rep without view_all', function (): void {
    $branch = testBranch();

    $owner = userWithPermissions('isms_invoices.access', 'isms_invoices.view', 'isms_invoices.create');
    $owner->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    $product = invoiceProduct();
    stockUp($product, $branch, 10);

    $this->actingAs($owner);
    $ownInvoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
    );

    // A different rep, also without view_all, must not see it.
    $otherRep = userWithPermissions('isms_invoices.access', 'isms_invoices.view');
    $otherRep->warehouses()->attach($branch->id);
    $this->actingAs($otherRep);

    Livewire::test(ListInvoices::class)
        ->assertCanNotSeeTableRecords([$ownInvoice]);
});

it('records a payment on an existing invoice from the view page', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 10);
    $customer = invoiceCustomer();

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100]],
    );

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getKey()])
        ->callAction('addPayment', ['method' => 'cash', 'amount' => 200]);

    $invoice->refresh();
    expect((float) $invoice->paid_amount)->toBe(200.0);
    expect((float) $invoice->balance)->toBe(0.0);
    expect(AuditLogModel::where('action', 'invoice.payment_added')->where('subject_id', $invoice->id)->exists())->toBeTrue();
});

it('applies an issued credit note as a discount and claims the note', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 10);
    $customer = invoiceCustomer();

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100]],
    );

    // Fund the customer's credit pool, then issue a note drawn against it.
    app(CustomerCreditService::class)->credit(
        customer: $customer, amount: 50, reference: $invoice, note: 'test float',
    );
    $note = CreditNote::create([
        'cn_number' => 'CN-TEST-1',
        'customer_id' => $customer->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'amount' => 50,
        'issued_at' => now(),
    ]);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getKey()])
        ->callAction('applyCredit', ['credit_note_ids' => [$note->id]]);

    $invoice->refresh();
    $note->refresh();

    // A credit note is a way of PAYING, not a discount. The shop sold Rs. 200
    // of goods and it still did: the sale is not worth less because the
    // customer settled part of it with credit they already held. Anything that
    // moves discount or net_total here corrupts every revenue figure
    // downstream, which is exactly the bug this asserts against.
    expect((float) $invoice->discount)->toBe(0.0);
    expect((float) $invoice->net_total)->toBe(200.0);

    // It shows up as money received, and the balance falls by that much.
    expect((float) $invoice->paid_amount)->toBe(50.0);
    expect((float) $invoice->balance)->toBe(150.0);

    expect($note->status->code)->toBe(Status::CLAIMED);
    expect((float) $note->applied_amount)->toBe(50.0);
    expect($note->remainingAmount())->toBe(0.0);
    expect($note->claimed_invoice_id)->toBe($invoice->id);
});

it('pays part of an invoice from a credit note and leaves the rest on the note', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 10);
    $customer = invoiceCustomer();

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 5, 'unit_price' => 100]],
    );

    app(CustomerCreditService::class)->credit(
        customer: $customer, amount: 400, reference: $invoice, note: 'test float',
    );
    $note = CreditNote::create([
        'cn_number' => 'CN-TEST-PARTIAL',
        'customer_id' => $customer->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'amount' => 400,
        'issued_at' => now(),
    ]);

    // Pay Rs. 150 of a Rs. 400 note — the customer chooses how much to spend.
    Livewire::test(ViewInvoice::class, ['record' => $invoice->getKey()])
        ->callAction('applyCredit', ['credit_note_ids' => [$note->id], 'amount' => 150]);

    $invoice->refresh();
    $note->refresh();

    expect((float) $invoice->net_total)->toBe(500.0)
        ->and((float) $invoice->paid_amount)->toBe(150.0)
        ->and((float) $invoice->balance)->toBe(350.0);

    // The note keeps its remaining value and stays spendable for next time.
    expect((float) $note->applied_amount)->toBe(150.0)
        ->and($note->remainingAmount())->toBe(250.0)
        ->and($note->status->code)->toBe(Status::ISSUED)
        ->and(CreditNote::query()->spendable()->pluck('id')->all())->toContain($note->id);
});

it('spends the rest of a part-used note on a later invoice, then retires it', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 20);
    $customer = invoiceCustomer();

    $first = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 5, 'unit_price' => 100]],
    );

    app(CustomerCreditService::class)->credit(
        customer: $customer, amount: 400, reference: $first, note: 'test float',
    );
    $note = CreditNote::create([
        'cn_number' => 'CN-TEST-DRAWDOWN',
        'customer_id' => $customer->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'amount' => 400,
        'issued_at' => now(),
    ]);

    Livewire::test(ViewInvoice::class, ['record' => $first->getKey()])
        ->callAction('applyCredit', ['credit_note_ids' => [$note->id], 'amount' => 150]);

    $second = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 5, 'unit_price' => 100]],
    );

    // No amount given: spend whatever is left (Rs. 250).
    Livewire::test(ViewInvoice::class, ['record' => $second->getKey()])
        ->callAction('applyCredit', ['credit_note_ids' => [$note->id]]);

    $second->refresh();
    $note->refresh();

    expect((float) $second->paid_amount)->toBe(250.0)
        ->and((float) $second->balance)->toBe(250.0);

    expect((float) $note->applied_amount)->toBe(400.0)
        ->and($note->remainingAmount())->toBe(0.0)
        ->and($note->status->code)->toBe(Status::CLAIMED)
        // Used up, so it is no longer offered anywhere as a way to pay.
        ->and(CreditNote::query()->spendable()->pluck('id')->all())->not->toContain($note->id);
});

it('refuses to spend more than a credit note has left', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 10);
    $customer = invoiceCustomer();

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 5, 'unit_price' => 100]],
    );

    app(CustomerCreditService::class)->credit(
        customer: $customer, amount: 100, reference: $invoice, note: 'test float',
    );
    $note = CreditNote::create([
        'cn_number' => 'CN-TEST-OVERDRAW',
        'customer_id' => $customer->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED),
        'amount' => 100,
        'issued_at' => now(),
    ]);

    // Asking for Rs. 400 from a Rs. 100 note is clamped to the note, not
    // honoured — the customer cannot spend credit they do not have.
    Livewire::test(ViewInvoice::class, ['record' => $invoice->getKey()])
        ->callAction('applyCredit', ['credit_note_ids' => [$note->id], 'amount' => 400]);

    $invoice->refresh();
    $note->refresh();

    expect((float) $invoice->paid_amount)->toBe(100.0)
        ->and((float) $note->applied_amount)->toBe(100.0);
});

it('refuses to apply credit to a walk-in invoice', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct();
    stockUp($product, $branch, 10);

    // No customer_id → walk-in.
    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
    );

    // The action is not even offered for a walk-in invoice.
    Livewire::test(ViewInvoice::class, ['record' => $invoice->getKey()])
        ->assertActionHidden('applyCredit');
});

it('updates the order status through the view page action', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct();
    stockUp($product, $branch, 10);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
    );

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getKey()])
        ->callAction('updateStatus', ['status_code' => Status::DELIVERED]);

    expect($invoice->refresh()->orderStatus->code)->toBe(Status::DELIVERED);
});

it('deletes an invoice and reverses its stock movements', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct();
    stockUp($product, $branch, 10);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 4, 'unit_price' => 100]],
    );

    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(6.0);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getKey()])
        ->callAction('delete');

    expect($invoice->refresh()->trashed())->toBeTrue();
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(10.0);
    // Decisions Log #25: invoice_reversal must actually be a seeded movement
    // type, or the reversal silently never happens.
    expect(StockMovement::where('movement_type_id', MovementType::idOf(MovementType::INVOICE_REVERSAL))->count())->toBe(1);
});

it('provisions invoice reversal reasons for new tenants without changing another tenant', function (): void {
    $existingReason = InvoiceReversalReason::create([
        'code' => 'other', 'name' => 'Custom other', 'requires_note' => false, 'is_active' => false,
    ]);
    $tenant = Tenant::create(['name' => 'New shop', 'slug' => 'new-shop', 'status' => Tenant::STATUS_ACTIVE]);

    app(TenantProvisioner::class)->provision($tenant, ['name' => 'Owner', 'email' => 'new-owner@example.test']);

    expect($existingReason->refresh()->name)->toBe('Custom other')
        ->and($existingReason->is_active)->toBeFalse()
        ->and(InvoiceReversalReason::count())->toBe(1);
    app(CurrentContext::class)->runForTenant($tenant, function (): void {
        expect(InvoiceReversalReason::where('is_active', true)->count())->toBe(7)
            ->and(InvoiceReversalReason::where('code', 'other')->value('requires_note'))->toBeTrue();
    });
});

it('backfills missing invoice reversal reasons without overwriting existing tenant settings', function (): void {
    $existingReason = InvoiceReversalReason::create([
        'code' => 'other', 'name' => 'Custom other', 'requires_note' => false, 'is_active' => false,
    ]);
    $other = Tenant::create(['name' => 'Other shop', 'slug' => 'other-shop', 'status' => Tenant::STATUS_ACTIVE]);
    $migration = require database_path('migrations/2026_12_05_000002_backfill_invoice_reversal_reasons.php');
    $migration->up();
    $migration->up();

    expect(InvoiceReversalReason::count())->toBe(7)
        ->and($existingReason->refresh()->name)->toBe('Custom other')
        ->and($existingReason->is_active)->toBeFalse()
        ->and($existingReason->requires_note)->toBeFalse();
    app(CurrentContext::class)->runForTenant($other, function (): void {
        expect(InvoiceReversalReason::where('is_active', true)->count())->toBe(7);
    });
});

it('shows tenant invoice reversal reasons and reverses with a selected reason', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    (new InvoiceReversalReasonSeeder)->run();
    $reason = InvoiceReversalReason::where('code', 'incorrect_item')->firstOrFail();
    $product = invoiceProduct();
    stockUp($product, $branch, 10);
    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 4, 'unit_price' => 100]],
    );

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getKey()])
        ->mountAction('reverseInvoice')
        ->assertSchemaComponentExists('reason_id', null, fn ($field): bool => $field instanceof Select
            && ($field->getOptions()[$reason->id] ?? null) === 'Incorrect Item')
        ->set('mountedActions.0.data.reason_id', $reason->id)
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($invoice->refresh()->trashed())->toBeTrue()
        ->and((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe(10.0)
        ->and(AuditLogModel::where('action', 'invoice.reversed')->where('subject_id', $invoice->id)->firstOrFail()->context['reason_id'])->toBe($reason->id);
});

it('resets edited line prices to the catalog price and recomputes the header', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 20);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100]],
    );

    $item = $invoice->items()->first();

    Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
        ->fillForm([
            'discount' => 20,
            'items' => [
                // Client claims 5 per unit — must be overridden by the catalog's 100.
                ['id' => $item->id, 'product_id' => $product->id, 'quantity' => 3, 'unit_price' => 5, 'vat_rate' => 0],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $invoice->refresh();
    expect((float) $invoice->items()->first()->unit_price)->toBe(100.0);
    expect((float) $invoice->subtotal)->toBe(300.0);
    expect((float) $invoice->discount)->toBe(20.0);
    expect((float) $invoice->net_total)->toBe(280.0);
});

it('blocks reducing the discount below credit already applied', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 20);
    $customer = invoiceCustomer();

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'discount' => 40],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100]],
    );

    CreditNote::create([
        'cn_number' => 'CN-APPLIED-1',
        'customer_id' => $customer->id,
        'claimed_invoice_id' => $invoice->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::CLAIMED),
        'amount' => 40,
        'applied_amount' => 40,
        'issued_at' => now(),
        'claimed_at' => now(),
    ]);

    $item = $invoice->items()->first();

    Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
        ->fillForm([
            'discount' => 10,
            'items' => [['id' => $item->id, 'product_id' => $product->id, 'quantity' => 2, 'unit_price' => 100, 'vat_rate' => 0]],
        ])
        ->call('save')
        ->assertHasFormErrors(['discount']);
});

it('cannot apply a checkout discount without the isms_invoices.discount permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_invoices.access', 'isms_invoices.create');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 10);
    $customer = invoiceCustomer();

    // The discount field is hidden for this user — Filament excludes a hidden
    // component's value from the form's own state resolution, so it can never
    // reach handleRecordCreation() in the first place, and the checkout goes
    // through with no discount at all rather than erroring.
    Livewire::test(CreateInvoice::class)
        ->fillForm([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 100, 'vat_rate' => 0]],
            'payments' => [['method' => 'cash', 'amount' => 200]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect((float) Invoice::firstOrFail()->discount)->toBe(0.0);
});

it('cannot apply a legacy invoice discount without the isms_invoices.discount permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_invoices.access', 'isms_invoices.create');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    $customer = invoiceCustomer();

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm([
            'invoice_number' => 'PAPER-NO-DISCOUNT',
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'invoice_date' => now()->toDateString(),
            'total' => 100,
            'settled_amount' => 0,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect((float) Invoice::where('invoice_number', 'PAPER-NO-DISCOUNT')->firstOrFail()->discount)->toBe(0.0);
});

it('preserves the existing discount on edit without the isms_invoices.discount permission', function (): void {
    $branch = testBranch();
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 20);
    $customer = invoiceCustomer();

    $this->actingAs(invoiceUser($branch));
    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'discount' => 40],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100]],
    );
    $item = $invoice->items()->first();

    // Swap to a user who can edit the invoice but not touch its discount.
    // view_all is needed too — this editor didn't create the invoice, and
    // without it InvoiceResource::canView() would 403 the page before the
    // discount gate ever comes into play.
    $editor = userWithPermissions('isms_invoices.access', 'isms_invoices.view', 'isms_invoices.view_all', 'isms_invoices.edit');
    $editor->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($editor);

    // The discount field is hidden for this editor, so the submission never
    // carries one at all — the record's own value is what survives the save.
    Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
        ->fillForm([
            'items' => [['id' => $item->id, 'product_id' => $product->id, 'quantity' => 2, 'unit_price' => 100, 'vat_rate' => 0]],
        ])
        ->call('save')
        ->assertHasNoFormErrors();
    expect((float) $invoice->refresh()->discount)->toBe(40.0);
});

/**
 * The legacy invoice form's state, as the desk leaves it: the details, the
 * lines (each a product with the quantity and price from the paper), the bill's
 * discounts, and what was already settled.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function legacyForm(Branch $branch, array $overrides = []): array
{
    return array_merge([
        'customer_id' => invoiceCustomer()->id,
        'branch_id' => $branch->id,
        'invoice_date' => now()->subDay()->toDateString(),
        'items' => [],
        'bill_discounts' => [],
        'total' => 100,
        'settled_amount' => 0,
    ], $overrides);
}

it('records a legacy invoice backdated, with no stock movement', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 10);

    $movementsBefore = StockMovement::count();

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, [
            'invoice_number' => 'PAPER-001',
            'invoice_date' => now()->subMonth()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 150]],
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::where('invoice_number', 'PAPER-001')->firstOrFail();

    expect($invoice->is_legacy)->toBeTrue();
    expect($invoice->channel)->toBe('legacy');
    expect((float) $invoice->net_total)->toBe(300.0);
    expect($invoice->created_at->toDateString())->toBe(now()->subMonth()->toDateString());
    // Goods left long before the system — no stock effect.
    expect(StockMovement::count())->toBe($movementsBefore);
});

it('does not need the original invoice number: the system numbers the invoice itself', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));

    foreach (range(1, 2) as $_) {
        Livewire::test(CreateLegacyInvoice::class)
            ->fillForm(legacyForm($branch, ['invoice_number' => '  ']))
            ->call('create')
            ->assertHasNoFormErrors();
    }

    $numbers = Invoice::orderBy('id')->pluck('invoice_number');
    expect($numbers)->toHaveCount(2)
        ->and($numbers->unique())->toHaveCount(2)
        ->and($numbers->every(fn (string $number): bool => (bool) preg_match('/^I\d{4}\d{6}$/', $number)))->toBeTrue();
});

it('refuses an original invoice number another invoice already has', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, ['invoice_number' => 'PAPER-DUP']))
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, ['invoice_number' => 'PAPER-DUP']))
        ->call('create')
        ->assertHasFormErrors(['invoice_number' => 'unique']);

    expect(Invoice::count())->toBe(1);
});

it('requires the invoice date, and refuses one in the future', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, ['invoice_date' => null]))
        ->call('create')
        ->assertHasFormErrors(['invoice_date' => 'required']);

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, ['invoice_date' => now()->addDay()->toDateString()]))
        ->call('create')
        ->assertHasFormErrors(['invoice_date']);

    expect(Invoice::count())->toBe(0);
});

it('dates the invoice to the minute when a time is given, and to the start of the day when it is not', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, ['invoice_number' => 'WITH-TIME', 'invoice_date' => '2026-03-02', 'invoice_time' => '14:35']))
        ->call('create')
        ->assertHasNoFormErrors();
    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, ['invoice_number' => 'NO-TIME', 'invoice_date' => '2026-03-02', 'invoice_time' => null]))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Invoice::where('invoice_number', 'WITH-TIME')->firstOrFail()->created_at->format('Y-m-d H:i'))->toBe('2026-03-02 14:35')
        ->and(Invoice::where('invoice_number', 'NO-TIME')->firstOrFail()->created_at->format('Y-m-d H:i:s'))->toBe('2026-03-02 00:00:00');
});

it('refuses a time that has not happened yet today', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $this->travelTo(now()->setTime(10, 0));

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, ['invoice_date' => now()->toDateString(), 'invoice_time' => '15:00']))
        ->call('create')
        ->assertHasFormErrors(['invoice_time']);

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, ['invoice_date' => now()->toDateString(), 'invoice_time' => '09:30']))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Invoice::count())->toBe(1);
});

it('books line discounts and bill discounts the way the till does', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $a = invoiceProduct(salePrice: 50);
    $b = invoiceProduct(salePrice: 100);

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, [
            'invoice_number' => 'PAPER-DISC',
            'items' => [
                ['product_id' => $a->id, 'quantity' => 4, 'unit_price' => 50, 'discount_type' => 'fixed', 'discount_value' => 5],         // 200 - 20
                ['product_id' => $b->id, 'quantity' => 3, 'unit_price' => 100, 'discount_type' => 'percentage', 'discount_value' => 10],  // 300 - 30
            ],
            'bill_discounts' => [
                ['label' => 'Trade discount', 'type' => 'percentage', 'value' => 10],   // 10% of 450
                ['label' => 'Cash', 'type' => 'fixed', 'value' => 5],
                ['label' => '', 'type' => 'fixed', 'value' => ''],                      // a row left empty
            ],
            'settled_amount' => 100,
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::where('invoice_number', 'PAPER-DISC')->with('items')->firstOrFail();

    // Gross 500, 50 off in lines, 45 + 5 off the bill: 400 payable, 100 already paid.
    expect((float) $invoice->subtotal)->toBe(500.0)
        ->and((float) $invoice->total)->toBe(500.0)
        ->and((float) $invoice->discount)->toBe(100.0)
        ->and((float) $invoice->net_total)->toBe(400.0)
        ->and((float) $invoice->paid_amount)->toBe(100.0)
        ->and((float) $invoice->balance)->toBe(300.0);

    $first = $invoice->items->firstWhere('product_id', $a->id);
    $second = $invoice->items->firstWhere('product_id', $b->id);
    expect([(float) $first->gross_total, $first->discount_type, (float) $first->discount_value, (float) $first->discount_amount, (float) $first->line_total])
        ->toBe([200.0, 'fixed', 5.0, 20.0, 180.0])
        ->and([(float) $second->gross_total, $second->discount_type, (float) $second->discount_value, (float) $second->discount_amount, (float) $second->line_total])
        ->toBe([300.0, 'percentage', 10.0, 30.0, 270.0]);

    // The invoice keeps the sum of the bill's discounts; the log keeps what each was for.
    $log = AuditLogModel::where('action', 'invoice.legacy_created')->where('subject_id', $invoice->id)->firstOrFail();
    expect(collect($log->context['bill_discounts'])->map(fn (array $row): array => [$row['label'], (float) $row['amount']])->all())
        ->toBe([['Trade discount', 45.0], ['Cash', 5.0]]);
});

it('takes bill discounts off an entered total when the paper has no item list', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, [
            'invoice_number' => 'PAPER-LUMP',
            'total' => 5000,
            'bill_discounts' => [['label' => 'Settlement', 'type' => 'percentage', 'value' => 5]],
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::where('invoice_number', 'PAPER-LUMP')->firstOrFail();
    expect($invoice->items()->count())->toBe(0)
        ->and((float) $invoice->subtotal)->toBe(5000.0)
        ->and((float) $invoice->discount)->toBe(250.0)
        ->and((float) $invoice->net_total)->toBe(4750.0);
});

it('needs the items or a total', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, ['total' => null]))
        ->call('create')
        ->assertHasFormErrors(['total']);

    expect(Invoice::count())->toBe(0);
});

it('says which row or discount is wrong rather than quietly cutting it down', function (array $state, string $field): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct();
    $state = json_decode(str_replace('PRODUCT', (string) $product->id, json_encode($state)), true);

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, $state))
        ->call('create')
        ->assertHasFormErrors([$field]);

    expect(Invoice::count())->toBe(0);
})->with([
    'no quantity' => [['items' => [['product_id' => 'PRODUCT', 'quantity' => 0, 'unit_price' => 10]]], 'items'],
    'no price' => [['items' => [['product_id' => 'PRODUCT', 'quantity' => 1, 'unit_price' => '']]], 'items'],
    'line percentage over 100' => [['items' => [['product_id' => 'PRODUCT', 'quantity' => 1, 'unit_price' => 10, 'discount_type' => 'percentage', 'discount_value' => 101]]], 'items'],
    'line amount over the price' => [['items' => [['product_id' => 'PRODUCT', 'quantity' => 2, 'unit_price' => 10, 'discount_type' => 'fixed', 'discount_value' => 11]]], 'items'],
    'bill percentage over 100' => [['bill_discounts' => [['type' => 'percentage', 'value' => 120]]], 'bill_discounts'],
    'bill amount over what is left' => [['total' => 100, 'bill_discounts' => [['type' => 'fixed', 'value' => 60], ['type' => 'fixed', 'value' => 60]]], 'bill_discounts'],
    'a bill with nothing left to pay' => [['total' => 100, 'bill_discounts' => [['type' => 'percentage', 'value' => 100]]], 'total'],
]);

it('refuses a discount from someone without the isms_invoices.discount permission, however it is sent', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_invoices.access', 'isms_invoices.create');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);
    $product = invoiceProduct();

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, ['bill_discounts' => [['type' => 'fixed', 'value' => 10]]]))
        ->call('create')
        ->assertHasFormErrors(['bill_discounts']);

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, ['items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 100, 'discount_type' => 'percentage', 'discount_value' => 10]]]))
        ->call('create')
        ->assertHasFormErrors(['bill_discounts']);

    expect(Invoice::count())->toBe(0);
});

it('rejects a legacy invoice whose settled amount exceeds its value', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, [
            'invoice_number' => 'PAPER-002',
            'invoice_date' => now()->subDay()->toDateString(),
            'total' => 100,
            'settled_amount' => 500,
        ]))
        ->call('create')
        ->assertHasFormErrors(['settled_amount']);
});

it('measures the settled amount against what is left after the discounts', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, [
            'total' => 1000,
            'bill_discounts' => [['type' => 'percentage', 'value' => 50]],
            'settled_amount' => 600,
        ]))
        ->call('create')
        ->assertHasFormErrors(['settled_amount']);

    expect(Invoice::count())->toBe(0);
});

it('looks products up for the legacy invoice, for whoever may record one', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 80);
    stockUp($product, $branch, 5);
    $barcode = 'BC-'.uniqid();
    Product::whereKey($product->id)->update(['barcode' => $barcode]);

    $page = Livewire::test(CreateLegacyInvoice::class);
    $details = collect($page->instance()->legacyProducts([$product->id], $branch->id))->sole();

    expect(collect($page->instance()->legacyCatalogue())->pluck('id'))->toContain($product->id)
        ->and($details)->toMatchArray(['id' => $product->id, 'price' => 80.0, 'is_active' => true])
        ->and($page->instance()->legacyScan($barcode))->toMatchArray(['ok' => true, 'product_id' => $product->id, 'quantity' => 1.0])
        ->and($page->instance()->legacyScan('NO-SUCH-CODE')['ok'])->toBeFalse();

    Product::whereKey($product->id)->update(['is_active' => false]);
    expect($page->instance()->legacyScan($product->sku))->toMatchArray(['ok' => false])
        ->and($page->instance()->legacyScan($product->sku)['message'])->toContain('switched off');

    // Without the right to record an invoice, the product list is not for them.
    $this->actingAs(userWithPermissions('isms_invoices.access', 'isms_invoices.view'));
    expect(fn () => app(LegacyInvoiceCatalogue::class)->catalogue())->toThrow(HttpException::class);
});

it('stamps the legacy invoice with the time when it prints, and only the date when there was none', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $customer = invoiceCustomer();

    $withTime = app(InvoiceService::class)->createLegacy(
        ['invoice_number' => 'T-1', 'customer_id' => $customer->id, 'branch_id' => $branch->id, 'invoice_date' => '2026-03-02', 'invoice_time' => '09:05', 'total' => 100],
    );
    $withoutTime = app(InvoiceService::class)->createLegacy(
        ['invoice_number' => 'T-2', 'customer_id' => $customer->id, 'branch_id' => $branch->id, 'invoice_date' => '2026-03-02', 'total' => 100],
    );
    $business = new InvoiceBusiness(name: 'Test');

    expect(InvoiceDocument::fromInvoice($withTime->load('items'), $business)->issuedAt)->toBe('02/03/2026 09:05')
        ->and(InvoiceDocument::fromInvoice($withoutTime->load('items'), $business)->issuedAt)->toBe('02/03/2026');
});

it('rejects a payment split that exceeds the invoice total', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 50);
    stockUp($product, $branch, 10);
    $customer = invoiceCustomer();

    // A Rs. 200 invoice with a Rs. 2000 payment — the checkout must refuse it
    // (the form caps the field at the payable; the service re-enforces it).
    Livewire::test(CreateInvoice::class)
        ->fillForm([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'items' => [['product_id' => $product->id, 'quantity' => 4, 'unit_price' => 50, 'vat_rate' => 0]],
            'payments' => [['method' => 'cash', 'amount' => 2000]],
        ])
        ->call('create')
        ->assertHasFormErrors(['payments.0.amount']);

    expect(Invoice::count())->toBe(0);
});

it('refuses to shrink an invoice below what the customer has already paid', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 20);
    $customer = invoiceCustomer();

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100]],
        splits: [['method' => 'cash', 'amount' => 200]],
    );

    expect((float) $invoice->paid_amount)->toBe(200.0);

    $item = $invoice->items()->first();

    // Cutting the invoice to Rs. 100 while Rs. 200 has already been collected
    // would manufacture an overpaid invoice — refused with a clear error.
    Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()])
        ->fillForm([
            'discount' => 0,
            'items' => [['id' => $item->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 0]],
        ])
        ->call('save')
        ->assertHasFormErrors(['items']);

    expect((float) $invoice->refresh()->net_total)->toBe(200.0);
});

it('blocks the invoice list for a user without the access permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/invoices'))->assertForbidden();
});

it('refuses a serial line whose serial count does not match the quantity', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 10);
    $lot = StockBatch::where('product_id', $product->id)->where('branch_id', $branch->id)->firstOrFail();
    $serial1 = ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'stock_batch_id' => $lot->id,
        'serial_number' => 'SN-INV-1',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);
    $serial2 = ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $branch->id, 'stock_batch_id' => $lot->id,
        'serial_number' => 'SN-INV-2',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);
    $customer = invoiceCustomer();

    // Quantity 3 but only two serials picked — the line is refused wholesale,
    // no partial stock effect.
    expect(fn () => app(InvoiceService::class)->create(
        header: ['channel' => 'sales', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [[
            'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 3, 'unit_price' => 100,
            'serial_ids' => [$serial1->id, $serial2->id], 'batch_id' => $lot->id,
        ]],
    ))->toThrow(StockReferenceException::class, "Product {$product->name}: exactly 3 serial number(s) must be selected for this line, 2 given");

    expect(Invoice::count())->toBe(0);
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(10.0);
});

it('refuses a serial that has no lot on file', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $product = invoiceProduct(salePrice: 100);
    stockUp($product, $branch, 10);
    $customer = invoiceCustomer();
    $serial = ProductSerial::create([
        'product_id' => $product->id, 'branch_id' => $branch->id,
        'serial_number' => 'SN-LOTLESS',
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]);

    expect(fn () => app(InvoiceService::class)->create(
        header: ['channel' => 'sales', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [[
            'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100,
            'serial_ids' => [$serial->id],
        ]],
    ))->toThrow(StockReferenceException::class, 'Serial #SN-LOTLESS has no lot on file');

    expect(Invoice::count())->toBe(0);
});

it('sells a mixed basket: serial lines consume serials, plain lines consume quantity', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));
    $serialProduct = invoiceProduct(salePrice: 100);
    stockUp($serialProduct, $branch, 5);
    $serialLot = StockBatch::where('product_id', $serialProduct->id)->where('branch_id', $branch->id)->firstOrFail();
    $serials = collect([1, 2])->map(fn (int $n) => ProductSerial::create([
        'product_id' => $serialProduct->id, 'branch_id' => $branch->id, 'stock_batch_id' => $serialLot->id,
        'serial_number' => "SN-MIX-{$n}",
        'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
    ]));
    $plainProduct = invoiceProduct(salePrice: 50);
    stockUp($plainProduct, $branch, 5);
    $customer = invoiceCustomer();

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [
            [
                'product_id' => $serialProduct->id, 'product_name' => $serialProduct->name, 'quantity' => 2, 'unit_price' => 100,
                'serial_ids' => $serials->pluck('id')->all(), 'batch_id' => $serialLot->id,
            ],
            ['product_id' => $plainProduct->id, 'product_name' => $plainProduct->name, 'quantity' => 3, 'unit_price' => 50],
        ],
    );

    // One invoice-item row per unit on the serial line + the plain line.
    expect($invoice->items()->count())->toBe(3);
    expect($serials->every(fn ($s) => $s->refresh()->status_id === Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_SOLD)))->toBeTrue();
    expect((float) $serialLot->refresh()->available_quantity)->toBe(3.0);
    expect((float) BranchStock::where('product_id', $serialProduct->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(3.0);
    expect((float) BranchStock::where('product_id', $plainProduct->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(2.0);
});

it('records a legacy invoice for a walk-in customer when none is chosen', function (): void {
    $branch = testBranch();
    $this->actingAs(invoiceUser($branch));

    Livewire::test(CreateLegacyInvoice::class)
        ->fillForm(legacyForm($branch, ['customer_id' => null, 'invoice_number' => 'WALK-IN-1', 'settled_amount' => 40]))
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::where('invoice_number', 'WALK-IN-1')->firstOrFail();
    expect($invoice->customer_id)->toBeNull()
        ->and((float) $invoice->paid_amount)->toBe(40.0);
});
