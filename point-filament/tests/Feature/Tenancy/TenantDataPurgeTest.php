<?php

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductAttribute;
use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\Central\TenantDataPurge;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\DiscountType;
use App\Models\Lookups\DocumentSequence;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Lookups\VoucherType;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\Purchasing\PurchaseOrderItem;
use App\Models\Purchasing\Supplier;
use App\Models\Returns\CreditNote;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\QueuedSale;
use App\Models\Sales\Till;
use App\Models\User;
use App\Models\Vouchers\Voucher;
use App\Models\Vouchers\VoucherRedemption;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\InvoiceService;
use App\Services\StockMovementService;
use App\Services\Tenancy\DataPurge\DataPurgeService;
use App\Services\Tenancy\DataPurge\DataRestoreService;
use App\Services\Tenancy\DataPurge\PurgeAbortedException;
use App\Services\Tenancy\DataPurge\PurgeBackup;
use App\Services\Tenancy\DataPurge\PurgeCatalog;
use App\Services\Tenancy\DataPurge\PurgeConflictException;
use App\Services\Tenancy\DataPurge\PurgePlan;
use App\Services\Tenancy\DataPurge\PurgePlanner;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Database\Seeders\SystemCategorySeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Master Control's data purge engine (App\Services\Tenancy\DataPurge) — the
 * replacement for the old TenantDataResetService. Covers each category with
 * its filters, the dependents a purge pulls in or unlinks, the state it
 * repairs, numbering, the safety refusals, and the backup → restore round
 * trip. Helper functions are prefixed `tdp` and kept local to this file.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Storage::fake('local');
});

function tdpAdmin(): CentralAdmin
{
    return CentralAdmin::create([
        'name' => 'Purge Operator',
        'email' => 'purge-'.uniqid().'@vellix.test',
        'password' => bcrypt('password'),
        'is_active' => true,
    ]);
}

function tdpBranch(string $name = 'Branch', bool $active = true): Branch
{
    $branch = testBranch(['name' => $name.' '.uniqid(), 'is_active' => $active]);
    app(CurrentContext::class)->setBranch($branch->id);

    return $branch;
}

function tdpProduct(Branch $branch, float $salePrice = 100, float $quantity = 50, ?int $mainCategoryId = null): Product
{
    $mainCategoryId ??= MainCategory::firstOrCreate(['sort_code' => 'TDP'], ['name' => 'Data Purge Test', 'is_active' => true])->id;

    $product = Product::create([
        'name' => 'Purge Test Widget '.uniqid(),
        'sku' => 'TDP-'.strtoupper(uniqid()),
        'main_category_id' => $mainCategoryId,
        'base_unit_id' => UnitOfMeasure::first()->id,
    ]);

    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: $quantity,
        unitCost: $salePrice / 2,
    );

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'TDP-B-'.uniqid(),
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

function tdpInvoice(Branch $branch, Product $product, float $price = 100): Invoice
{
    app(CurrentContext::class)->setBranch($branch->id);

    return app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => $price]],
        splits: [['method' => 'cash', 'amount' => $price]],
    );
}

function tdpCustomer(string $name = 'Purge Customer'): Customer
{
    return Customer::create(['business_name' => $name, 'phone' => '077'.random_int(1000000, 9999999), 'is_active' => true]);
}

/**
 * @param  list<array{key: string, filters?: array<string, mixed>}>  $selections
 */
function tdpPlan(array $selections, ?Tenant $tenant = null): PurgePlan
{
    $tenant ??= currentTestTenant();

    return app(PurgePlanner::class)->plan($tenant->id, app(PurgeCatalog::class)->normalize($selections, $tenant->id));
}

/**
 * Previews and executes a purge exactly as the Data page does.
 *
 * @param  list<array{key: string, filters?: array<string, mixed>}>  $selections
 */
