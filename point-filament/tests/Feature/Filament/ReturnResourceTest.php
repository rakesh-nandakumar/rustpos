<?php

use App\Filament\Resources\CreditNoteResource;
use App\Filament\Resources\CreditNoteResource\Pages\CreateCreditNote;
use App\Filament\Resources\CreditNoteResource\Pages\ListCreditNotes;
use App\Filament\Resources\ReturnResource;
use App\Filament\Resources\ReturnResource\Pages\CreateReturn;
use App\Filament\Resources\ReturnResource\Pages\ListReturns;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\BarcodeLabel;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\ReturnReason;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Returns\CreditNote;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Invoice;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\CreditNoteService;
use App\Services\CurrentContext;
use App\Services\CustomerCreditService;
use App\Services\InvoiceService;
use App\Services\ReturnService;
use App\Services\StockMovementService;
use App\Support\Returns\RefundOptions;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 6 (docs/migration-plan.md) — ported from Isms\ReturnController and
 * Isms\CreditNoteController. Covers the create-and-credit-in-one-step return
 * lifecycle, the restock toggle, the delete reversal, and the credit note
 * draft→issued→claimed/void transitions including the customers_enabled gate.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function returnUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_returns.access', 'isms_returns.view', 'isms_returns.view_all',
        'isms_returns.create', 'isms_returns.delete', 'isms_returns.discount',
        'isms_credit_notes.access', 'isms_credit_notes.view', 'isms_credit_notes.view_all',
        'isms_credit_notes.create', 'isms_credit_notes.issue', 'isms_credit_notes.claim', 'isms_credit_notes.void',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function returnProduct(float $salePrice = 100): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'RET'], ['name' => 'RET', 'is_active' => true]);

    return Product::create([
        'name' => 'Returnable '.uniqid(),
        'sku' => 'RET-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => $salePrice,
    ]);
}

function returnCustomer(): Customer
{
    return Customer::create([
        'business_name' => 'Return Customer '.uniqid(),
        'phone' => '0761111111',
        'is_active' => true,
    ]);
}

/**
 * A sold product with an invoice behind it — the precondition for a return.
 *
 * The invoice is PAID by default because ReturnService caps the refundable
 * amount at (paid_amount − already_refunded): it deliberately refuses to refund
 * money that was never collected, so a return against an unpaid invoice restocks
 * the goods but refunds nothing. Pass $paid: false to exercise that cap.
 */
function soldInvoice(Branch $branch, Product $product, Customer $customer, float $qty = 5, float $price = 100, bool $paid = true): Invoice
{
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: $qty + 10, unitCost: 50,
    );

    // The lot IS the price: the sale reprices from the sellable lot, so the
    // lot must carry the same sale price the payment split is derived from.
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'RET-B-'.uniqid(),
        'received_quantity' => $qty + 10,
        'available_quantity' => $qty + 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $price,
        'batch_cost' => 50,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    return app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => $qty, 'unit_price' => $price]],
        splits: $paid ? [['method' => 'cash', 'amount' => $qty * $price]] : [],
    );
}

it('renders the returns list page for a permitted user', function (): void {
    $this->actingAs(returnUser(testBranch()));

    $this->get(tenantUrl('/app/returns'))->assertOk();
});

it('opens a new return straight away, without the till\'s approval prompt, even where approval passwords are used', function (): void {
    setTenantSettings(['pos_approval_passwords_enabled' => true]);
    $this->actingAs(returnUser(testBranch()));

    // openReturn() prompts only for the steps approvalNeeded names; this page
    // names none (it has no approval dialog to show).
    $this->get(tenantUrl('/app/returns/create'))
        ->assertOk()
        ->assertSee('approvalNeeded: {},', false)
        ->assertSee('if (! this.approvalNeeded?.pos_return) {', false);
});

it('blocks the returns list without the access permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/returns'))->assertForbidden();
});

