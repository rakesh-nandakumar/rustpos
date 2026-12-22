<?php

use App\Filament\Resources\RepairResource;
use App\Filament\Resources\RepairResource\Pages\CreateRepair;
use App\Filament\Resources\RepairResource\Pages\ListRepairs;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\Sales\Repair;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\RepairService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function repairTestUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...$permissions);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

/**
 * @return array{invoice: Invoice, item: InvoiceItem, product: Product}
 */
function repairTestInvoice(Branch $branch, ?Customer $customer = null): array
{
    $category = MainCategory::firstOrCreate(
        ['sort_code' => 'REPAIR'],
        ['name' => 'Repair Test', 'is_active' => true],
    );
    $product = Product::create([
        'name' => 'Repair Test Phone',
        'sku' => 'PHONE-'.strtoupper(uniqid()),
        'main_category_id' => $category->id,
        'base_unit_id' => UnitOfMeasure::firstOrFail()->id,
        'is_active' => true,
    ]);

    $invoice = Invoice::create([
        'invoice_number' => 'TEST-'.strtoupper(uniqid()),
        'branch_id' => $branch->id,
        'customer_id' => $customer?->id,
        'channel' => 'sales',
        'order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::INVOICED),
        'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::PAID),
        'subtotal' => 100,
        'total' => 100,
        'net_total' => 100,
        'invoice_payable' => 100,
        'paid_amount' => 100,
        'balance' => 0,
    ]);

    $item = InvoiceItem::create([
        'invoice_id' => $invoice->id,
        'product_id' => $product->id,
        'unit_id' => $product->base_unit_id,
        'product_name' => 'Repair Test Phone',
        'product_sku' => $product->sku,
        'quantity' => 1,
        'unit_price' => 100,
        'line_total' => 100,
    ]);

    return ['invoice' => $invoice, 'item' => $item, 'product' => $product];
}

function repairPermissions(): array
{
    return [
        'isms_repairs.access',
        'isms_repairs.view',
        'isms_repairs.view_all',
        'isms_repairs.create',
        'isms_repairs.complete',
        'isms_repairs.print',
    ];
}

