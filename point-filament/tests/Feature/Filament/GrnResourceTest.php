<?php

use App\Exceptions\StockReferenceException;
use App\Filament\Resources\GrnResource\Pages\CreateGrn;
use App\Filament\Resources\GrnResource\Pages\EditGrn;
use App\Filament\Resources\GrnResource\Pages\ListGrns;
use App\Filament\Resources\GrnResource\Pages\ViewGrn;
use App\Filament\Resources\SupplierPaymentResource\Pages\ManageSupplierPayments;
use App\Filament\Resources\SupplierResource\Pages\ListSuppliers;
use App\Filament\Resources\SupplierResource\Pages\ViewSupplier;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Models\Inventory\Grn;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\GrnStatus;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Permission;
use App\Models\Purchasing\Supplier;
use App\Models\Purchasing\SupplierLedger;
use App\Models\Purchasing\SupplierPayment;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\PurchaseOrderService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 3 (docs/migration-plan.md) — ported from GrnController + GrnService.
 * Covers the draft→confirm→delete lifecycle: create never touches stock,
 * confirm posts a purchase movement and syncs sale price, delete of a
 * confirmed GRN reverses stock, delete of a draft does not.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

/**
 * Creates the user AND binds CurrentContext to the given branch — Grn is
 * BranchScoped, and Livewire component tests don't run through the
 * ResolveBranchContext middleware (only real HTTP requests do), so the
 * "operationally selected branch" must be bound explicitly. Every test uses
 * this one branch consistently (not a second, separately-created one) so the
 * bound context always matches what's queried.
 */
function grnUser(Branch $branch): User
{
    $user = userWithPermissions('isms_grn.access', 'isms_grn.view', 'isms_grn.create', 'isms_grn.confirm', 'isms_grn.delete');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function grnProduct(bool $batchTracked = true): Product
{
    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);

    return Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 100,
        // Batch-tracked by default — this suite is about per-line lots,
        // batch numbers and expiry, which only apply when it's on.
        'is_batch_tracked' => $batchTracked,
    ]);
}

/**
 * An existing consignment of the product at the branch — the PO-import
 * handler seeds each line's sale_price from the product's most recent lot
 * ("Copied to the lot on confirm"), so a fixture with no lot at all would
 * come back blank.
 */
function grnLot(Branch $branch, Product $product, float $salePrice): StockBatch
{
    return StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'GRN-TEST-'.uniqid(),
        'received_quantity' => 10,
        'available_quantity' => 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $salePrice,
        'batch_cost' => 50,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

it('renders the GRN list page for a permitted user', function (): void {
    $this->actingAs(grnUser(testBranch()));

    $this->get(tenantUrl('/app/grns'))->assertOk();
});

it('creates a draft GRN with a generated grn_number and no stock effect yet', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $product = grnProduct();

    Livewire::test(CreateGrn::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50, 'sale_price' => 75],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $grn = Grn::where('branch_id', $branch->id)->firstOrFail();
    expect($grn->grn_number)->toStartWith('DOC-');
    expect($grn->reference)->toStartWith('GRN-');
    expect($grn->grn_status_id)->toBe(GrnStatus::DRAFT);
    expect((int) $grn->items()->firstOrFail()->unit_id)->toBe((int) $product->base_unit_id);
    expect((float) BranchStock::where('product_id', $product->id)->sum('quantity'))->toBe(0.0);
    expect(AuditLogModel::where('action', 'grn.created')->where('subject_id', $grn->id)->exists())->toBeTrue();
});

it('always shows the payment, locked until a supplier is selected', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $supplier = Supplier::create([
        'name' => 'Payment Supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);

    Livewire::test(CreateGrn::class)
        ->assertSee('Payments')
        ->assertSee('Choose the supplier first')
        ->assertFormFieldDisabled('payment_type')
        ->fillForm(['supplier_id' => $supplier->id])
        ->assertFormFieldEnabled('payment_type')
        ->assertDontSee('Choose the supplier first')
        ->assertSee('Payments')
        ->assertSee('Cash')
        ->assertSee('Card')
        ->assertSee('Bank transfer')
        ->assertSee('Cheque')
        ->assertSee('Split payment')
        ->set('data.payment_type', 'split')
        ->assertSet('data.payment_type', 'split')
        ->assertSee('Split payment allocations')
        ->assertSee('Payment allocations')
        ->assertSee('Add payment')
        ->set('data.payment_type', 'cheque')
        ->assertSee('Cheque details')
        ->assertSee('Cheque number')
        ->assertSee('Bank drawn on')
        ->assertDontSee('Bank branch')
        ->assertSee('Cheque maturity date')
        ->assertSee('Amount')
        ->set('data.payment_type', 'cash')
        ->assertDontSee('Cheque details')
        ->fillForm(['supplier_id' => null])
        ->assertSet('data.payment_type', null)
        ->assertFormFieldDisabled('payment_type');
});

it('requires a transaction reference for bank transfer GRN payments', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $supplier = Supplier::create([
        'name' => 'Bank Transfer Supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
    $product = grnProduct();

    Livewire::test(CreateGrn::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'payment_type' => PaymentMethod::BANK_TRANSFER,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 50, 'sale_price' => 75],
            ],
        ])
        ->call('create')
        ->assertHasFormErrors(['payment_reference']);
});