it('creates a return that restocks the goods and issues a credit note', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, $product, $customer, qty: 5, price: 100);
    $reason = ReturnReason::first();

    $stockAfterSale = (float) BranchStock::where('product_id', $product->id)->value('quantity');

    Livewire::test(CreateReturn::class)
        ->fillForm([
            'return_basis' => ReturnResource::BASIS_CUSTOMER,
            'search_customer_id' => $customer->id,
            'sale_invoice_id' => $invoice->id,
            'return_reason_id' => $reason->id,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'refund_method' => 'credit_note',
            'items' => [[
                'invoice_item_id' => $invoice->items()->firstOrFail()->id,
                'returnable' => (float) $invoice->items()->firstOrFail()->quantity,
                'product_id' => $product->id,
                'invoice_id' => $invoice->id,
                'return_reason_id' => $reason->id,
                'quantity' => 2,
                'unit_price' => 100,
                'discount_value' => 0,
                'is_add_back_to_stock' => true,
            ]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $return = ReturnDoc::firstOrFail();

    // Created AND credited in one step — no pending→approve workflow.
    expect($return->status->code)->toBe(Status::RETURN_CREDITED);
    expect((float) $return->refund_amount)->toBe(200.0);
    // Goods came back into stock.
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe($stockAfterSale + 2);
    // A credit note was raised for the refund.
    expect(CreditNote::where('return_id', $return->id)->exists())->toBeTrue();
    expect(AuditLogModel::where('action', 'return.created')->where('subject_id', $return->id)->exists())->toBeTrue();
});

it('applies a fixed line discount to a return when the actor holds isms_returns.discount', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, $product, $customer, qty: 5, price: 100);
    $reason = ReturnReason::first();

    Livewire::test(CreateReturn::class)
        ->fillForm([
            'return_basis' => ReturnResource::BASIS_CUSTOMER,
            'search_customer_id' => $customer->id,
            'sale_invoice_id' => $invoice->id,
            'return_reason_id' => $reason->id,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'refund_method' => 'credit_note',
            'items' => [[
                'invoice_item_id' => $invoice->items()->firstOrFail()->id,
                'returnable' => (float) $invoice->items()->firstOrFail()->quantity,
                'product_id' => $product->id,
                'invoice_id' => $invoice->id,
                'return_reason_id' => $reason->id,
                'quantity' => 2,
                'unit_price' => 100,
                'discount_type' => 'fixed',
                'discount_value' => 10,
                'is_add_back_to_stock' => true,
            ]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $return = ReturnDoc::firstOrFail();
    $item = $return->items()->firstOrFail();
    // Fixed discount is per-unit: Rs. 10 x 2 returned units.
    expect((float) $item->discount_amount)->toBe(20.0);
    expect((float) $return->refund_amount)->toBe(180.0);
});

it('cannot apply a return line discount without the isms_returns.discount permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_returns.access', 'isms_returns.create');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, $product, $customer, qty: 5, price: 100);
    $reason = ReturnReason::first();

    // The discount fields are hidden for this user — Filament excludes a
    // hidden component's value from the form's own state resolution, so the
    // return goes through with no discount at all rather than erroring.
    Livewire::test(CreateReturn::class)
        ->fillForm([
            'return_basis' => ReturnResource::BASIS_CUSTOMER,
            'search_customer_id' => $customer->id,
            'sale_invoice_id' => $invoice->id,
            'return_reason_id' => $reason->id,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'refund_method' => 'credit_note',
            'items' => [[
                'invoice_item_id' => $invoice->items()->firstOrFail()->id,
                'returnable' => (float) $invoice->items()->firstOrFail()->quantity,
                'product_id' => $product->id,
                'invoice_id' => $invoice->id,
                'return_reason_id' => $reason->id,
                'quantity' => 2,
                'unit_price' => 100,
                'is_add_back_to_stock' => true,
            ]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $return = ReturnDoc::firstOrFail();
    expect((float) $return->items()->firstOrFail()->discount_amount)->toBe(0.0);
});

it('does not restock goods marked as not resellable', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, $product, $customer, qty: 4);
    $reason = ReturnReason::first();

    $stockAfterSale = (float) BranchStock::where('product_id', $product->id)->value('quantity');

    Livewire::test(CreateReturn::class)
        ->fillForm([
            'return_basis' => ReturnResource::BASIS_CUSTOMER,
            'search_customer_id' => $customer->id,
            'sale_invoice_id' => $invoice->id,
            'return_reason_id' => $reason->id,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'refund_method' => 'credit_note',
            'add_back_to_stock' => false,
            'stock_reason' => 'Packaging opened, hold for inspection.',
            'items' => [[
                'invoice_item_id' => $invoice->items()->firstOrFail()->id,
                'returnable' => (float) $invoice->items()->firstOrFail()->quantity,
                'product_id' => $product->id,
                'invoice_id' => $invoice->id,
                'return_reason_id' => $reason->id,
                'quantity' => 1,
                'unit_price' => 100,
                'discount_value' => 0,
                'is_add_back_to_stock' => false,
            ]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ReturnDoc::count())->toBe(1);
    // Quantity unchanged — the unit did not go back on the shelf.
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe($stockAfterSale);
});

it('restocks but refunds nothing when the original invoice was never paid', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $customer = returnCustomer();
    // Unpaid invoice — the customer never handed over any money.
    $invoice = soldInvoice($branch, $product, $customer, qty: 4, price: 100, paid: false);
    $reason = ReturnReason::first();

    $stockAfterSale = (float) BranchStock::where('product_id', $product->id)->value('quantity');

    Livewire::test(CreateReturn::class)
        ->fillForm([
            'return_basis' => ReturnResource::BASIS_CUSTOMER,
            'search_customer_id' => $customer->id,
            'sale_invoice_id' => $invoice->id,
            'return_reason_id' => $reason->id,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'refund_method' => 'credit_note',
            'items' => [[
                'invoice_item_id' => $invoice->items()->firstOrFail()->id,
                'returnable' => (float) $invoice->items()->firstOrFail()->quantity,
                'product_id' => $product->id,
                'invoice_id' => $invoice->id,
                'return_reason_id' => $reason->id,
                'quantity' => 2,
                'unit_price' => 100,
                'discount_value' => 0,
                'is_add_back_to_stock' => true,
            ]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $return = ReturnDoc::firstOrFail();

    // The goods come back, but the refund is capped at (paid − already refunded),
    // which is zero here — you cannot refund money that was never collected.
    expect((float) $return->total)->toBe(200.0);
    expect((float) $return->refund_amount)->toBe(0.0);
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe($stockAfterSale + 2);
    // Nothing to credit, so no credit note is raised.
    expect(CreditNote::where('return_id', $return->id)->exists())->toBeFalse();
});

it('deletes a return, reversing its stock movement', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, $product, $customer, qty: 5);
    $reason = ReturnReason::first();

    $stockAfterSale = (float) BranchStock::where('product_id', $product->id)->value('quantity');

    $return = app(ReturnService::class)->create(
        header: ['customer_id' => $customer->id, 'branch_id' => $branch->id, 'refund_method' => 'credit_note'],
        lines: [[
            'product_id' => $product->id, 'invoice_id' => $invoice->id,
            'return_reason_code' => $reason->code, 'quantity' => 2, 'unit_price' => 100,
            'is_add_back_to_stock' => true,
        ]],
    );

    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe($stockAfterSale + 2);

    Livewire::test(ListReturns::class)
        ->callTableAction('delete', $return)
        ->assertHasNoTableActionErrors();

    $return->refresh();
    expect($return->trashed())->toBeTrue();
    // Stock is back to where it was before the return.
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe($stockAfterSale);
    // Decisions Log #25: return_reversal must be a seeded movement type, or the
    // reversal silently never happens behind the caught-and-notified exception.
    expect(StockMovement::where('movement_type_id', MovementType::idOf(MovementType::RETURN_REVERSAL))->count())->toBeGreaterThan(0);
});

it('hides another user\'s returns from someone without view_all', function (): void {
    $branch = testBranch();
    $owner = returnUser($branch, 'isms_returns.access', 'isms_returns.create', 'isms_returns.view');
    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, $product, $customer);
    $reason = ReturnReason::first();

    $this->actingAs($owner);
    $ownersReturn = app(ReturnService::class)->create(
        header: ['customer_id' => $customer->id, 'branch_id' => $branch->id, 'refund_method' => 'credit_note'],
        lines: [[
            'product_id' => $product->id, 'invoice_id' => $invoice->id,
            'return_reason_code' => $reason->code, 'quantity' => 1, 'unit_price' => 100,
            'is_add_back_to_stock' => true,
        ]],
    );

    $otherUser = userWithPermissions('isms_returns.access', 'isms_returns.view');
    $otherUser->warehouses()->attach($branch->id);
    $this->actingAs($otherUser);

    Livewire::test(ListReturns::class)->assertCanNotSeeTableRecords([$ownersReturn]);
});

it('only offers invoice lines that still have something left to return', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, $product, $customer, qty: 3, price: 100);
    $reason = ReturnReason::first();

    // Before any return, the invoice is offered.
    expect(ReturnResource::invoiceOptionsFor($product->id, $customer->id))
        ->toHaveKey($invoice->id);

    // Return the whole line.
    app(ReturnService::class)->create(
        header: ['customer_id' => $customer->id, 'branch_id' => $branch->id, 'refund_method' => 'credit_note'],
        lines: [[
            'product_id' => $product->id, 'invoice_id' => $invoice->id,
            'return_reason_code' => $reason->code, 'quantity' => 3, 'unit_price' => 100,
            'is_add_back_to_stock' => true,
        ]],
    );

    // Fully returned → dropped, so the bill can't be over-returned.
    expect(ReturnResource::invoiceOptionsFor($product->id, $customer->id))
        ->not->toHaveKey($invoice->id);
});

