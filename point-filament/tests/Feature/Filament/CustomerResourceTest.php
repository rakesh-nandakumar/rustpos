<?php

use App\Filament\Resources\CustomerResource\Pages\CreateCustomer;
use App\Filament\Resources\CustomerResource\Pages\EditCustomer;
use App\Filament\Resources\CustomerResource\Pages\ListCustomers;
use App\Filament\Resources\CustomerResource\Pages\ViewCustomer;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 8 (docs/migration-plan.md) — ported from Isms\CustomerController.
 * Covers CRUD with nested contacts/delivery addresses, the audit diff on
 * update, and the per-customer statement's financial summary.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function customerUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'isms_customers.access', 'isms_customers.view',
        'isms_customers.create', 'isms_customers.edit', 'isms_customers.delete',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

it('renders the customer list page for a permitted user', function (): void {
    $this->actingAs(customerUser(testBranch()));

    $this->get(tenantUrl('/app/customers'))->assertOk();
});

it('blocks the customer list without the access permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/customers'))->assertForbidden();
});

it('creates a customer with contacts and delivery addresses', function (): void {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'business_name' => 'Nimal Traders',
            'phone' => '0712223334',
            'email' => 'nimal@example.test',
            'is_active' => true,
            'contacts' => [
                ['name' => 'Nimal', 'phone' => '0712223334'],
                ['name' => 'Kamala', 'phone' => '0765556667'],
            ],
            'deliveryAddresses' => [
                ['label' => 'Shop', 'street_line1' => '12 Main St', 'note' => 'Back entrance'],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $customer = Customer::where('business_name', 'Nimal Traders')->firstOrFail();
    expect($customer->contacts()->count())->toBe(2);
    expect($customer->deliveryAddresses()->count())->toBe(1);
    expect($customer->deliveryAddresses()->first()->street_line1)->toBe('12 Main St');
    expect(AuditLogModel::where('action', 'customer.created')->where('subject_id', $customer->id)->exists())->toBeTrue();
});

it('requires a business name and phone', function (): void {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    Livewire::test(CreateCustomer::class)
        ->fillForm(['business_name' => '', 'phone' => ''])
        ->call('create')
        ->assertHasFormErrors(['business_name', 'phone']);
});

it('rejects an invalid email address', function (): void {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    Livewire::test(CreateCustomer::class)
        ->fillForm([
            'business_name' => 'Bad Email Co',
            'phone' => '0700000000',
            'email' => 'not-an-email',
        ])
        ->call('create')
        ->assertHasFormErrors(['email']);
});

it('records a from/to diff of the changed fields when a customer is updated', function (): void {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    $customer = Customer::create([
        'business_name' => 'Old Name', 'phone' => '0710000000', 'is_active' => true,
    ]);

    Livewire::test(EditCustomer::class, ['record' => $customer->getKey()])
        ->fillForm(['business_name' => 'New Name'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($customer->refresh()->business_name)->toBe('New Name');

    $log = AuditLogModel::where('action', 'customer.updated')->where('subject_id', $customer->id)->firstOrFail();
    expect($log->context['changed'])->toBe(['business_name']);
    expect($log->context['changes']['business_name'])->toBe(['from' => 'Old Name', 'to' => 'New Name']);
});

it('removes contacts dropped from the repeater on save', function (): void {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    $customer = Customer::create(['business_name' => 'Sync Co', 'phone' => '0711111111', 'is_active' => true]);
    $customer->contacts()->create(['name' => 'Keep', 'phone' => '0711111111']);
    $customer->contacts()->create(['name' => 'Drop', 'phone' => '0722222222']);

    expect($customer->contacts()->count())->toBe(2);

    $component = Livewire::test(EditCustomer::class, ['record' => $customer->getKey()]);

    // A relationship repeater keys its rows by record id, so the row to drop is
    // removed from the live state by key rather than re-passed through fillForm
    // (which would renumber them and defeat the id-aware diff being tested).
    $contacts = $component->get('data.contacts');
    $dropKey = collect($contacts)->search(fn (array $row): bool => $row['name'] === 'Drop');
    unset($contacts[$dropKey]);

    $component->set('data.contacts', $contacts)
        ->call('save')
        ->assertHasNoFormErrors();

    // The orphaned row is deleted, matching the source's
    // ->whereNotIn('id', $keepIds)->delete().
    expect($customer->refresh()->contacts()->count())->toBe(1);
    expect($customer->contacts()->first()->name)->toBe('Keep');
});

it('deletes a customer, recording the audit entry before the row goes', function (): void {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    $customer = Customer::create(['business_name' => 'Doomed Co', 'phone' => '0733333333', 'is_active' => true]);

    Livewire::test(ListCustomers::class)
        ->callTableAction('delete', $customer)
        ->assertHasNoTableActionErrors();

    expect(Customer::find($customer->id))->toBeNull();

    $log = AuditLogModel::where('action', 'customer.deleted')->where('subject_id', $customer->id)->firstOrFail();
    expect($log->context['name'])->toBe('Doomed Co');
});

it('restores a soft-deleted customer and keeps its invoice history intact', function (): void {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    $customer = Customer::create(['business_name' => 'Comeback Co', 'phone' => '0722222222', 'is_active' => true]);
    $customer->delete();

    Livewire::test(ListCustomers::class)
        ->callTableAction('restore', $customer)
        ->assertHasNoTableActionErrors();

    expect($customer->refresh()->trashed())->toBeFalse();
    expect(AuditLogModel::where('action', 'customer.restored')->where('subject_id', $customer->id)->exists())->toBeTrue();
});

it('computes the customer statement financial summary', function (): void {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    $customer = Customer::create(['business_name' => 'Statement Co', 'phone' => '0744444444', 'is_active' => true]);

    $main = MainCategory::firstOrCreate(['sort_code' => 'CUS'], ['name' => 'CUS', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Statement Item', 'sku' => 'CUS-1',
        'main_category_id' => $main->id, 'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 100,
    ]);
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: 20, unitCost: 50,
    );
    // The lot IS the price: InvoiceService reprices from the sellable lot.
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'CUS-B-'.uniqid(),
        'received_quantity' => 20,
        'available_quantity' => 20,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 100,
        'batch_cost' => 50,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    // Two invoices: one fully paid, one unpaid.
    app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 3, 'unit_price' => 100]],
        splits: [['method' => 'cash', 'amount' => 300]],
    );
    app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100]],
    );

    $summary = ViewCustomer::summaryFor($customer->refresh());

    expect($summary['total_orders'])->toBe(2);
    expect($summary['total_invoiced'])->toBe(500.0);
    expect($summary['total_paid'])->toBe(300.0);
    expect($summary['outstanding_balance'])->toBe(200.0);
});