it('prefills the GRN cheque maturity date using the supplier period from tomorrow', function (): void {
    $this->travelTo('2026-12-04 12:00:00');
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $supplier = Supplier::create([
        'name' => 'Maturity Supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
        'cheque_maturity_period' => 'one_week',
    ]);

    $form = Livewire::test(CreateGrn::class);
    $form->fillForm(['supplier_id' => $supplier->id]);
    $form->set('data.payment_type', 'cheque');
    $form->assertSet('data.cheque_date', '2026-12-12');

    $supplier->update(['cheque_maturity_period' => 'one_month']);
    $form->set('data.supplier_id', null)
        ->set('data.supplier_id', $supplier->id)
        ->assertSet('data.cheque_date', '2027-01-05');

    $supplier->update([
        'cheque_maturity_period' => 'custom',
        'cheque_maturity_custom_value' => 2,
        'cheque_maturity_custom_unit' => 'weeks',
    ]);
    $form->set('data.supplier_id', null)
        ->set('data.supplier_id', $supplier->id)
        ->assertSet('data.cheque_date', '2026-12-19');
});

it('requires split payment allocations to equal the final net purchase total', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $supplier = Supplier::create([
        'name' => 'Split Payment Supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
    $product = grnProduct();

    $form = Livewire::test(CreateGrn::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'payment_type' => 'split',
            'payment_allocations' => [['method' => 'cash', 'amount' => '499.99']],
            'items' => [
                ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50, 'sale_price' => 75],
            ],
        ])
        ->call('create')
        ->assertHasFormErrors(['payment_allocations']);

    $form->set('data.payment_allocations.0.amount', '500.00')
        ->call('create')
        ->assertHasNoFormErrors();
});

it('prefills each split payment row with the remaining net purchase total', function (): void {
    $this->travelTo('2026-12-04 12:00:00');
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $supplier = Supplier::create([
        'name' => 'Split Payment Supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
        'cheque_maturity_period' => 'one_week',
    ]);
    $product = grnProduct();

    $form = Livewire::test(CreateGrn::class);
    $form->fillForm([
        'branch_id' => $branch->id,
        'supplier_id' => $supplier->id,
        'payment_type' => 'split',
        'items' => [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50, 'sale_price' => 75],
        ],
    ]);
    $form->callFormComponentAction('payment_allocations', 'add');
    expect(array_values($form->get('data.payment_allocations'))[0]['amount'])->toBe(500.0);

    $allocationKey = array_key_first($form->get('data.payment_allocations'));
    $form->set("data.payment_allocations.{$allocationKey}.amount", null);
    $form->set("data.payment_allocations.{$allocationKey}.method", 'cheque');
    $form->assertDontSee('Bank branch');
    expect($form->get("data.payment_allocations.{$allocationKey}.amount"))->toBe(500.0);
    expect($form->get("data.payment_allocations.{$allocationKey}.cheque_date"))->toBe('2026-12-12');

    $form->set("data.payment_allocations.{$allocationKey}.amount", 200);
    $form->callFormComponentAction('payment_allocations', 'add');
    expect(array_values($form->get('data.payment_allocations'))[1]['amount'])->toBe(300.0);
});