it('offers every one of the customer\'s invoices before a product narrows the list', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $productA = returnProduct();
    $productB = returnProduct();
    $customer = returnCustomer();
    $invoiceA = soldInvoice($branch, $productA, $customer, qty: 5, price: 100);
    $invoiceB = soldInvoice($branch, $productB, $customer, qty: 5, price: 100);

    // Nothing picked yet — every invoice this customer has is offered.
    expect(ReturnResource::invoiceOptionsFor(null, $customer->id))
        ->toHaveKeys([$invoiceA->id, $invoiceB->id]);

    // Picking product A narrows it back down to just the invoice carrying it.
    expect(ReturnResource::invoiceOptionsFor($productA->id, $customer->id))
        ->toHaveKey($invoiceA->id)
        ->not->toHaveKey($invoiceB->id);
});

it('refuses to return more quantity than was sold on the invoice', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $customer = returnCustomer();
    // Only 5 were ever sold on this invoice.
    $invoice = soldInvoice($branch, $product, $customer, qty: 5, price: 100);
    $reason = ReturnReason::first();

    $stockAfterSale = (float) BranchStock::where('product_id', $product->id)->value('quantity');

    expect(fn () => app(ReturnService::class)->create(
        header: ['customer_id' => $customer->id, 'branch_id' => $branch->id, 'refund_method' => 'credit_note'],
        lines: [[
            'product_id' => $product->id, 'invoice_id' => $invoice->id,
            'return_reason_code' => $reason->code, 'quantity' => 6, 'unit_price' => 100,
            'is_add_back_to_stock' => true,
        ]],
    ))->toThrow(RuntimeException::class, 'only 5 remain returnable');

    // Nothing was restocked and no return was created.
    expect(ReturnDoc::count())->toBe(0);
    expect((float) BranchStock::where('product_id', $product->id)->value('quantity'))->toBe($stockAfterSale);
});

it('refuses a return line pointing at another invoice item', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $customer = returnCustomer();
    $invoiceA = soldInvoice($branch, $product, $customer, qty: 2, price: 100);
    $invoiceB = soldInvoice($branch, $product, $customer, qty: 2, price: 100);
    $reason = ReturnReason::first();

    // The line references invoice A's item but claims invoice B.
    $foreignItem = $invoiceA->items()->firstOrFail();

    expect(fn () => app(ReturnService::class)->create(
        header: ['customer_id' => $customer->id, 'branch_id' => $branch->id, 'refund_method' => 'credit_note'],
        lines: [[
            'product_id' => $product->id,
            'invoice_id' => $invoiceB->id,
            'invoice_item_id' => $foreignItem->id,
            'return_reason_code' => $reason->code, 'quantity' => 1, 'unit_price' => 100,
            'is_add_back_to_stock' => true,
        ]],
    ))->toThrow(RuntimeException::class, 'does not belong to the stated invoice');
});

// ─────────────────────────────────────────────────────────────────────────
// Credit notes
// ─────────────────────────────────────────────────────────────────────────

it('renders the credit note list page for a permitted user', function (): void {
    $this->actingAs(returnUser(testBranch()));

    $this->get(tenantUrl('/app/credit-notes'))->assertOk();
});