it('creates a pending repair note from a selected invoice product without changing stock', function (): void {
    $branch = testBranch();
    $user = repairTestUser($branch, ...repairPermissions());
    $this->actingAs($user);
    $customer = Customer::create([
        'business_name' => 'Repair Customer',
        'phone' => '0761111111',
        'is_active' => true,
    ]);
    $sale = repairTestInvoice($branch, $customer);
    $stockMovementCount = StockMovement::count();
    $returnCount = ReturnDoc::count();

    Livewire::test(CreateRepair::class)
        ->fillForm([
            'repair_basis' => RepairResource::BASIS_INVOICE,
            'invoice_id' => $sale['invoice']->id,
            'invoice_item_id' => $sale['item']->id,
            'repair_note' => 'Screen does not turn on',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $repair = Repair::firstOrFail();
    expect($repair->repair_number)->toStartWith('RPR-')
        ->and($repair->invoice_id)->toBe($sale['invoice']->id)
        ->and($repair->invoice_item_id)->toBe($sale['item']->id)
        ->and($repair->customer_id)->toBe($customer->id)
        ->and($repair->product_name)->toBe('Repair Test Phone')
        ->and($repair->status->code)->toBe(Status::REPAIR_PENDING)
        ->and($repair->repair_note)->toBe('Screen does not turn on')
        ->and(StockMovement::count())->toBe($stockMovementCount)
        ->and(ReturnDoc::count())->toBe($returnCount);
});

it('rejects a product line that does not belong to the selected invoice', function (): void {
    $branch = testBranch();
    $this->actingAs(repairTestUser($branch, ...repairPermissions()));
    $firstSale = repairTestInvoice($branch);
    $otherSale = repairTestInvoice($branch);

    expect(fn () => app(RepairService::class)->createFromInvoice(
        (int) $firstSale['invoice']->id,
        (int) $otherSale['item']->id,
        null,
    ))->toThrow(ValidationException::class);
});

it('filters invoices by customer or product and date range', function (): void {
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);
    $customer = Customer::create([
        'business_name' => 'Repair Search Customer',
        'phone' => '0762222222',
        'is_active' => true,
    ]);
    $otherCustomer = Customer::create([
        'business_name' => 'Other Repair Customer',
        'phone' => '0763333333',
        'is_active' => true,
    ]);
    $matchingSale = repairTestInvoice($branch, $customer);
    $otherSale = repairTestInvoice($branch, $otherCustomer);

    $customerInvoices = RepairResource::invoiceOptionsFor(null, (int) $customer->id);
    $productInvoices = RepairResource::invoiceOptionsFor(
        (int) $matchingSale['product']->id,
        null,
        from: now()->subMinutes(5)->format('Y-m-d H:i:s'),
        until: now()->addMinutes(5)->format('Y-m-d H:i:s'),
    );
    $outOfRangeInvoices = RepairResource::invoiceOptionsFor(
        (int) $matchingSale['product']->id,
        null,
        from: now()->addDay()->format('Y-m-d H:i:s'),
    );

    expect(array_keys($customerInvoices))->toContain($matchingSale['invoice']->id)
        ->and(array_keys($customerInvoices))->not->toContain($otherSale['invoice']->id)
        ->and(array_keys($productInvoices))->toContain($matchingSale['invoice']->id)
        ->and(array_keys($productInvoices))->not->toContain($otherSale['invoice']->id)
        ->and($outOfRangeInvoices)->toBe([]);
});

it('rejects customer and product/date criteria that do not match the invoice', function (): void {
    $branch = testBranch();
    $sale = repairTestInvoice($branch);
    $otherCustomer = Customer::create([
        'business_name' => 'Wrong Repair Customer',
        'phone' => '0764444444',
        'is_active' => true,
    ]);

    expect(fn () => app(RepairService::class)->createFromInvoice(
        (int) $sale['invoice']->id,
        (int) $sale['item']->id,
        null,
        searchCustomerId: (int) $otherCustomer->id,
    ))->toThrow(ValidationException::class);

    expect(fn () => app(RepairService::class)->createFromInvoice(
        (int) $sale['invoice']->id,
        (int) $sale['item']->id,
        null,
        productId: (int) $sale['product']->id,
        invoiceFrom: now()->addDay()->format('Y-m-d H:i:s'),
    ))->toThrow(ValidationException::class);
});

it('finds an invoice by its typed or scanned reference', function (): void {
    $branch = testBranch();
    $this->actingAs(repairTestUser($branch, ...repairPermissions()));
    $sale = repairTestInvoice($branch);

    Livewire::test(CreateRepair::class)
        ->set('data.invoice_code', $sale['invoice']->invoice_number)
        ->call('findInvoice')
        ->assertSet('data.invoice_id', $sale['invoice']->id);
});

it('shows only the fields for the selected repair lookup mode', function (): void {
    $branch = testBranch();
    $this->actingAs(repairTestUser($branch, ...repairPermissions()));

    Livewire::test(CreateRepair::class)
        ->assertFormFieldIsVisible('invoice_code')
        ->assertFormFieldIsHidden('search_customer_id')
        ->assertFormFieldIsHidden('product_code')
        ->assertFormFieldIsHidden('product_id')
        ->assertFormFieldIsHidden('search_invoice_id')
        ->set('data.repair_basis', RepairResource::BASIS_CUSTOMER)
        ->assertFormFieldIsHidden('invoice_code')
        ->assertFormFieldIsVisible('search_customer_id')
        ->assertFormFieldIsVisible('search_invoice_id')
        ->assertFormFieldIsHidden('product_id')
        ->set('data.repair_basis', RepairResource::BASIS_PRODUCT)
        ->assertFormFieldIsHidden('search_customer_id')
        ->assertFormFieldIsVisible('product_code')
        ->assertFormFieldIsVisible('product_id')
        ->assertFormFieldIsVisible('invoice_from')
        ->assertFormFieldIsVisible('invoice_until')
        ->assertFormFieldIsVisible('search_invoice_id');
});

it('creates repairs from customer and product/date invoice searches', function (): void {
    $branch = testBranch();
    $this->actingAs(repairTestUser($branch, ...repairPermissions()));
    $customer = Customer::create([
        'business_name' => 'Repair Mode Customer',
        'phone' => '0765555555',
        'is_active' => true,
    ]);
    $customerSale = repairTestInvoice($branch, $customer);
    $productSale = repairTestInvoice($branch);
    $from = now()->subMinutes(5)->format('Y-m-d H:i:s');
    $until = now()->addMinutes(5)->format('Y-m-d H:i:s');

    Livewire::test(CreateRepair::class)
        ->fillForm([
            'repair_basis' => RepairResource::BASIS_CUSTOMER,
            'search_customer_id' => $customer->id,
        ])
        ->set('data.search_invoice_id', $customerSale['invoice']->id)
        ->set('data.invoice_item_id', $customerSale['item']->id)
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::test(CreateRepair::class)
        ->fillForm([
            'repair_basis' => RepairResource::BASIS_PRODUCT,
            'product_id' => $productSale['product']->id,
            'invoice_from' => $from,
            'invoice_until' => $until,
        ])
        ->set('data.search_invoice_id', $productSale['invoice']->id)
        ->set('data.invoice_item_id', $productSale['item']->id)
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Repair::query()->where('invoice_id', $customerSale['invoice']->id)->exists())->toBeTrue()
        ->and(Repair::query()->where('invoice_id', $productSale['invoice']->id)->exists())->toBeTrue();
});