it('shows split payment details on the GRN and both confirm dialogs', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $supplier = Supplier::create([
        'name' => 'Payment Detail Supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
    $product = grnProduct();
    $grn = app(GrnService::class)->create(
        header: [
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'payment_details' => [
                'payment_type' => 'split',
                'payment_allocations' => [
                    ['method' => 'cash', 'amount' => '300.00'],
                    ['method' => 'cheque', 'amount' => '200.00', 'cheque_number' => 'CHQ-42', 'cheque_bank' => 'Example Bank', 'cheque_date' => '2026-12-12'],
                ],
            ],
        ],
        lines: [['product_id' => $product->id, 'unit_id' => null, 'quantity' => 10, 'unit_cost' => 50, 'sale_price' => 75, 'min_sale_price' => null]],
    );

    $view = Livewire::test(ViewGrn::class, ['record' => $grn->id])
        ->assertSee('Payment details')
        ->assertSee('300.00')
        ->assertSee('CHQ-42')
        ->assertSee('Example Bank')
        ->assertSee('2026-12-12')
        ->assertSee('Not posted')
        ->mountAction('confirm');
    expect($view->instance()->getMountedAction()->getModalContent()->render())
        ->toContain('Payment details', '200.00', 'CHQ-42', 'Example Bank', '2026-12-12');

    $list = Livewire::test(ListGrns::class)->mountTableAction('confirm', $grn);
    expect($list->instance()->getMountedAction()->getModalContent()->render())
        ->toContain('Payment details', '300.00', '200.00', 'CHQ-42');

    app(GrnService::class)->confirm($grn, $user->id);
    $payments = SupplierPayment::where('grn_id', $grn->id)->orderBy('id')->get();
    Livewire::test(ViewGrn::class, ['record' => $grn->id])
        ->assertSee($payments[0]->payment_number)
        ->assertSee($payments[1]->payment_number)
        ->assertSee('Pending / cheque issued')
        ->assertSee('Paid / cleared');

    $payments[1]->update(['status' => 'paid']);
    Livewire::test(ViewGrn::class, ['record' => $grn->id])
        ->assertSee($payments[1]->payment_number)
        ->assertDontSee('Pending / cheque issued');

    $payments[1]->delete();
    Livewire::test(ViewGrn::class, ['record' => $grn->id])
        ->assertSee($payments[1]->payment_number)
        ->assertSee('Deleted');
});

it('shows a single payment amount and handles a GRN without payment details', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $product = grnProduct();
    $supplier = Supplier::create([
        'name' => 'Single Payment Supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
    $grn = app(GrnService::class)->create(
        header: [
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'payment_details' => ['payment_type' => 'bank_transfer', 'payment_reference' => 'TRANSFER-123'],
        ],
        lines: [['product_id' => $product->id, 'unit_id' => null, 'quantity' => 2, 'unit_cost' => 50, 'sale_price' => 75, 'min_sale_price' => null]],
    );
    Livewire::test(ViewGrn::class, ['record' => $grn->id])
        ->assertSee('Bank transfer')
        ->assertSee('100.00')
        ->assertSee('TRANSFER-123');

    $grn->update(['payment_details' => null]);
    $view = Livewire::test(ViewGrn::class, ['record' => $grn->id])
        ->assertSee('No payment details recorded.')
        ->mountAction('confirm');
    expect($view->instance()->getMountedAction()->getModalContent()->render())
        ->toContain('No payment details recorded.');
});

it('prints essential GRN and payment details on both paper sizes', function (string $paper): void {
    $this->travelTo('2026-12-04 12:00:00');
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $supplier = Supplier::create([
        'name' => 'Print Supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
    $product = grnProduct();
    currentTestTenant()->settingsRow()->updateOrCreate([], TenantSetting::flatten([
        'invoice' => ['business_logo' => 'https://cdn.test/grn-logo.png'],
    ]));
    $grn = app(GrnService::class)->create(
        header: [
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'reference' => 'PRINT-123',
            'payment_details' => [
                'payment_type' => 'split',
                'payment_allocations' => [
                    ['method' => 'cash', 'amount' => '300.00'],
                    ['method' => 'cheque', 'amount' => '200.00', 'cheque_number' => 'PRINT-CHQ', 'cheque_bank' => 'Print Bank', 'cheque_date' => '2026-12-12'],
                ],
            ],
        ],
        lines: [['product_id' => $product->id, 'unit_id' => null, 'quantity' => 10, 'unit_cost' => 50, 'sale_price' => 75, 'min_sale_price' => null]],
    );

    Livewire::test(ViewGrn::class, ['record' => $grn->id])
        ->assertActionVisible('print80')
        ->assertActionVisible('printA4');

    $this->get(tenantUrl("/grns/{$grn->id}/print/{$paper}"))
        ->assertOk()
        ->assertSee('<img class="business-logo" src="https://cdn.test/grn-logo.png" alt="">', false)
        ->assertSee('PRINT-123')
        ->assertSee('Print Supplier')
        ->assertSee('Gold Ring')
        ->assertSee('500.00')
        ->assertSee('300.00')
        ->assertSee('200.00')
        ->assertSee('PRINT-CHQ')
        ->assertSee('Print Bank')
        ->assertSee('2026-12-12')
        ->assertSee('Not posted')
        ->assertSee($paper === 'a4' ? 'size: A4' : 'size: 80mm 297mm', false);

    app(GrnService::class)->confirm($grn, $user->id);
    $this->get(tenantUrl("/grns/{$grn->id}/print/{$paper}"))
        ->assertOk()
        ->assertSee('Paid / cleared')
        ->assertSee('Pending / cheque issued')
        ->assertDontSee('Not posted');
})->with(['a4', 'thermal80']);

it('enforces GRN print authorization and paper restrictions', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $product = grnProduct();
    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'unit_id' => null, 'quantity' => 1, 'unit_cost' => 50, 'sale_price' => 75, 'min_sale_price' => null]],
    );

    $this->get(tenantUrl("/grns/{$grn->id}/print/a5"))->assertNotFound();

    $user = userWithPermissions('isms_grn.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user)
        ->get(tenantUrl("/grns/{$grn->id}/print/a4"))
        ->assertForbidden();
});

it('does not print GRNs from another branch or workspace', function (): void {
    $branch = testBranch();
    $otherBranch = testBranch(['name' => 'Other branch']);
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();
    $otherBranchGrn = app(GrnService::class)->create(
        header: ['branch_id' => $otherBranch->id],
        lines: [['product_id' => $product->id, 'unit_id' => null, 'quantity' => 1, 'unit_cost' => 50, 'sale_price' => 75, 'min_sale_price' => null]],
    );

    $this->get(tenantUrl("/grns/{$otherBranchGrn->id}/print/a4"))->assertNotFound();

    $tenant = Tenant::create(['name' => 'Other tenant', 'slug' => 'print-other-tenant', 'status' => Tenant::STATUS_ACTIVE]);
    $otherTenantGrn = app(CurrentContext::class)->runForTenant($tenant, function (): Grn {
        $branch = testBranch();

        return Grn::create(['branch_id' => $branch->id, 'grn_number' => 'OTHER-GRN', 'grn_status_id' => GrnStatus::DRAFT]);
    });

    $this->get(tenantUrl("/grns/{$otherTenantGrn->id}/print/a4"))->assertNotFound();
});

it('posts GRN payments on confirmation and reflects them on supplier pages', function (): void {
    $this->travelTo('2026-12-04 12:00:00');
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $supplier = Supplier::create([
        'name' => 'GRN Payment Supplier',
        'credit_limit' => 200,
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
    $product = grnProduct();

    Livewire::test(CreateGrn::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'payment_type' => 'split',
            'payment_allocations' => [
                ['method' => PaymentMethod::BANK_TRANSFER, 'amount' => '300.00', 'reference' => 'BANK-TRX-1'],
                [
                    'method' => PaymentMethod::CHEQUE,
                    'amount' => '200.00',
                    'cheque_number' => 'GRN-CHQ-1',
                    'cheque_bank' => 'Example Bank',
                    'cheque_date' => '2026-12-12',
                ],
            ],
            'items' => [
                ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50, 'sale_price' => 75],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $grn = Grn::where('branch_id', $branch->id)->firstOrFail();
    expect($grn->payment_details['payment_type'])->toBe('split')
        ->and(SupplierPayment::where('grn_id', $grn->id)->count())->toBe(0)
        ->and($supplier->fresh()->outstanding_balance)->toBe('0.00');

    Livewire::test(EditGrn::class, ['record' => $grn->id])
        ->assertSet('data.payment_type', 'split')
        ->set('data.note', 'Payment details retained on draft')
        ->call('save')
        ->assertHasNoFormErrors();
    expect($grn->fresh()->payment_details['payment_allocations'])->toHaveCount(2);

    app(GrnService::class)->confirm($grn, $user->id);

    $payments = SupplierPayment::where('grn_id', $grn->id)->orderBy('id')->get();
    expect($payments)->toHaveCount(2)
        ->and($payments[0]->paymentMethod->code)->toBe(PaymentMethod::BANK_TRANSFER)
        ->and($payments[0]->amount)->toBe('300.00')
        ->and($payments[0]->reference)->toBe('BANK-TRX-1')
        ->and($payments[0]->status)->toBe('paid')
        ->and($payments[0]->invoice_reference)->toBe($grn->grn_number)
        ->and($payments[1]->paymentMethod->code)->toBe(PaymentMethod::CHEQUE)
        ->and($payments[1]->amount)->toBe('200.00')
        ->and($payments[1]->status)->toBe('pending')
        ->and($supplier->fresh()->outstanding_balance)->toBe('200.00')
        ->and(SupplierLedger::where('supplier_id', $supplier->id)->count())->toBe(2);

    $viewer = userWithPermissions(
        'isms_suppliers.access',
        'isms_suppliers.view',
        'isms_supplier_payments.access',
        'isms_supplier_payments.view',
    );
    $viewer->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($viewer);

    Livewire::test(ViewSupplier::class, ['record' => $supplier->id])
        ->assertSee($payments[0]->payment_number)
        ->assertSee($payments[1]->payment_number)
        ->assertSee('Pending / cheque issued');
    Livewire::test(ListSuppliers::class)
        ->assertTableColumnStateSet('outstanding_balance', '200.00', $supplier);
    Livewire::test(ManageSupplierPayments::class)
        ->assertCanSeeTableRecords($payments);
});

it('edits a draft from its view page without affecting stock, then confirms the edited lines', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();
    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id, 'reference' => 'Before'],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50, 'sale_price' => 75]],
    );

    Livewire::test(ViewGrn::class, ['record' => $grn->id])->assertActionVisible('edit');
    $edit = Livewire::test(EditGrn::class, ['record' => $grn->id])
        ->assertFormSet(['reference' => 'Before']);
    expect((float) array_values($edit->get('data.items'))[0]['quantity'])->toBe(10.0);
    $edit
        ->fillForm([
            'branch_id' => $branch->id,
            'reference' => 'After',
            'items' => [['product_id' => $product->id, 'quantity' => 4, 'unit_cost' => 60, 'sale_price' => 90]],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($grn->refresh()->reference)->toBe('After')
        ->and((float) $grn->items()->firstOrFail()->quantity)->toBe(4.0)
        ->and((float) BranchStock::where('product_id', $product->id)->sum('quantity'))->toBe(0.0)
        ->and(StockBatch::where('grn_id', $grn->id)->exists())->toBeFalse();

    app(GrnService::class)->confirm($grn, $user->id);
    expect((float) BranchStock::where('product_id', $product->id)->sum('quantity'))->toBe(4.0)
        ->and((float) StockBatch::where('grn_id', $grn->id)->firstOrFail()->sale_price)->toBe(90.0);
});

it('requires GRN create permission to edit a draft', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $product = grnProduct();
    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 1, 'sale_price' => 75]],
    );
    $viewer = userWithPermissions('isms_grn.access', 'isms_grn.view');
    $viewer->warehouses()->attach($branch->id);
    $this->actingAs($viewer);

    Livewire::test(ViewGrn::class, ['record' => $grn->id])->assertActionHidden('edit');
    $this->get(tenantUrl('/app/grns/'.$grn->id.'/edit'))->assertForbidden();
});