it('creates a manual credit note as a draft', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $customer = returnCustomer();

    Livewire::test(CreateCreditNote::class)
        ->fillForm([
            'customer_id' => $customer->id,
            'amount' => 250,
            'status_code' => Status::DRAFT,
            'note' => 'goodwill',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $note = CreditNote::firstOrFail();
    expect($note->status->code)->toBe(Status::DRAFT);
    expect((float) $note->amount)->toBe(250.0);
    // A draft has not funded the customer's credit pool yet.
    expect(app(CustomerCreditService::class)->balance($customer))->toBe(0.0);
});

it('creates a credit note straight as issued, funding the customer credit pool', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $customer = returnCustomer();

    Livewire::test(CreateCreditNote::class)
        ->fillForm([
            'customer_id' => $customer->id,
            'amount' => 300,
            'status_code' => Status::ISSUED,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $note = CreditNote::firstOrFail();
    expect($note->status->code)->toBe(Status::ISSUED);
    expect(app(CustomerCreditService::class)->balance($customer))->toBe(300.0);
});

it('issues a draft credit note from the list action', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $customer = returnCustomer();

    $note = app(CreditNoteService::class)->createManualDraft(
        customerId: $customer->id, amount: 120, note: null,
    );

    Livewire::test(ListCreditNotes::class)
        ->callTableAction('issue', $note)
        ->assertHasNoTableActionErrors();

    expect($note->refresh()->status->code)->toBe(Status::ISSUED);
    expect(app(CustomerCreditService::class)->balance($customer))->toBe(120.0);
});

it('claims an issued credit note, drawing it out of the credit pool', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $customer = returnCustomer();

    $service = app(CreditNoteService::class);
    $note = $service->createManualDraft(customerId: $customer->id, amount: 200, note: null);
    $service->issue($note->refresh());

    expect(app(CustomerCreditService::class)->balance($customer))->toBe(200.0);

    Livewire::test(ListCreditNotes::class)
        ->callTableAction('claim', $note)
        ->assertHasNoTableActionErrors();

    $note->refresh();
    expect($note->status->code)->toBe(Status::CLAIMED);
    expect($note->claimed_at)->not->toBeNull();
    // Drawn from the pool, so it can never be redeemed twice.
    expect(app(CustomerCreditService::class)->balance($customer))->toBe(0.0);
    expect(AuditLogModel::where('action', 'credit_note.claimed')->where('subject_id', $note->id)->exists())->toBeTrue();
});

it('hides the claim action for a credit note that is not issued', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $customer = returnCustomer();

    // Still a draft.
    $note = app(CreditNoteService::class)->createManualDraft(
        customerId: $customer->id, amount: 90, note: null,
    );

    // The action mirrors the service guard: only ISSUED notes offer a claim
    // button, so an operator can never trigger an invalid transition.
    Livewire::test(ListCreditNotes::class)
        ->assertTableActionHidden('claim', $note);

    expect($note->refresh()->status->code)->toBe(Status::DRAFT);
    expect($note->claimed_at)->toBeNull();
});

it('voids a credit note with a reason', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $customer = returnCustomer();

    $service = app(CreditNoteService::class);
    $note = $service->createManualDraft(customerId: $customer->id, amount: 150, note: null);
    $service->issue($note->refresh());

    Livewire::test(ListCreditNotes::class)
        ->callTableAction('void', $note, ['void_reason' => 'issued_in_error'])
        ->assertHasNoTableActionErrors();

    $note->refresh();
    expect($note->status->code)->toBe(Status::VOID);
    expect($note->void_reason)->toBe('Issued in Error');
});

it('voids a credit note with the Other reason and a typed detail', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $customer = returnCustomer();

    $service = app(CreditNoteService::class);
    $note = $service->createManualDraft(customerId: $customer->id, amount: 150, note: null);
    $service->issue($note->refresh());

    Livewire::test(ListCreditNotes::class)
        ->callTableAction('void', $note, ['void_reason' => 'other', 'void_reason_detail' => 'raised in error'])
        ->assertHasNoTableActionErrors();

    $note->refresh();
    expect($note->status->code)->toBe(Status::VOID);
    expect($note->void_reason)->toBe('Other: raised in error');
});

it('hides credit notes entirely from a walk-in-only tenant', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));

    // walkin_only is the landlord-controlled master switch; with it on, a credit
    // note is meaningless because no customer can ever be attached to hold it.
    // tenant_settings is backed by FLAT columns (pos_walkin_only), not a nested
    // settings JSON blob — posSection() reshapes them for consumers.
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], ['pos_walkin_only' => true]);
    $tenant->unsetRelation('settingsRow');

    expect(CreditNoteResource::canViewAny())->toBeFalse();
    expect(CreditNoteResource::canCreate())->toBeFalse();
});

// ── A return raised against one sale ─────────────────────────────────────
// Every lookup path selects one source invoice for the return.

/**
 * A sale with nobody's name on it — what a till rings up for somebody who
 * does not want to be a customer. There is no account for a credit note to
 * sit on, which is the whole point of the walk-in rules.
 */
function soldWalkinInvoice(Branch $branch, Product $product, float $qty = 5, float $price = 100): Invoice
{
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: $qty + 10, unitCost: 50,
    );

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'RET-W-'.uniqid(),
        'received_quantity' => $qty + 10,
        'available_quantity' => $qty + 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $price,
        'batch_cost' => 50,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    return app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => $qty, 'unit_price' => $price]],
        splits: [['method' => 'cash', 'amount' => $qty * $price]],
    );
}