it('marks a pending repair completed and prints its repair note', function (): void {
    $branch = testBranch();
    $user = repairTestUser($branch, ...repairPermissions());
    $this->actingAs($user);
    $sale = repairTestInvoice($branch);
    $repair = app(RepairService::class)->createFromInvoice(
        (int) $sale['invoice']->id,
        (int) $sale['item']->id,
        'Charging port is loose',
    );

    Livewire::test(ListRepairs::class)
        ->assertTableActionVisible('complete', $repair)
        ->callTableAction('complete', $repair)
        ->assertHasNoTableActionErrors();

    expect($repair->fresh()->status->code)->toBe(Status::REPAIR_COMPLETED)
        ->and($repair->fresh()->completed_at)->not->toBeNull();

    $this->get(tenantUrl('/repairs/'.$repair->id.'/print'))
        ->assertOk()
        ->assertSee('Repair Note')
        ->assertSee('80mm Repair Note')
        ->assertSee('@page { size: 80mm auto; margin: 0; }', false)
        ->assertSee('class="inv-80"', false)
        ->assertSee('Charging port is loose')
        ->assertSee($repair->repair_number);
});

it('keeps repairs and their print notes within the selected branch', function (): void {
    $branch = testBranch();
    $this->actingAs(repairTestUser($branch, ...repairPermissions()));
    $sale = repairTestInvoice($branch);
    $repair = app(RepairService::class)->createFromInvoice(
        (int) $sale['invoice']->id,
        (int) $sale['item']->id,
        null,
    );

    $otherBranch = testBranch(['name' => 'Other Repair Branch']);
    $otherUser = repairTestUser($otherBranch, ...repairPermissions());
    $this->actingAs($otherUser);

    Livewire::test(ListRepairs::class)->assertCanNotSeeTableRecords([$repair]);
    $this->get(tenantUrl('/repairs/'.$repair->id.'/print'))->assertNotFound();
});

it('requires repair access to open the repairs section', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/repairs'))->assertForbidden();
});