it('preserves existing line details on an unchanged draft edit', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $product = grnProduct();
    $product->update(['is_serial_tracked' => true, 'is_expiry_tracked' => true]);
    $unit = UnitOfMeasure::create(['name' => 'Dozen', 'code' => 'DOZ', 'is_active' => true]);
    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [[
            'product_id' => $product->id, 'unit_id' => $unit->id, 'quantity' => 2,
            'unit_cost' => 50, 'sale_price' => 75, 'batch_cost' => 55,
            'expiry_date' => '2028-01-02', 'manufacture_date' => '2026-01-02',
            'serial_numbers' => ['SER-A', 'SER-B'],
        ]],
    );

    Livewire::test(EditGrn::class, ['record' => $grn->id])->call('save')->assertHasNoFormErrors();
    $item = $grn->items()->firstOrFail();
    expect($item->unit_id)->toBe($unit->id)
        ->and($item->batch_cost)->toBeNull()
        ->and((float) $item->unit_cost)->toBe(55.0)
        ->and($item->expiry_date->toDateString())->toBe('2028-01-02')
        ->and($item->manufacture_date->toDateString())->toBe('2026-01-02')
        ->and($item->serial_numbers)->toBe(['SER-A', 'SER-B']);
});

it('rejects a save when a draft was confirmed after the edit page opened', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();
    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'sale_price' => 75]],
    );
    $edit = Livewire::test(EditGrn::class, ['record' => $grn->id]);
    app(GrnService::class)->confirm($grn, $user->id);
    $edit->fillForm(['reference' => 'Too late'])->call('save')->assertNotFound();
    expect($grn->refresh()->reference)->not->toBe('Too late')
        ->and((float) $grn->items()->firstOrFail()->quantity)->toBe(10.0);
});