it('raises a return against one sale, with the bill named once in the header', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, $product, $customer, qty: 5, price: 100);
    $reason = ReturnReason::first();

    Livewire::test(CreateReturn::class)
        ->fillForm([
            'return_basis' => ReturnResource::BASIS_SALE,
            'return_reason_id' => $reason->id,
            'sale_invoice_id' => $invoice->id,
            'branch_id' => $branch->id,
            'refund_method' => 'credit_note',
            'items' => [[
                'invoice_item_id' => $invoice->items()->firstOrFail()->id,
                'returnable' => 5,
                'product_id' => $product->id,
                'return_reason_id' => $reason->id,
                'quantity' => 2,
                'unit_price' => 100,
                'discount_value' => 0,
                'is_add_back_to_stock' => true,
            ]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $return = ReturnDoc::firstOrFail();

    expect((int) $return->customer_id)->toBe($customer->id)
        ->and((float) $return->refund_amount)->toBe(200.0)
        ->and((int) $return->items()->firstOrFail()->invoice_id)->toBe($invoice->id)
        ->and(CreditNote::where('return_id', $return->id)->exists())->toBeTrue();
});

it('offers a walk-in sale the tenders but never a credit note', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));

    expect(RefundOptions::selectOptions(hasCustomer: false))->toHaveKey('cash')
        ->and(RefundOptions::selectOptions(hasCustomer: false))->not->toHaveKey('credit_note')
        ->and(RefundOptions::selectOptions(hasCustomer: true))->toHaveKey('credit_note')
        ->and(RefundOptions::creditNoteAllowed(false))->toBeFalse()
        ->and(RefundOptions::refusal('credit_note', false))->toContain('Add a customer');
});

it('refuses a credit note on a return with nobody to credit', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $invoice = soldWalkinInvoice($branch, $product, qty: 5, price: 100);

    expect(fn () => app(ReturnService::class)->create(
        header: ['customer_id' => null, 'branch_id' => $branch->id, 'refund_method' => 'credit_note'],
        lines: [[
            'invoice_id' => $invoice->id,
            'invoice_item_id' => $invoice->items()->firstOrFail()->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 100,
        ]],
    ))->toThrow(RuntimeException::class, 'has to belong to somebody');

    expect(ReturnDoc::count())->toBe(0);
});

it('names a walk-in sale from its return, and the name sticks to the sale', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldWalkinInvoice($branch, $product, qty: 5, price: 100);
    $reason = ReturnReason::first();

    expect($invoice->customer_id)->toBeNull();

    Livewire::test(CreateReturn::class)
        ->fillForm([
            'return_basis' => ReturnResource::BASIS_SALE,
            'return_reason_id' => $reason->id,
            'sale_invoice_id' => $invoice->id,
            'name_customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'refund_method' => 'credit_note',
            'items' => [[
                'invoice_item_id' => $invoice->items()->firstOrFail()->id,
                'returnable' => (float) $invoice->items()->firstOrFail()->quantity,
                'product_id' => $product->id,
                'return_reason_id' => $reason->id,
                'quantity' => 1,
                'unit_price' => 100,
                'discount_value' => 0,
                'is_add_back_to_stock' => true,
            ]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $return = ReturnDoc::firstOrFail();

    // The sale itself now says who bought the goods — not just the return.
    expect((int) $invoice->refresh()->customer_id)->toBe($customer->id)
        ->and((int) $return->customer_id)->toBe($customer->id)
        ->and(CreditNote::where('return_id', $return->id)->where('customer_id', $customer->id)->exists())->toBeTrue()
        ->and(AuditLogModel::where('action', 'invoice.customer_named')->exists())->toBeTrue();
});

it('refunds a card sale back to the card, leaving the drawer alone', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, $product, $customer, qty: 5, price: 100);

    // No till is open at all: a cash refund would be refused outright, while
    // money going back the way it came never touches a drawer.
    $return = app(ReturnService::class)->create(
        header: ['customer_id' => $customer->id, 'branch_id' => $branch->id, 'refund_method' => 'card'],
        lines: [[
            'invoice_id' => $invoice->id,
            'invoice_item_id' => $invoice->items()->firstOrFail()->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'unit_price' => 100,
        ]],
    );

    expect((float) $return->refund_amount)->toBe(200.0)
        ->and($return->refundMethod->code)->toBe('card')
        ->and($return->refundMethod->name)->toBe('Card')
        ->and(CreditNote::where('return_id', $return->id)->exists())->toBeFalse()
        ->and(CashMovement::count())->toBe(0);
});

it('opens the return form with three lookup options and the invoice scanner ready', function (): void {
    $this->actingAs(returnUser(testBranch()));

    Livewire::test(CreateReturn::class)
        ->assertOk()
        ->assertFormSet(['return_basis' => ReturnResource::BASIS_SALE, 'items' => []])
        ->assertSee('Invoice number')
        ->assertSee('Customer')
        ->assertSee('Product and date')
        ->assertSee('Invoice number or till reference')
        ->assertDontSee('What is this return against?');
});

it('finds an invoice from a scanned printed reference and loads its original lines', function (string $reference): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $invoice = soldInvoice($branch, $product, returnCustomer());
    $invoice->update(['offline_reference' => 'TILL-RETURN-TEST', 'physical_reference' => 'PAPER-RETURN-TEST']);

    $live = Livewire::test(CreateReturn::class)
        ->set('data.invoice_code', '  '.$invoice->$reference.'  ')
        ->call('findInvoice')
        ->assertHasNoErrors()
        ->assertFormSet(['sale_invoice_id' => $invoice->id, 'branch_id' => $branch->id]);

    $line = collect($live->get('data.items'))->first();
    expect($line)->toMatchArray([
        'invoice_item_id' => $invoice->items()->first()->id,
        'quantity' => 0,
        'returnable' => 5.0,
        'unit_price' => 100.0,
    ]);
})->with(['invoice_number', 'offline_reference', 'physical_reference']);

it('clears the previous invoice when a scanned number cannot be found', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $invoice = soldInvoice($branch, returnProduct(), returnCustomer());

    Livewire::test(CreateReturn::class)
        ->set('data.invoice_code', $invoice->invoice_number)
        ->call('findInvoice')
        ->set('data.invoice_code', 'MISSING-INVOICE')
        ->call('findInvoice')
        ->assertHasErrors(['data.invoice_code'])
        ->assertFormSet(['sale_invoice_id' => null, 'items' => [], 'customer_id' => null]);
});