function tdpPurge(array $selections, bool $continueNumbering = false, ?CentralAdmin $admin = null): TenantDataPurge
{
    $tenant = currentTestTenant();
    $normalized = app(PurgeCatalog::class)->normalize($selections, $tenant->id);
    $plan = app(PurgePlanner::class)->plan($tenant->id, $normalized);

    return app(DataPurgeService::class)->execute($tenant, $normalized, $plan->fingerprint, $admin ?? tdpAdmin(), $continueNumbering, null);
}

function tdpCount(string $table, ?int $tenantId = null): int
{
    return DB::table($table)->where('tenant_id', $tenantId ?? currentTestTenant()->id)->count();
}

/** A second tenant with a little data of its own, which no purge may touch. */
function tdpOtherTenant(): Tenant
{
    $original = currentTestTenant();
    $other = Tenant::create(['name' => 'Bystander', 'slug' => 'bystander-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);

    app(CurrentContext::class)->runForTenant($other, function (): void {
        (new LookupSeeder)->run();
        $branch = testBranch(['name' => 'Bystander Branch']);
        tdpProduct($branch);
        tdpCustomer('Bystander Customer');
    });

    app(CurrentContext::class)->setTenant($original);

    return $other;
}

// ── Sales ────────────────────────────────────────────────────────────────

it('purges invoices with their lines and payments, and leaves another tenant alone', function (): void {
    $other = tdpOtherTenant();
    $otherCounts = collect(['products', 'customers', 'stock_batches', 'warehouses'])->mapWithKeys(fn ($t) => [$t => tdpCount($t, $other->id)]);

    $branch = tdpBranch();
    $product = tdpProduct($branch);
    $invoice = tdpInvoice($branch, $product);

    expect(tdpCount('transactions'))->toBeGreaterThan(0);

    $purge = tdpPurge([['key' => 'sales_invoices']]);

    expect(tdpCount('invoices'))->toBe(0)
        ->and(DB::table('invoice_items')->where('invoice_id', $invoice->id)->count())->toBe(0)
        ->and(tdpCount('transaction_claims'))->toBe(0)
        // The payment taken for the sale belongs to it (owner rule).
        ->and(tdpCount('transactions'))->toBe(0)
        // Catalogue and stock are not sales.
        ->and(tdpCount('products'))->toBe(1)
        ->and(tdpCount('stock_batches'))->toBe(1)
        ->and($purge->total_rows)->toBeGreaterThan(1);

    foreach ($otherCounts as $table => $count) {
        expect(tdpCount($table, $other->id))->toBe($count);
    }
});

it('purges only the invoices of the selected branch', function (): void {
    $branchA = tdpBranch('A');
    $invoiceA = tdpInvoice($branchA, tdpProduct($branchA));
    $branchB = tdpBranch('B');
    $invoiceB = tdpInvoice($branchB, tdpProduct($branchB));

    tdpPurge([['key' => 'sales_invoices', 'filters' => ['branch' => [$branchA->id]]]]);

    expect(DB::table('invoices')->pluck('id')->all())->toBe([$invoiceB->id])
        ->and(DB::table('invoices')->where('id', $invoiceA->id)->exists())->toBeFalse();
});

it('purges only what matches a date filter', function (): void {
    $branch = tdpBranch();
    $product = tdpProduct($branch);
    $old = tdpInvoice($branch, $product);
    $new = tdpInvoice($branch, $product);
    DB::table('invoices')->where('id', $old->id)->update(['created_at' => '2025-01-15 10:00:00']);

    tdpPurge([['key' => 'sales_invoices', 'filters' => ['date' => ['from' => '2025-01-01', 'to' => '2025-01-31']]]]);

    expect(DB::table('invoices')->pluck('id')->all())->toBe([$new->id]);
});

it('deletes held sales and queued till sales of the selected branch, and warns about unsynced ones', function (): void {
    $branchA = tdpBranch('A');
    $branchB = tdpBranch('B');

    foreach ([$branchA, $branchB] as $branch) {
        QueuedSale::create([
            'uuid' => strtoupper((string) Str::ulid()),
            'branch_id' => $branch->id,
            'sold_at' => now(),
            'received_at' => now(),
            'payload' => ['items' => []],
            'status' => QueuedSale::NEEDS_REVIEW,
        ]);
    }

    $plan = tdpPlan([['key' => 'sales_pending', 'filters' => ['branch' => [$branchA->id]]]]);

    expect($plan->ids['queued_sales'])->toHaveCount(1)
        ->and(implode(' ', $plan->warnings))->toContain('waiting to be synced');

    tdpPurge([['key' => 'sales_pending', 'filters' => ['branch' => [$branchA->id]]]]);

    expect(DB::table('queued_sales')->pluck('branch_id')->all())->toBe([$branchB->id]);
});

it('recalculates a kept promo voucher\'s counters, deletes the gift vouchers an invoice sold, and restores both', function (): void {
    $branch = tdpBranch();
    $invoice = tdpInvoice($branch, tdpProduct($branch));

    $voucherType = VoucherType::where('is_balance_based', true)->first() ?? VoucherType::first();
    $exhausted = Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_EXHAUSTED);

    $promo = Voucher::create([
        'code' => 'PROMO'.uniqid(), 'name' => 'Promo', 'voucher_type_id' => $voucherType->id,
        'discount_type_id' => DiscountType::first()->id, 'discount_value' => 10,
        'initial_balance' => 200, 'remaining_balance' => 0, 'used_count' => 1,
        'status_id' => $exhausted,
    ]);
    VoucherRedemption::create([
        'voucher_id' => $promo->id, 'invoice_id' => $invoice->id,
        'redeemed_amount' => 200, 'balance_before' => 200, 'balance_after' => 0,
        'redeemed_at' => now(), 'is_reversed' => false,
    ]);
    $gift = Voucher::create([
        'code' => 'GIFT'.uniqid(), 'name' => 'Gift', 'voucher_type_id' => $voucherType->id,
        'initial_balance' => 1000, 'remaining_balance' => 1000, 'used_count' => 0,
        'issued_by_invoice_id' => $invoice->id,
        'status_id' => Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE),
    ]);

    $purge = tdpPurge([['key' => 'sales_invoices']]);

    $row = DB::table('vouchers')->where('id', $promo->id)->first();
    expect((int) $row->used_count)->toBe(0)
        ->and((float) $row->remaining_balance)->toBe(200.0)
        ->and((int) $row->status_id)->toBe(Status::idOf(Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE))
        ->and(DB::table('vouchers')->where('id', $gift->id)->exists())->toBeFalse();

    app(DataRestoreService::class)->restore($purge, tdpAdmin());

    $row = DB::table('vouchers')->where('id', $promo->id)->first();
    expect((int) $row->used_count)->toBe(1)
        ->and((float) $row->remaining_balance)->toBe(0.0)
        ->and((int) $row->status_id)->toBe($exhausted)
        ->and(DB::table('vouchers')->where('id', $gift->id)->exists())->toBeTrue()
        ->and(DB::table('voucher_redemptions')->where('voucher_id', $promo->id)->count())->toBe(1);
});