it('refuses to edit confirmed or deleted GRNs, including a stale draft instance', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();
    $service = app(GrnService::class);
    $grn = $service->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'sale_price' => 75]],
    );
    $stale = clone $grn;
    $service->confirm($grn, $user->id);

    Livewire::test(ViewGrn::class, ['record' => $grn->id])->assertActionHidden('edit');
    $this->get(tenantUrl('/app/grns/'.$grn->id.'/edit'))->assertForbidden();
    expect(fn () => $service->updateDraft($stale, ['reference' => 'Changed'], []))
        ->toThrow(InvalidArgumentException::class, 'Only draft GRNs can be edited.');
    expect((float) $grn->items()->firstOrFail()->quantity)->toBe(10.0);

    $draft = $service->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 1, 'sale_price' => 75]],
    );
    $service->delete($draft, $user->id);
    Livewire::test(ViewGrn::class, ['record' => $draft->id])->assertActionHidden('edit');
    $this->get(tenantUrl('/app/grns/'.$draft->id.'/edit'))->assertForbidden();
});

it('gives every confirmed line an internal batch number and no other identifier', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();

    Livewire::test(CreateGrn::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50, 'sale_price' => 75],
                ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 60, 'sale_price' => 80],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $grn = Grn::where('branch_id', $branch->id)->firstOrFail();
    expect($grn->items)->toHaveCount(2);

    app(GrnService::class)->confirm($grn, $user->id);

    // The lot's internal BATCH- number, minted at confirm, is the sole
    // identifier a consignment gets — the supplier's own printed number is no
    // longer captured anywhere.
    $lots = StockBatch::where('grn_id', $grn->id)->get();
    expect($lots)->toHaveCount(2);
    expect($lots->every(fn ($lot) => str_starts_with((string) $lot->internal_batch_number, 'BATCH-')))->toBeTrue();
    expect($lots->pluck('internal_batch_number')->unique())->toHaveCount(2);
});

it('confirming a draft GRN posts a stock movement and prices the lot', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 75, 'sale_price' => 75]],
    );

    Livewire::test(ListGrns::class)
        ->callTableAction('confirm', $grn)
        ->assertHasNoTableActionErrors();

    $grn->refresh();
    expect($grn->grn_status_id)->toBe(GrnStatus::CONFIRMED);
    expect($grn->confirmed_by)->toBe($user->id);
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(10.0);
    // The lot — not the product — owns the selling price now.
    $lot = StockBatch::where('product_id', $product->id)->where('branch_id', $branch->id)->firstOrFail();
    expect((float) $lot->sale_price)->toBe(75.0);
    expect((float) $lot->available_quantity)->toBe(10.0);
    expect((int) $lot->grn_item_id)->toBe((int) $grn->items->first()->id);
    expect((int) $lot->grn_id)->toBe((int) $grn->id);
    expect(AuditLogModel::where('action', 'grn.confirmed')->where('subject_id', $grn->id)->exists())->toBeTrue();
});

it('hides confirm for an already-confirmed GRN', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 75, 'sale_price' => 75]],
    );
    app(GrnService::class)->confirm($grn, $user->id);

    Livewire::test(ListGrns::class)
        ->assertTableActionHidden('confirm', $grn->refresh());
});

it('deleting a confirmed GRN reverses its stock movement and credits the supplier', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();
    $supplier = Supplier::create(['name' => 'Acme Gems', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 75, 'sale_price' => 75]],
    );
    app(GrnService::class)->confirm($grn, $user->id);
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(10.0);

    Livewire::test(ListGrns::class)
        ->callTableAction('delete', $grn->refresh())
        ->assertHasNoTableActionErrors()
        ->assertNotified();

    expect($grn->refresh()->grn_status_id)->toBe(GrnStatus::DELETED);
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(0.0);
    expect($supplier->refresh()->outstanding_balance)->toBe('0.00');
});