it('lists only the selected customers invoices and loads the chosen invoice', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, returnProduct(), $customer);
    $other = soldInvoice($branch, returnProduct(), returnCustomer());

    $live = Livewire::test(CreateReturn::class)
        ->set('data.return_basis', ReturnResource::BASIS_CUSTOMER)
        ->set('data.search_customer_id', $customer->id);

    $options = $live->instance()->form->getComponentByStatePath('sale_invoice_id')->getOptions();
    expect($options)->toHaveKey($invoice->id)->not->toHaveKey($other->id);

    $live->set('data.sale_invoice_id', $invoice->id)
        ->assertFormSet(['customer_id' => $customer->id]);
    expect(collect($live->get('data.items'))->pluck('name')->all())->toContain($invoice->items()->first()->product_name);
});

it('finds a product by a scanned barcode SKU or shop label and preserves its date filters', function (string $kind): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $product->update(['barcode' => 'QR-PRODUCT-123']);
    $invoice = soldInvoice($branch, $product, returnCustomer());
    $label = BarcodeLabel::create(['code' => 'LBL-RETURN-123', 'product_id' => $product->id, 'branch_id' => $branch->id]);
    if ($kind === 'deleted_label') {
        $label->delete();
    }
    $code = match ($kind) {
        'barcode' => $product->barcode,
        'sku' => $product->sku,
        default => $label->code,
    };
    $date = $invoice->created_at->toDateString();
    $live = Livewire::test(CreateReturn::class)
        ->set('data.return_basis', ReturnResource::BASIS_PRODUCT)
        ->set('data.invoice_from', $date.' 00:00')->set('data.invoice_until', $date.' 23:59')
        ->set('data.product_code', '  '.$code.'  ')->call('findProduct')
        ->assertHasNoErrors()
        ->assertFormSet(['product_id' => $product->id, 'invoice_from' => $date.' 00:00', 'invoice_until' => $date.' 23:59']);
    expect($live->instance()->form->getComponentByStatePath('sale_invoice_id')->getOptions())->toHaveKey($invoice->id);
    $live->set('data.sale_invoice_id', $invoice->id)
        ->set('data.product_code', 'UNKNOWN-PRODUCT')->call('findProduct')
        ->assertHasErrors(['data.product_code'])
        ->assertFormSet(['product_id' => null, 'sale_invoice_id' => null, 'items' => []]);
})->with(['barcode', 'sku', 'shop_label', 'deleted_label']);

it('filters product invoices by inclusive dates and loads every product on the chosen invoice', function (bool $matchedProductReturned): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $productA = returnProduct();
    $productB = returnProduct();
    $customer = returnCustomer();
    $old = soldInvoice($branch, $productA, $customer);
    soldInvoice($branch, $productB, $customer);
    $invoice = app(InvoiceService::class)->create(
        ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        [
            ['product_id' => $productA->id, 'product_name' => $productA->name, 'quantity' => 2, 'unit_price' => 100],
            ['product_id' => $productB->id, 'product_name' => $productB->name, 'quantity' => 3, 'unit_price' => 100],
        ],
        [['method' => 'cash', 'amount' => 500]],
    );
    $old->forceFill(['created_at' => '2025-01-01 10:00:00'])->save();
    $invoice->forceFill(['created_at' => '2025-06-15 23:59:59'])->save();

    if ($matchedProductReturned) {
        $source = $invoice->items()->where('product_id', $productA->id)->firstOrFail();
        app(ReturnService::class)->create(
            ['branch_id' => $branch->id, 'customer_id' => $customer->id, 'refund_method' => 'credit_note'],
            [['invoice_id' => $invoice->id, 'invoice_item_id' => $source->id, 'product_id' => $productA->id, 'quantity' => 2, 'unit_price' => 100]],
        );
    }

    $live = Livewire::test(CreateReturn::class)
        ->set('data.return_basis', ReturnResource::BASIS_PRODUCT)
        ->set('data.product_id', $productA->id)
        ->set('data.invoice_from', '2025-06-15 00:00')
        ->set('data.invoice_until', '2025-06-15 23:59');

    $options = $live->instance()->form->getComponentByStatePath('sale_invoice_id')->getOptions();
    expect($options)->toHaveKey($invoice->id)->not->toHaveKey($old->id);

    $live->set('data.sale_invoice_id', $invoice->id);
    $items = $live->get('data.items');
    expect(collect($items)->pluck('product_id')->all())->toBe([$productA->id, $productB->id]);
    $key = collect($items)->search(fn (array $item): bool => $item['product_id'] === $productB->id);

    $live->set('data.items.'.$key.'.quantity', 1)
        ->set('data.return_reason_id', ReturnReason::where('requires_note', false)->first()->id)
        ->set('data.refund_method', 'credit_note')
        ->call('create')->assertHasNoFormErrors();

    expect(ReturnDoc::latest('id')->firstOrFail()->items->pluck('product_id')->all())->toBe([$productB->id]);
})->with(['matching product available' => false, 'matching product already returned' => true]);

it('resets the invoice and quantities when lookup filters change', function (string $field, mixed $value): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, $product, $customer);

    Livewire::test(CreateReturn::class)
        ->set('data.return_basis', ReturnResource::BASIS_PRODUCT)
        ->set('data.product_id', $product->id)
        ->set('data.sale_invoice_id', $invoice->id)
        ->set('data.'.$field, $value)
        ->assertFormSet(['sale_invoice_id' => null, 'items' => [], 'name_customer_id' => null]);
})->with([
    'product' => ['product_id', null],
    'date from' => ['invoice_from', '2025-01-01'],
    'date to' => ['invoice_until', '2026-12-31'],
]);