it('takes back the loyalty points a deleted invoice earned', function (): void {
    $branch = tdpBranch();
    $customer = tdpCustomer();
    $invoice = tdpInvoice($branch, tdpProduct($branch));
    $tenantId = currentTestTenant()->id;

    $programId = DB::table('loyalty_programs')->insertGetId(['uuid' => (string) Str::ulid(), 'name' => 'Points', 'tenant_id' => $tenantId, 'created_at' => now(), 'updated_at' => now()]);
    $typeId = DB::table('loyalty_transaction_types')->where('tenant_id', $tenantId)->where('code', 'earn')->value('id')
        ?? DB::table('loyalty_transaction_types')->insertGetId(['code' => 'earn', 'name' => 'Earn', 'tenant_id' => $tenantId]);
    $balanceId = DB::table('customer_loyalty_balances')->insertGetId([
        'uuid' => (string) Str::ulid(), 'customer_id' => $customer->id, 'program_id' => $programId,
        'points_balance' => 150, 'lifetime_points' => 150, 'tenant_id' => $tenantId,
    ]);

    foreach ([[$invoice->id, 100], [null, 50]] as [$invoiceId, $points]) {
        DB::table('loyalty_point_transactions')->insert([
            'uuid' => (string) Str::ulid(), 'customer_id' => $customer->id, 'program_id' => $programId,
            'invoice_id' => $invoiceId, 'loyalty_transaction_type_id' => $typeId, 'points' => $points,
            'balance_after' => $points, 'is_reversed' => false, 'created_at' => now(), 'tenant_id' => $tenantId,
        ]);
    }

    tdpPurge([['key' => 'sales_invoices']]);

    $balance = DB::table('customer_loyalty_balances')->where('id', $balanceId)->first();
    expect((float) $balance->points_balance)->toBe(50.0)
        ->and((float) $balance->lifetime_points)->toBe(50.0)
        ->and(tdpCount('loyalty_point_transactions'))->toBe(1);
});