it('deleting a draft GRN does not touch stock', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 75]],
    );

    Livewire::test(ListGrns::class)
        ->callTableAction('delete', $grn)
        ->assertHasNoTableActionErrors();

    expect($grn->refresh()->grn_status_id)->toBe(GrnStatus::DELETED);
    expect(BranchStock::where('product_id', $product->id)->exists())->toBeFalse();
});

it('hides the supplier and purchase order fields when those modules are not accessible', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));

    Livewire::test(CreateGrn::class)
        ->assertFormFieldHidden('supplier_id')
        ->assertFormFieldHidden('purchase_order_id');
});

it('hides supplier, purchase order, and payments when supplier entitlement is missing', function (): void {
    $branch = testBranch();
    $user = userWithPermissions(
        'isms_grn.access', 'isms_grn.create', 'isms_grn.confirm', 'isms_grn.delete',
        'isms_suppliers.access', 'isms_purchase_orders.access',
    );
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    currentTestTenant()->entitlements()->sync(
        Permission::whereIn('name', [
            'isms_grn.access',
            'isms_grn.create',
            'isms_grn.confirm',
            'isms_grn.delete',
            'isms_purchase_orders.access',
        ])->pluck('id'),
    );
    currentTestTenant()->flushEntitlementCache();

    $this->actingAs($user);

    Livewire::test(CreateGrn::class)
        ->assertFormFieldHidden('supplier_id')
        ->assertFormFieldHidden('purchase_order_id')
        ->assertDontSee('Payments');
});

it('shows the supplier and purchase order fields when those modules are accessible', function (): void {
    $branch = testBranch();
    $user = userWithPermissions(
        'isms_grn.access', 'isms_grn.create', 'isms_grn.confirm', 'isms_grn.delete',
        'isms_suppliers.access', 'isms_purchase_orders.access',
    );
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    Livewire::test(CreateGrn::class)
        ->assertFormFieldVisible('supplier_id')
        ->assertFormFieldVisible('purchase_order_id');
});

it('locks the purchase order selector until a supplier is selected', function (): void {
    $branch = testBranch();
    $user = userWithPermissions(
        'isms_grn.access', 'isms_grn.create', 'isms_grn.confirm', 'isms_grn.delete',
        'isms_suppliers.access', 'isms_purchase_orders.access',
    );
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);
    $supplier = Supplier::create(['name' => 'Acme Gems', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);

    Livewire::test(CreateGrn::class)
        ->assertFormFieldDisabled('purchase_order_id')
        ->set('data.supplier_id', $supplier->id)
        ->assertFormFieldEnabled('purchase_order_id');
});

it('offers only receivable (confirmed or later, non-cancelled) purchase orders of the selected supplier', function (): void {
    $branch = testBranch();
    $user = userWithPermissions(
        'isms_grn.access', 'isms_grn.create', 'isms_grn.confirm', 'isms_grn.delete',
        'isms_suppliers.access', 'isms_purchase_orders.access',
    );
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);
    $supplier = Supplier::create(['name' => 'Acme Gems', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    $product = grnProduct();
    grnLot($branch, $product, 100.0);

    // Still awaiting review — not offered until someone confirms it.
    $draft = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => $supplier->id, 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 7, 'unit_cost' => 45]],
    );
    // Confirmed but not yet sent — already receivable.
    $confirmed = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => $supplier->id, 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50]],
    );
    app(PurchaseOrderService::class)->confirm($confirmed, 1);
    $sent = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => $supplier->id, 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 40]],
    );
    app(PurchaseOrderService::class)->confirm($sent, 1);
    app(PurchaseOrderService::class)->send($sent);
    $cancelled = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => $supplier->id, 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 30]],
    );
    app(PurchaseOrderService::class)->cancel($cancelled, 'Superseded');

    $live = Livewire::test(CreateGrn::class)
        ->set('data.supplier_id', $supplier->id);

    // The selector is only unlocked once a supplier is picked, and its
    // server-rendered option list (JSON inside the Alpine select state) then
    // exposes every receivable PO of that supplier — confirmed or later,
    // never a draft still awaiting review and never a cancelled one.
    $live
        ->assertFormFieldEnabled('purchase_order_id')
        ->assertDontSee($draft->po_number)
        ->assertSee($confirmed->po_number)
        ->assertSee($sent->po_number)
        ->assertDontSee($cancelled->po_number);

    // Selecting a confirmed-but-not-sent PO drops its outstanding lines into
    // the repeater, proving a not-yet-sent (but confirmed) order is
    // receivable end to end.
    $live
        ->set('data.purchase_order_id', $confirmed->id)
        ->assertFormSet([
            'purchase_order_id' => $confirmed->id,
            'items' => [
                ['product_id' => $product->id, 'unit_id' => (int) $product->base_unit_id, 'quantity' => 10.0, 'unit_cost' => 50.0, 'sale_price' => 100.0],
            ],
        ]);
});