it('returns exact invoice lines when the same product appears twice and uses the original price', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $invoice = soldInvoice($branch, returnProduct(), returnCustomer());
    $source = $invoice->items()->firstOrFail();
    $source->update(['quantity' => 2]);
    $second = $source->replicate();
    $second->fill(['quantity' => 3, 'unit_price' => 80])->save();

    $live = Livewire::test(CreateReturn::class)->set('data.invoice_code', $invoice->invoice_number)->call('findInvoice');
    $key = collect($live->get('data.items'))->search(fn (array $item): bool => $item['invoice_item_id'] === $second->id);
    $live->set('data.items.'.$key.'.quantity', 1)
        ->set('data.items.'.$key.'.unit_price', 9999)
        ->set('data.return_reason_id', ReturnReason::where('requires_note', false)->first()->id)
        ->set('data.refund_method', 'credit_note')
        ->call('create')->assertHasNoFormErrors();

    $item = ReturnDoc::firstOrFail()->items->sole();
    expect($item->invoice_item_id)->toBe($second->id)->and((float) $item->unit_price)->toBe(80.0);
});

it('shows previous quantities and allows returning all remaining items or clearing the selection', function (bool $legacy): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $invoice = soldInvoice($branch, returnProduct(), returnCustomer());
    $source = $invoice->items()->firstOrFail();
    $previous = app(ReturnService::class)->create(
        ['branch_id' => $branch->id, 'customer_id' => $invoice->customer_id, 'refund_method' => 'credit_note'],
        [['invoice_id' => $invoice->id, 'invoice_item_id' => $source->id, 'product_id' => $source->product_id, 'quantity' => 2, 'unit_price' => 100]],
    );

    if ($legacy) {
        $previous->items()->update(['invoice_item_id' => null]);
    }

    expect(ReturnResource::invoiceOptionsFor($source->product_id, $invoice->customer_id))->toHaveKey($invoice->id);

    $live = Livewire::test(CreateReturn::class)->set('data.invoice_code', $invoice->invoice_number)->call('findInvoice');
    expect(collect($live->get('data.items'))->first())->toMatchArray(['sold' => 5.0, 'returned' => 2.0, 'returnable' => 3.0, 'quantity' => 0]);
    $live->call('setReturnQuantities', true);
    expect(collect($live->get('data.items'))->first()['quantity'])->toBe(3.0);
    $live->call('setReturnQuantities', false);
    expect(collect($live->get('data.items'))->first()['quantity'])->toBe(0);
    $live->set('data.return_reason_id', ReturnReason::where('requires_note', false)->first()->id)
        ->call('create')->assertHasFormErrors(['items']);
    expect(ReturnDoc::count())->toBe(1);
})->with(['exact invoice line' => false, 'legacy product reference' => true]);

it('rolls back naming a walk-in customer when processing the return fails', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $invoice = soldWalkinInvoice($branch, returnProduct());
    $customer = returnCustomer();
    $live = Livewire::test(CreateReturn::class)->set('data.invoice_code', $invoice->invoice_number)->call('findInvoice');
    $key = array_key_first($live->get('data.items'));
    $live->set('data.name_customer_id', $customer->id)
        ->set('data.return_reason_id', ReturnReason::where('requires_note', false)->first()->id)
        ->set('data.items.'.$key.'.quantity', 6)
        ->set('data.items.'.$key.'.returnable', 100)
        ->call('create')->assertHasFormErrors(['items']);

    expect($invoice->refresh()->customer_id)->toBeNull()->and(ReturnDoc::count())->toBe(0);
});

it('refuses a return when a different customers invoice is submitted', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, returnProduct(), returnCustomer());
    $live = Livewire::test(CreateReturn::class)
        ->set('data.return_basis', ReturnResource::BASIS_CUSTOMER)
        ->set('data.search_customer_id', $customer->id)
        ->set('data.sale_invoice_id', $invoice->id)
        ->call('setReturnQuantities', true)
        ->set('data.return_reason_id', ReturnReason::where('requires_note', false)->first()->id)
        ->set('data.refund_method', 'credit_note')
        ->call('create')->assertHasFormErrors(['sale_invoice_id']);

    expect(ReturnDoc::count())->toBe(0);
});

it('requires date ranges to run forwards', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $invoice = soldInvoice($branch, returnProduct(), returnCustomer());

    Livewire::test(CreateReturn::class)
        ->set('data.return_basis', ReturnResource::BASIS_PRODUCT)
        ->set('data.product_id', $invoice->items()->first()->product_id)
        ->set('data.invoice_from', '2025-06-15')
        ->set('data.invoice_until', '2025-06-14')
        ->call('create')->assertHasFormErrors(['invoice_until']);

    expect(ReturnDoc::count())->toBe(0);
});

it('uses the quick return lookup and refund handlers from the menu without POS access', function (string $method): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    if ($method === 'cash') {
        openTestTill($branch, 500);
    }
    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, $product, $customer);
    $page = Livewire::test(CreateReturn::class)->assertSee('returnDocument')->assertSee('Confirm refund');
    expect(array_column($page->instance()->returnCustomers($customer->phone), 'id'))->toContain($customer->id);
    $sale = $page->instance()->returnLookup($invoice->invoice_number);
    expect($sale['ok'])->toBeTrue()->and($sale['sale']['invoice_id'])->toBe($invoice->id);
    $matches = $page->instance()->returnSearch(['basis' => 'customer', 'customer_id' => $customer->id]);
    expect(array_column($matches['invoices'], 'id'))->toContain($invoice->id);
    $payload = ['invoice_id' => $invoice->id, 'request_key' => 'menu-quick-return',
        'lines' => [['invoice_item_id' => $invoice->items()->first()->id, 'quantity' => 2]],
        'refund_method' => $method, 'add_back_to_stock' => true];
    $result = $page->instance()->createReturn($payload);
    expect($result['ok'])->toBeTrue(json_encode($result))->and($result['refund_amount'])->toBe(200.0);
    expect($page->instance()->createReturn($payload)['return_number'])->toBe($result['return_number']);
    expect(ReturnDoc::count())->toBe(1);
})->with(['cash', 'credit_note']);