it('deletes returns together with the credit notes raised from them', function (): void {
    $branch = tdpBranch();
    $customer = tdpCustomer();

    $return = ReturnDoc::create([
        'return_number' => 'RTN-TDP-'.uniqid(), 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'status_id' => Status::idOf(Status::CTX_RETURN, Status::RETURN_PENDING), 'total' => 100,
    ]);
    CreditNote::create([
        'cn_number' => 'CN-TDP-'.uniqid(), 'customer_id' => $customer->id, 'return_id' => $return->id,
        'status_id' => Status::idOf(Status::CTX_CREDIT_NOTE, Status::ISSUED), 'amount' => 100, 'issued_at' => now(),
    ]);

    // Branch-filtered: credit notes have no branch, so they go only with their return.
    tdpPurge([['key' => 'sales_returns', 'filters' => ['branch' => [$branch->id]]]]);

    expect(tdpCount('returns'))->toBe(0)
        ->and(tdpCount('credit_notes'))->toBe(0)
        ->and(tdpCount('customers'))->toBe(1);
});

// ── Till ─────────────────────────────────────────────────────────────────

it('refuses to delete an open till shift on a live branch, and never deletes the till', function (): void {
    $branch = tdpBranch();
    $till = Till::create(['identifier' => 'TILL-TDP-'.uniqid(), 'name' => 'Test Till', 'branch_id' => $branch->id, 'is_active' => true]);
    $session = PosSession::create([
        'branch_id' => $branch->id, 'till_id' => $till->id,
        'status_id' => Status::idOf(Status::CTX_POS_SESSION, Status::SESSION_OPEN),
        'opening_balance' => 1000, 'opened_at' => now(),
    ]);

    expect(fn () => tdpPurge([['key' => 'till_sessions']]))->toThrow(PurgeAbortedException::class, 'open till shift');
    expect(tdpCount('pos_sessions'))->toBe(1);

    $session->update(['status_id' => Status::idOf(Status::CTX_POS_SESSION, Status::SESSION_CLOSED), 'closed_at' => now()]);
    CashMovement::create(['pos_session_id' => $session->id, 'type' => CashMovement::IN, 'source' => CashMovement::SOURCE_MANUAL, 'amount' => 50, 'created_at' => now()]);

    tdpPurge([['key' => 'till_sessions']]);

    expect(tdpCount('pos_sessions'))->toBe(0)
        ->and(tdpCount('cash_movements'))->toBe(0)
        ->and(DB::table('tills')->where('id', $till->id)->exists())->toBeTrue();
});