it('selecting a purchase order prefills the editable items repeater with its outstanding lines', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $product = grnProduct();
    grnLot($branch, $product, 100.0);
    $supplier = Supplier::create(['name' => 'Acme Gems', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);

    $po = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => $supplier->id, 'branch_id' => $branch->id],
        lines: [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50],
        ],
    );
    app(PurchaseOrderService::class)->confirm($po, 1);
    app(PurchaseOrderService::class)->send($po);

    Livewire::test(CreateGrn::class)
        ->set('data.purchase_order_id', $po->id)
        ->assertFormSet([
            'purchase_order_id' => $po->id,
            'items' => [
                ['product_id' => $product->id, 'unit_id' => (int) $product->base_unit_id, 'quantity' => 10.0, 'unit_cost' => 50.0, 'sale_price' => 100.0],
            ],
        ])
        ->set('data.items.0.quantity', 8)
        ->set('data.items.0.unit_cost', 60)
        ->assertFormSet([
            'items' => [
                ['product_id' => $product->id, 'unit_id' => (int) $product->base_unit_id, 'quantity' => 8, 'unit_cost' => 60, 'sale_price' => 100],
            ],
        ]);
});

it('selecting a purchase order only prefills lines that still have outstanding quantity', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $productA = grnProduct();
    $productB = Product::create([
        'name' => 'Silver Chain', 'sku' => 'JWL-GEN-002', 'main_category_id' => $productA->main_category_id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 50,
    ]);
    grnLot($branch, $productB, 50.0);
    $supplier = Supplier::create(['name' => 'Acme Gems', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);

    $po = app(PurchaseOrderService::class)->create(
        header: ['supplier_id' => $supplier->id, 'branch_id' => $branch->id],
        lines: [
            ['product_id' => $productA->id, 'quantity' => 10, 'unit_cost' => 50],
            ['product_id' => $productB->id, 'quantity' => 5, 'unit_cost' => 20],
        ],
    );
    app(PurchaseOrderService::class)->confirm($po, 1);
    app(PurchaseOrderService::class)->send($po);
    app(PurchaseOrderService::class)->applyGrnReceipt($po, [$productA->id => 10.0]);

    Livewire::test(CreateGrn::class)
        ->set('data.purchase_order_id', $po->id)
        ->assertFormSet([
            'items' => [
                ['product_id' => $productB->id, 'unit_id' => (int) $productB->base_unit_id, 'quantity' => 5.0, 'unit_cost' => 20.0, 'sale_price' => 50.0],
            ],
        ]);
});

it('automatically fills the unit from the product instead of asking for one', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $product = grnProduct();

    Livewire::test(CreateGrn::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 40, 'sale_price' => 75],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $grn = Grn::where('branch_id', $branch->id)->firstOrFail();
    expect((int) $grn->items()->firstOrFail()->unit_id)->toBe((int) $product->base_unit_id);
});

it('respects a unit that is supplied explicitly, and follows the product when blank', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $product = grnProduct();
    $otherUnit = UnitOfMeasure::create(['name' => 'Dozen', 'code' => 'DOZ', 'is_active' => true]);

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [
            ['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 40],
            ['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 40, 'unit_id' => $otherUnit->id],
        ],
    );

    expect($grn->items()->count())->toBe(2);
    expect((int) $grn->items()->orderBy('id')->first()->unit_id)->toBe((int) $product->base_unit_id);
    expect((int) $grn->items()->orderByDesc('id')->first()->unit_id)->toBe((int) $otherUnit->id);
});

it('confirms a draft GRN from its own view page header action', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 75, 'sale_price' => 75]],
    );

    Livewire::test(ViewGrn::class, ['record' => $grn->id])
        ->callAction('confirm')
        ->assertHasNoActionErrors()
        ->assertActionHidden('edit');

    expect($grn->refresh()->grn_status_id)->toBe(GrnStatus::CONFIRMED);
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(10.0);
});

it('deletes a GRN from its own view page header action', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 75]],
    );

    Livewire::test(ViewGrn::class, ['record' => $grn->id])
        ->callAction('delete')
        ->assertHasNoActionErrors();

    expect($grn->refresh()->grn_status_id)->toBe(GrnStatus::DELETED);
});

it('gives the GRN status a distinguishing color instead of the default gray for every state', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 75, 'sale_price' => 75]],
    );

    expect($grn->grnStatus->color)->toBe('gray');

    app(GrnService::class)->confirm($grn, $user->id);
    expect($grn->refresh()->grnStatus->color)->toBe('green');
});

it('confirming a GRN creates serials on file for any product whose line carries them', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();

    // No tracking flag anywhere — serials are data-driven: a line that names
    // them creates them, for any product.
    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 50, 'sale_price' => 75, 'serial_numbers' => 'SN-GRN-1,SN-GRN-2']],
    );
    app(GrnService::class)->confirm($grn, $user->id);

    $lot = StockBatch::where('product_id', $product->id)->where('branch_id', $branch->id)->firstOrFail();
    $serials = ProductSerial::where('product_id', $product->id)->get();
    expect($serials)->toHaveCount(2);
    expect($serials->pluck('serial_number')->sort()->values()->all())->toBe(['SN-GRN-1', 'SN-GRN-2']);
    expect($serials->every(fn ($s) => (int) $s->stock_batch_id === (int) $lot->id))->toBeTrue();
    expect($serials->every(fn ($s) => (int) $s->branch_id === (int) $branch->id))->toBeTrue();
    expect($serials->every(fn ($s) => $s->status_id === Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE)))->toBeTrue();
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(2.0);
});

it('refuses to confirm a GRN whose line serial count does not match its quantity', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 50, 'sale_price' => 75, 'serial_numbers' => 'SN-GRN-1,SN-GRN-2']],
    );

    expect(fn () => app(GrnService::class)->confirm($grn, $user->id))
        ->toThrow(StockReferenceException::class, 'Product Gold Ring: expected 3 serial number(s) but received 2');

    $grn->refresh();
    expect($grn->grn_status_id)->toBe(GrnStatus::DRAFT);
    expect(BranchStock::where('product_id', $product->id)->exists())->toBeFalse();
});

