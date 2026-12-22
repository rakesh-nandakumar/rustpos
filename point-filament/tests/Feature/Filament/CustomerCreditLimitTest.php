<?php

use App\Exceptions\CreditLimitExceededException;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\Sales\Invoice;
use App\Models\Sales\SalesOrder;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\InvoiceService;
use App\Services\SalesOrderService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

/**
 * CustomerCreditLimitService (customer side) + the SupplierService::isOverLimit()
 * wiring in GrnService::confirm() (supplier side) — both gate a document from
 * leaving more outstanding than the party's credit limit allows, skipping the
 * outstanding-balance query entirely for a walk-in sale or a fully-paid
 * document. Helper functions are prefixed `cl` and kept local to this file
 * (not shared with InvoiceResourceTest/GrnResourceTest) so it runs correctly
 * in isolation via --filter.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function clBranch(): Branch
{
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);

    return $branch;
}

/**
 * A batch-tracked product with one sellable, priced lot — checkout always
 * reprices from the lot, never the product row, so a lot is required
 * regardless of tracking mode.
 */
function clProduct(float $salePrice, Branch $branch, float $quantity = 100): Product
{
    $main = MainCategory::firstOrCreate(
        ['sort_code' => 'CLT'],
        ['name' => 'Credit Test', 'is_active' => true],
    );

    $product = Product::create([
        'name' => 'Credit Test Widget '.uniqid(),
        'sku' => 'CLT-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
    ]);

    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: $quantity,
        unitCost: $salePrice / 2,
    );

    \App\Models\Inventory\StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'CLT-B-'.uniqid(),
        'received_quantity' => $quantity,
        'available_quantity' => $quantity,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $salePrice,
        'batch_cost' => $salePrice / 2,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    return $product;
}

function clCustomer(bool $allowCredit, float $creditLimit = 0): Customer
{
    return Customer::create([
        'business_name' => 'Credit Test Customer '.uniqid(),
        'phone' => '0770000000',
        'is_active' => true,
        'allow_credit' => $allowCredit,
        'credit_limit' => $creditLimit,
    ]);
}

function clSupplier(float $creditLimit): Supplier
{
    return Supplier::create([
        'name' => 'Credit Test Supplier '.uniqid(),
        'credit_limit' => $creditLimit,
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
}

// ── Customer / Invoice ─────────────────────────────────────────────────────

it('lets a walk-in sale (no customer) go through unpaid with no credit check at all', function (): void {
    $branch = clBranch();
    $product = clProduct(100, $branch);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
    );

    expect((float) $invoice->balance)->toBe(100.0);
});

it('lets a fully-paid invoice through for a customer not approved for credit', function (): void {
    $branch = clBranch();
    $product = clProduct(100, $branch);
    $customer = clCustomer(allowCredit: false);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
        splits: [['method' => 'cash', 'amount' => 100]],
    );

    expect((float) $invoice->balance)->toBe(0.0);
});

it('blocks an unpaid invoice for a customer not approved for credit', function (): void {
    $branch = clBranch();
    $product = clProduct(100, $branch);
    $customer = clCustomer(allowCredit: false);

    expect(fn () => app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
    ))->toThrow(CreditLimitExceededException::class, 'not approved for credit');

    expect(Invoice::count())->toBe(0);
});

it('allows unlimited credit when the customer credit limit is left at 0', function (): void {
    $branch = clBranch();
    $product = clProduct(100000, $branch);
    $customer = clCustomer(allowCredit: true, creditLimit: 0);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100000]],
    );

    expect((float) $invoice->balance)->toBe(100000.0);
});

it('blocks a sale that would take a customer over their credit limit', function (): void {
    $branch = clBranch();
    $product = clProduct(600, $branch);
    $customer = clCustomer(allowCredit: true, creditLimit: 500);

    expect(fn () => app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 600]],
    ))->toThrow(CreditLimitExceededException::class, 'credit limit');

    expect(Invoice::count())->toBe(0);
});

it('allows a sale that stays within the credit limit', function (): void {
    $branch = clBranch();
    $product = clProduct(400, $branch);
    $customer = clCustomer(allowCredit: true, creditLimit: 500);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 400]],
    );

    expect((float) $invoice->balance)->toBe(400.0);
});

it('counts an existing outstanding invoice toward a new sale\'s credit check', function (): void {
    $branch = clBranch();
    $product = clProduct(300, $branch);
    $customer = clCustomer(allowCredit: true, creditLimit: 500);

    // First sale leaves 300 outstanding.
    app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 300]],
    );

    // A second 300 would take them to 600, over the 500 limit.
    expect(fn () => app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 300]],
    ))->toThrow(CreditLimitExceededException::class);

    expect(Invoice::where('customer_id', $customer->id)->count())->toBe(1);
});

// ── Customer / Sales order ─────────────────────────────────────────────────

it('blocks a sales order that would take a customer over their credit limit', function (): void {
    $branch = clBranch();
    $customer = clCustomer(allowCredit: true, creditLimit: 500);

    expect(fn () => app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['is_custom' => true, 'product_name' => 'Bespoke item', 'quantity' => 1, 'unit_price' => 600]],
    ))->toThrow(CreditLimitExceededException::class);

    expect(SalesOrder::where('customer_id', $customer->id)->count())->toBe(0);
});

it('counts an unconverted sales order\'s balance toward a new invoice\'s credit check', function (): void {
    $branch = clBranch();
    $customer = clCustomer(allowCredit: true, creditLimit: 500);

    app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['is_custom' => true, 'product_name' => 'Bespoke item', 'quantity' => 1, 'unit_price' => 400]],
    );

    $product = clProduct(300, $branch);

    expect(fn () => app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 300]],
    ))->toThrow(CreditLimitExceededException::class);
});

// ── Supplier / GRN ──────────────────────────────────────────────────────────

it('blocks confirming a GRN that would take a supplier over their credit limit', function (): void {
    $branch = clBranch();
    $product = clProduct(100, $branch);
    $supplier = clSupplier(creditLimit: 100);
    $user = User::factory()->create();

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 75, 'sale_price' => 100]],
    );

    expect(fn () => app(GrnService::class)->confirm($grn, $user->id))
        ->toThrow(CreditLimitExceededException::class, 'credit limit');

    expect((float) $supplier->fresh()->outstanding_balance)->toBe(0.0);
});

it('allows confirming a GRN with unlimited supplier credit when the limit is left at 0', function (): void {
    $branch = clBranch();
    $product = clProduct(100, $branch);
    $supplier = clSupplier(creditLimit: 0);
    $user = User::factory()->create();

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 75, 'sale_price' => 100]],
    );

    app(GrnService::class)->confirm($grn, $user->id);

    expect((float) $supplier->fresh()->outstanding_balance)->toBe(750.0);
});