it('only warns about a shift left open on an inactive branch', function (): void {
    $branch = tdpBranch('Closed down', active: false);
    $till = Till::create(['identifier' => 'TILL-TDP-'.uniqid(), 'name' => 'Old Till', 'branch_id' => $branch->id, 'is_active' => true]);
    PosSession::create([
        'branch_id' => $branch->id, 'till_id' => $till->id,
        'status_id' => Status::idOf(Status::CTX_POS_SESSION, Status::SESSION_OPEN),
        'opening_balance' => 0, 'opened_at' => now()->subDay(),
    ]);

    $plan = tdpPlan([['key' => 'till_sessions']]);

    expect($plan->ids['pos_sessions'])->toHaveCount(1)
        ->and(implode(' ', $plan->warnings))->toContain('inactive or deleted branch');
});

// ── Inventory ────────────────────────────────────────────────────────────

it('zeroes on-hand stock for one branch, keeping lots and prices, and restores the quantities', function (): void {
    $branchA = tdpBranch('A');
    $productA = tdpProduct($branchA, salePrice: 150, quantity: 40);
    $branchB = tdpBranch('B');
    $productB = tdpProduct($branchB, quantity: 30);

    $purge = tdpPurge([['key' => 'stock_zero', 'filters' => ['branch' => [$branchA->id]]]]);

    $lotA = DB::table('stock_batches')->where('product_id', $productA->id)->first();
    expect((float) $lotA->available_quantity)->toBe(0.0)
        ->and((float) $lotA->sale_price)->toBe(150.0)
        ->and((float) DB::table('branch_stock')->where('branch_id', $branchA->id)->sum('quantity'))->toBe(0.0)
        ->and((float) DB::table('stock_batches')->where('product_id', $productB->id)->value('available_quantity'))->toBe(30.0)
        ->and($purge->total_rows)->toBe(0);

    app(DataRestoreService::class)->restore($purge, tdpAdmin());

    expect((float) DB::table('stock_batches')->where('product_id', $productA->id)->value('available_quantity'))->toBe(40.0)
        ->and((float) DB::table('branch_stock')->where('branch_id', $branchA->id)->sum('quantity'))->toBe(40.0);
});

it('deletes stock lots and serial numbers outright', function (): void {
    $branch = tdpBranch();
    $product = tdpProduct($branch);
    DB::table('product_serials')->insert([
        'uuid' => (string) Str::ulid(), 'product_id' => $product->id, 'branch_id' => $branch->id,
        'serial_number' => 'SN-1', 'status_id' => Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE),
        'tenant_id' => currentTestTenant()->id,
    ]);

    tdpPurge([['key' => 'stock_lots']]);

    expect(tdpCount('stock_batches'))->toBe(0)
        ->and(tdpCount('product_serials'))->toBe(0)
        ->and(tdpCount('branch_stock'))->toBe(0)
        ->and(tdpCount('products'))->toBe(1);
});

it('clears the Bin Card without changing on-hand quantities', function (): void {
    $branch = tdpBranch();
    $product = tdpProduct($branch, quantity: 12);

    expect(tdpCount('stock_movements'))->toBeGreaterThan(0);

    tdpPurge([['key' => 'stock_history']]);

    expect(tdpCount('stock_movements'))->toBe(0)
        ->and((float) DB::table('stock_batches')->where('product_id', $product->id)->value('available_quantity'))->toBe(12.0);
});

// ── Purchasing ───────────────────────────────────────────────────────────