it('refuses to confirm a GRN whose line has no selling price, leaving the receipt draft', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 75]],
    );

    expect(fn () => app(GrnService::class)->confirm($grn, $user->id))
        ->toThrow(StockReferenceException::class, 'Product Gold Ring: no sale price on file — set a selling price on this GRN line before confirming.');

    $grn->refresh();
    expect($grn->grn_status_id)->toBe(GrnStatus::DRAFT);
    expect(BranchStock::where('product_id', $product->id)->exists())->toBeFalse();
    expect(StockBatch::where('product_id', $product->id)->exists())->toBeFalse();
});

it('refuses to confirm a GRN for a serial-tracked product whose line names no serials', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();
    $product->update(['is_serial_tracked' => true]);

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 50, 'sale_price' => 75]],
    );

    expect(fn () => app(GrnService::class)->confirm($grn, $user->id))
        ->toThrow(StockReferenceException::class, 'Product Gold Ring: expected 3 serial number(s) but received 0');

    $grn->refresh();
    expect($grn->grn_status_id)->toBe(GrnStatus::DRAFT);
    expect(BranchStock::where('product_id', $product->id)->exists())->toBeFalse();
    expect(StockBatch::where('product_id', $product->id)->exists())->toBeFalse();
});

it('confirms a GRN for a serial-tracked product when every unit is named', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();
    $product->update(['is_serial_tracked' => true]);

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 50, 'sale_price' => 75, 'serial_numbers' => 'SN-TRACK-1,SN-TRACK-2']],
    );
    app(GrnService::class)->confirm($grn, $user->id);

    expect($grn->refresh()->grn_status_id)->toBe(GrnStatus::CONFIRMED);
    expect(ProductSerial::where('product_id', $product->id)->count())->toBe(2);
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(2.0);
});

it('normalizes serial numbers passed as an array through the item mutator', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();

    // The GRN form's serial repeater emits rows as a plain array of values;
    // the same shape must survive the GrnItem mutator and confirm.
    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 50, 'sale_price' => 75, 'serial_numbers' => ['SN-ARR-1', ' SN-ARR-2 ']]],
    );
    expect($grn->items()->firstOrFail()->serial_numbers)->toBe(['SN-ARR-1', 'SN-ARR-2']);

    app(GrnService::class)->confirm($grn, $user->id);
    expect(ProductSerial::where('product_id', $product->id)->pluck('serial_number')->sort()->values()->all())->toBe(['SN-ARR-1', 'SN-ARR-2']);
});

it('hides the expiry field for products without the expiry-tracking flag', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $product = grnProduct();

    Livewire::test(CreateGrn::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 40, 'sale_price' => 75],
            ],
        ])
        ->assertFormFieldHidden('items.0.expiry_date')
        ->assertFormFieldHidden('items.0.manufacture_date');
});

it('shows the expiry field, and requires it, for an expiry-tracked product', function (): void {
    $branch = testBranch();
    $this->actingAs(grnUser($branch));
    $product = grnProduct();
    $product->update(['is_expiry_tracked' => true]);

    $live = Livewire::test(CreateGrn::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 40, 'sale_price' => 75],
            ],
        ]);

    // Tracked product: the field renders...
    $live->assertFormFieldVisible('items.0.expiry_date');
    $live->assertFormFieldVisible('items.0.manufacture_date');

    // ...and its absence fails the create.
    $live->call('create')->assertHasFormErrors(['items.0.expiry_date']);

    // With an expiry date the create passes.
    $live->set('data.items.0.expiry_date', now()->addMonths(6)->toDateString())
        ->call('create')
        ->assertHasNoFormErrors();
});

it('confirms a GRN for an expiry-tracked product only when the line carries an expiry date', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();
    $product->update(['is_expiry_tracked' => true]);

    // Drafts may be saved without it — the strictness lands at confirm, where
    // the batch is minted.
    $missing = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50, 'sale_price' => 75]],
    );
    expect(fn () => app(GrnService::class)->confirm($missing, $user->id))
        ->toThrow(StockReferenceException::class, 'expiry');

    $ok = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50, 'sale_price' => 75, 'expiry_date' => now()->addMonths(6)->toDateString()]],
    );
    app(GrnService::class)->confirm($ok, $user->id);

    expect($ok->refresh()->grn_status_id)->toBe(GrnStatus::CONFIRMED);
    $lot = StockBatch::where('grn_id', $ok->id)->firstOrFail();
    expect($lot->expiry_date->toDateString())->toBe(now()->addMonths(6)->toDateString());
    expect((float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(10.0);
});

it('confirms a GRN line without any expiry date for a product without the flag', function (): void {
    $branch = testBranch();
    $user = grnUser($branch);
    $this->actingAs($user);
    $product = grnProduct();

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50, 'sale_price' => 75]],
    );
    app(GrnService::class)->confirm($grn, $user->id);

    expect($grn->refresh()->grn_status_id)->toBe(GrnStatus::CONFIRMED);
    expect(StockBatch::where('grn_id', $grn->id)->firstOrFail()->expiry_date)->toBeNull();
});