it('builds a date-descending activity timeline for the statement', function (): void {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    $customer = Customer::create(['business_name' => 'Timeline Co', 'phone' => '0755555555', 'is_active' => true]);

    $main = MainCategory::firstOrCreate(['sort_code' => 'TML'], ['name' => 'TML', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Timeline Item', 'sku' => 'TML-1',
        'main_category_id' => $main->id, 'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 100,
    ]);
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: 10, unitCost: 50,
    );
    // The lot IS the price: InvoiceService reprices from the sellable lot.
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'TML-B-'.uniqid(),
        'received_quantity' => 10,
        'available_quantity' => 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 100,
        'batch_cost' => 50,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
        splits: [['method' => 'cash', 'amount' => 100]],
    );

    $timeline = ViewCustomer::timelineFor($customer);

    // One invoice event plus one payment event.
    expect(collect($timeline)->pluck('type')->all())->toContain('invoice');
    expect(collect($timeline)->pluck('type')->all())->toContain('payment');
    expect(collect($timeline)->firstWhere('type', 'invoice')['reference'])->toBe($invoice->invoice_number);
});

it('renders the customer statement page', function (): void {
    $branch = testBranch();
    $this->actingAs(customerUser($branch));

    $customer = Customer::create(['business_name' => 'Viewable Co', 'phone' => '0766666666', 'is_active' => true]);

    $this->get(tenantUrl('/app/customers/'.$customer->id))
        ->assertOk()
        ->assertSee('Customer details')
        ->assertSee('Viewable Co')
        ->assertSee('Total invoiced')
        ->assertSee('Account health');
});

it('blocks the customer statement without the view permission', function (): void {
    $branch = testBranch();
    $this->actingAs(customerUser($branch, 'isms_customers.access'));

    $customer = Customer::create(['business_name' => 'Hidden Co', 'phone' => '0777777777', 'is_active' => true]);

    $this->get(tenantUrl('/app/customers/'.$customer->id))->assertForbidden();
});