it('holds menu returns in Return Box with the same required explanation as Quick Return', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    openTestTill($branch, 500);
    $invoice = soldInvoice($branch, returnProduct(), returnCustomer());
    $page = Livewire::test(CreateReturn::class);
    $payload = ['invoice_id' => $invoice->id, 'lines' => [['invoice_item_id' => $invoice->items()->first()->id, 'quantity' => 1]],
        'refund_method' => 'cash', 'add_back_to_stock' => false, 'in_return_box' => true];
    expect($page->instance()->createReturn($payload)['ok'])->toBeFalse();
    $result = $page->instance()->createReturn(array_merge($payload, ['stock_reason' => 'Awaiting inspection']));
    expect($result['ok'])->toBeTrue(json_encode($result));
    expect(ReturnDoc::first()->items->first()->is_in_return_box)->toBeTrue();
});

it('loads the shared return document script and includes no legacy create form', function (): void {
    $this->actingAs(returnUser(testBranch()));
    $this->get(tenantUrl('/app/returns/create'))->assertOk()->assertSee('function returnDocument', false)
        ->assertSee('retSwitchBasis', false)->assertDontSee('wire:submit="create"', false);
});

it('refuses a forged branch on the menu quick return endpoints', function (): void {
    $this->actingAs(returnUser(testBranch()));
    $otherBranch = testBranch();
    Livewire::test(CreateReturn::class)->set('returnBranchId', $otherBranch->id)
        ->call('returnLookup', 'ANY-INVOICE')->assertForbidden();
});

it('filters return invoices by time and rechecks the same range when processing', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $product = returnProduct();
    $invoice = soldInvoice($branch, $product, returnCustomer());
    $invoice->forceFill(['created_at' => '2026-11-10 10:30:59'])->save();
    expect(ReturnResource::invoiceOptionsFor($product->id, null, from: '2026-11-10 10:30', until: '2026-11-10 10:30'))
        ->toHaveKey($invoice->id);
    expect(ReturnResource::invoiceOptionsFor($product->id, null, from: '2026-11-10 10:31'))->toBe([]);
    expect(ReturnResource::invoiceOptionsFor($product->id, null, until: '2026-11-10 10:29'))->toBe([]);

    $page = Livewire::test(CreateReturn::class)
        ->set('data.return_basis', ReturnResource::BASIS_PRODUCT)->set('data.product_id', $product->id)
        ->set('data.invoice_from', '2026-11-10 10:31')->set('data.invoice_until', '2026-11-10 11:00')
        ->set('data.sale_invoice_id', $invoice->id);
    $key = array_key_first($page->get('data.items'));
    $page->set('data.return_reason_id', ReturnReason::where('triggers_damage', false)->firstOrFail()->id)
        ->set('data.items.'.$key.'.quantity', 1)->call('create')->assertHasFormErrors(['sale_invoice_id']);
    expect(ReturnDoc::count())->toBe(0);
});

it('shows a fully returned invoice with zero available quantities', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $invoice = soldInvoice($branch, returnProduct(), returnCustomer());
    $source = $invoice->items()->firstOrFail();
    app(ReturnService::class)->create(
        ['branch_id' => $branch->id, 'customer_id' => $invoice->customer_id, 'refund_method' => 'credit_note'],
        [['invoice_id' => $invoice->id, 'invoice_item_id' => $source->id, 'product_id' => $source->product_id, 'quantity' => 5, 'unit_price' => 100]],
    );

    $live = Livewire::test(CreateReturn::class)
        ->set('data.invoice_code', $invoice->invoice_number)->call('findInvoice')
        ->assertSee('retSale');
    expect(collect($live->get('data.items'))->first()['returnable'])->toEqual(0.0);
    expect(ReturnResource::invoiceOptionsFor($source->product_id, $invoice->customer_id))->not->toHaveKey($invoice->id);
});

it('excludes cancelled invoices from the scanner and search results', function (): void {
    $branch = testBranch();
    $this->actingAs(returnUser($branch));
    $invoice = soldInvoice($branch, returnProduct(), returnCustomer());
    $invoice->update(['order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CANCELLED)]);

    Livewire::test(CreateReturn::class)
        ->set('data.invoice_code', $invoice->invoice_number)->call('findInvoice')
        ->assertHasErrors(['data.invoice_code'])->assertFormSet(['sale_invoice_id' => null, 'items' => []]);
    expect(ReturnResource::invoiceOptionsFor(null, $invoice->customer_id))->not->toHaveKey($invoice->id);
});

it('prints a return receipt showing the return number and the credit note for the customer', function (): void {
    $branch = testBranch();
    $owner = returnUser($branch, 'isms_returns.access', 'isms_returns.create', 'isms_returns.view');
    $product = returnProduct();
    $customer = returnCustomer();
    $invoice = soldInvoice($branch, $product, $customer);
    $reason = ReturnReason::first();

    $this->actingAs($owner);
    $return = app(ReturnService::class)->create(
        header: ['customer_id' => $customer->id, 'branch_id' => $branch->id, 'refund_method' => 'credit_note'],
        lines: [[
            'product_id' => $product->id, 'invoice_id' => $invoice->id,
            'return_reason_code' => $reason->code, 'quantity' => 1, 'unit_price' => 100,
            'is_add_back_to_stock' => true,
        ]],
    );
    $cn = CreditNote::where('return_id', $return->id)->value('cn_number');

    foreach (['a4', 'thermal80'] as $paper) {
        $this->get(tenantUrl("/returns/{$return->id}/print/{$paper}"))
            ->assertOk()->assertSee($return->return_number)->assertSee($cn);
    }

    $stranger = userWithPermissions('isms_returns.access');
    $stranger->warehouses()->attach($branch->id);
    $this->actingAs($stranger)
        ->get(tenantUrl("/returns/{$return->id}/print/a4"))->assertForbidden();
});