it('deletes GRNs and purchase orders but keeps the stock they created, unlinked', function (): void {
    $branch = tdpBranch();
    $product = tdpProduct($branch, quantity: 5);
    $supplier = Supplier::create(['name' => 'TDP Supplier', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);

    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id, 'supplier_id' => $supplier->id],
        lines: [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 40, 'sale_price' => 100]],
    );
    app(GrnService::class)->confirm($grn, User::factory()->create()->id);

    PurchaseOrder::create([
        'po_number' => 'PO-TDP-'.uniqid(), 'supplier_id' => $supplier->id, 'branch_id' => $branch->id,
        'status_id' => Status::idOf(Status::CTX_PURCHASE_ORDER, Status::PO_DRAFT),
    ]);

    $lots = tdpCount('stock_batches');

    tdpPurge([['key' => 'purchasing_documents']]);

    expect(tdpCount('grns'))->toBe(0)
        ->and(tdpCount('purchase_orders'))->toBe(0)
        ->and(tdpCount('stock_batches'))->toBe($lots)
        ->and(DB::table('stock_batches')->whereNotNull('grn_id')->count())->toBe(0)
        ->and(tdpCount('suppliers'))->toBe(1);
});

// ── Customers & catalogue ────────────────────────────────────────────────

it('deletes customers and keeps their invoices as walk-in sales', function (): void {
    $branch = tdpBranch();
    $invoice = tdpInvoice($branch, tdpProduct($branch));
    $customer = tdpCustomer();
    DB::table('invoices')->where('id', $invoice->id)->update(['customer_id' => $customer->id]);

    $plan = tdpPlan([['key' => 'customers']]);
    expect(collect($plan->nullify)->firstWhere('table', 'invoices')['rows'] ?? [])->toBe([$invoice->id => $customer->id]);

    tdpPurge([['key' => 'customers']]);

    expect(tdpCount('customers'))->toBe(0)
        ->and(DB::table('invoices')->where('id', $invoice->id)->value('customer_id'))->toBeNull();
});

it('deletes the catalogue with attributes and whole purchase orders, but keeps the system packaging category', function (): void {
    (new SystemCategorySeeder)->run();
    $packaging = MainCategory::packaging();
    $branch = tdpBranch();
    $product = tdpProduct($branch);
    $bag = tdpProduct($branch, mainCategoryId: $packaging->id);
    ProductAttribute::create(['product_id' => $product->id, 'key' => 'colour', 'value' => 'red', 'sort_order' => 0]);

    $supplier = Supplier::create(['name' => 'TDP Supplier', 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    $po = PurchaseOrder::create([
        'po_number' => 'PO-TDP-'.uniqid(), 'supplier_id' => $supplier->id, 'branch_id' => $branch->id,
        'status_id' => Status::idOf(Status::CTX_PURCHASE_ORDER, Status::PO_DRAFT),
    ]);
    // A PO mixing a deleted product with a kept one still goes whole.
    PurchaseOrderItem::create(['purchase_order_id' => $po->id, 'product_id' => $product->id, 'ordered_quantity' => 1, 'unit_cost' => 10]);
    PurchaseOrderItem::create(['purchase_order_id' => $po->id, 'product_id' => $bag->id, 'ordered_quantity' => 1, 'unit_cost' => 10]);

    tdpPurge([['key' => 'catalog_products']]);

    expect(DB::table('products')->where('tenant_id', currentTestTenant()->id)->pluck('id')->all())->toBe([$bag->id])
        ->and(DB::table('main_categories')->where('id', $packaging->id)->exists())->toBeTrue()
        ->and(DB::table('main_categories')->where('tenant_id', currentTestTenant()->id)->count())->toBe(1)
        ->and(DB::table('product_attributes')->where('product_id', $product->id)->count())->toBe(0)
        ->and(DB::table('purchase_orders')->where('id', $po->id)->exists())->toBeFalse()
        ->and(DB::table('stock_movements')->where('product_id', $product->id)->count())->toBe(0)
        ->and(DB::table('branch_stock')->where('product_id', $product->id)->count())->toBe(0);
});

// ── Numbering ────────────────────────────────────────────────────────────

it('restarts numbering by default and continues it on request', function (): void {
    $branch = tdpBranch();
    $ym = substr((string) now()->year, -2).str_pad(now()->month, 2, '0', STR_PAD_LEFT);

    tdpInvoice($branch, tdpProduct($branch));
    tdpPurge([['key' => 'sales_invoices']], continueNumbering: true);
    expect(DocumentSequence::where('sequence_key', "invoice:{$ym}")->exists())->toBeTrue();
    expect(tdpInvoice($branch, tdpProduct($branch))->invoice_number)->toBe("I{$ym}000002");

    tdpPurge([['key' => 'sales_invoices']]);
    expect(DocumentSequence::where('sequence_key', "invoice:{$ym}")->exists())->toBeFalse();
    expect(tdpInvoice($branch, tdpProduct($branch))->invoice_number)->toBe("I{$ym}000001");
});

// ── Safety ───────────────────────────────────────────────────────────────

it('refuses a purge whose data changed since the preview, and deletes nothing', function (): void {
    $branch = tdpBranch();
    $product = tdpProduct($branch);
    tdpInvoice($branch, $product);
    $tenant = currentTestTenant();

    $normalized = app(PurgeCatalog::class)->normalize([['key' => 'sales_invoices']], $tenant->id);
    $plan = app(PurgePlanner::class)->plan($tenant->id, $normalized);

    tdpInvoice($branch, $product);

    expect(fn () => app(DataPurgeService::class)->execute($tenant, $normalized, $plan->fingerprint, tdpAdmin(), false, null))
        ->toThrow(PurgeConflictException::class);
    expect(tdpCount('invoices'))->toBe(2)
        ->and(TenantDataPurge::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles(config('tenancy-purge.backup_directory')))->toBe([]);
});

it('refuses to purge when a row of another tenant hangs off the selection', function (): void {
    $branch = tdpBranch();
    $invoice = tdpInvoice($branch, tdpProduct($branch));
    $other = Tenant::create(['name' => 'Bystander', 'slug' => 'bystander-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);

    $line = (array) DB::table('invoice_items')->where('invoice_id', $invoice->id)->first();
    unset($line['id']);
    DB::table('invoice_items')->insert([...$line, 'tenant_id' => $other->id]);

    expect(fn () => tdpPurge([['key' => 'sales_invoices']]))->toThrow(PurgeAbortedException::class, 'belong to another tenant');
    expect(tdpCount('invoices'))->toBe(1);
});

it('refuses to run two operations on one tenant at the same time', function (): void {
    $branch = tdpBranch();
    tdpInvoice($branch, tdpProduct($branch));

    $lock = Cache::lock('tenant-data-operation:'.currentTestTenant()->id, 60);
    $lock->get();

    try {
        expect(fn () => tdpPurge([['key' => 'sales_invoices']]))->toThrow(PurgeConflictException::class, 'already running');
    } finally {
        $lock->release();
    }

    expect(tdpCount('invoices'))->toBe(1);
});

it('rejects filters the category does not have, and options of another tenant', function (): void {
    $tenant = currentTestTenant();
    $other = Tenant::create(['name' => 'Bystander', 'slug' => 'bystander-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    $foreignBranch = app(CurrentContext::class)->runForTenant($other, fn () => testBranch(['name' => 'Theirs']));

    expect(fn () => app(PurgeCatalog::class)->normalize([['key' => 'customers', 'filters' => ['branch' => [1]]]], $tenant->id))
        ->toThrow(ValidationException::class);
    expect(fn () => app(PurgeCatalog::class)->normalize([['key' => 'sales_invoices', 'filters' => ['branch' => [$foreignBranch->id]]]], $tenant->id))
        ->toThrow(ValidationException::class);
    expect(fn () => app(PurgeCatalog::class)->normalize([['key' => 'nope']], $tenant->id))
        ->toThrow(ValidationException::class);
});

// ── Backup, history & restore ────────────────────────────────────────────

it('records the purge with a checksum, retention date and audit entry', function (): void {
    $branch = tdpBranch();
    tdpInvoice($branch, tdpProduct($branch));
    $admin = tdpAdmin();

    $purge = tdpPurge([['key' => 'sales_invoices']], admin: $admin);

    expect($purge->status)->toBe(TenantDataPurge::STATUS_COMPLETED)
        ->and($purge->central_admin_id)->toBe($admin->id)
        ->and($purge->expires_at->isSameDay(now()->addDays(90)))->toBeTrue()
        ->and(PurgeBackup::exists($purge->backup_path))->toBeTrue()
        ->and($purge->backup_sha256)->toBe(PurgeBackup::checksum($purge->backup_path))
        ->and($purge->categoryLabels())->toBe('Invoices & POS sales')
        ->and(DB::table('audit_logs')->where('action', 'tenant.data_purged')->where('subject_id', currentTestTenant()->id)->exists())->toBeTrue();
});

it('restores a purge, renumbering a document number reissued since', function (): void {
    $branch = tdpBranch();
    $product = tdpProduct($branch);
    $ym = substr((string) now()->year, -2).str_pad(now()->month, 2, '0', STR_PAD_LEFT);
    $original = tdpInvoice($branch, $product);
    $lines = DB::table('invoice_items')->where('invoice_id', $original->id)->count();

    $purge = tdpPurge([['key' => 'sales_invoices']]);
    $reissued = tdpInvoice($branch, $product);
    expect($reissued->invoice_number)->toBe("I{$ym}000001");

    $preview = app(DataRestoreService::class)->check($purge);
    expect($preview['dry_run'])->toBeTrue()
        ->and(DB::table('invoices')->where('id', $original->id)->exists())->toBeFalse();

    $report = app(DataRestoreService::class)->restore($purge, tdpAdmin());

    expect($report['total_restored'])->toBe($preview['total_restored'])
        ->and($report['skipped']['total'])->toBe(0)
        ->and(DB::table('invoices')->where('id', $original->id)->value('invoice_number'))->toBe("I{$ym}000002")
        ->and(DB::table('invoices')->where('id', $reissued->id)->value('invoice_number'))->toBe("I{$ym}000001")
        ->and(DB::table('invoice_items')->where('invoice_id', $original->id)->count())->toBe($lines)
        ->and($purge->refresh()->status)->toBe(TenantDataPurge::STATUS_RESTORED)
        ->and($purge->isRestorable())->toBeFalse();

    expect(fn () => app(DataRestoreService::class)->restore($purge, tdpAdmin()))->toThrow(PurgeAbortedException::class, 'already restored');
});

it('restores the catalogue including rows of tables without a tenant_id', function (): void {
    $branch = tdpBranch();
    $product = tdpProduct($branch);
    ProductAttribute::create(['product_id' => $product->id, 'key' => 'size', 'value' => 'XL', 'sort_order' => 0]);

    $purge = tdpPurge([['key' => 'catalog_products']]);
    expect(DB::table('products')->where('id', $product->id)->exists())->toBeFalse();

    $report = app(DataRestoreService::class)->restore($purge, tdpAdmin());

    expect($report['skipped']['total'])->toBe(0)
        ->and(DB::table('products')->where('id', $product->id)->exists())->toBeTrue()
        ->and(DB::table('product_attributes')->where('product_id', $product->id)->value('value'))->toBe('XL');
});

it('marks expired purges and removes their backup', function (): void {
    $branch = tdpBranch();
    tdpInvoice($branch, tdpProduct($branch));
    $purge = tdpPurge([['key' => 'sales_invoices']]);
    $path = $purge->backup_path;

    $this->travel(91)->days();
    $this->artisan('tenant-data:prune-backups')->assertSuccessful();

    $purge->refresh();
    expect($purge->status)->toBe(TenantDataPurge::STATUS_EXPIRED)
        ->and($purge->backup_path)->toBeNull()
        ->and(PurgeBackup::exists($path))->toBeFalse()
        ->and($purge->isRestorable())->toBeFalse();
});
