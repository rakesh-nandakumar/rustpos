<?php

use App\Filament\Pages\Reports\CustomersReport;
use App\Filament\Pages\Reports\ExpensesReport;
use App\Filament\Pages\Reports\ExpiryReport;
use App\Filament\Pages\Reports\InventoryReport;
use App\Filament\Pages\Reports\InvoicesReport;
use App\Filament\Pages\Reports\PaymentsReport;
use App\Filament\Pages\Reports\ReturnsReport;
use App\Filament\Pages\Reports\SalesReport;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Customers\Customer;
use App\Models\Inventory\InventorySnapshot;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\People\Employee;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\StockMovementService;
use App\Support\Invoice\InvoiceBusiness;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 9 (docs/migration-plan.md) — ported from ReportController. Covers each
 * routed report's permission gate, its computed summary/rows, and the CSV
 * export's separate `.export` permission check.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function reportUser(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...$permissions);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function reportProduct(float $salePrice = 100): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'RPT'], ['name' => 'RPT', 'is_active' => true]);

    $product = Product::create([
        'name' => 'Report Item '.uniqid(),
        'sku' => 'RPT-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
    ]);
    // The product row no longer carries a price — keep the fixture's choice
    // in memory so reportStock()'s lot prices itself from it.
    $product->setAttribute('sale_price', $salePrice);

    return $product;
}

/**
 * Stock a product with a sellable lot — the lot IS the price, and
 * InvoiceService::create() reprices every product line from it.
 */
function reportStock(Product $product, Branch $branch, float $qty): void
{
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: $qty, unitCost: 40,
    );

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'RPT-B-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $product->sale_price,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

/**
 * Ring up a sale of $qty units. The unit price is ALWAYS the product's catalog
 * price — InvoiceService::create() reprices every product line from the lot
 * and ignores the submitted unit_price, so the payment split must be derived
 * the same way or PaymentService rejects it as exceeding the balance.
 */
function reportSale(Branch $branch, Product $product, float $qty, bool $paid): float
{
    reportStock($product, $branch, $qty + 5);

    $lineTotal = $qty * (float) $product->sale_price;

    app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => $qty, 'unit_price' => (float) $product->sale_price]],
        splits: $paid ? [['method' => 'cash', 'amount' => $lineTotal]] : [],
    );

    return $lineTotal;
}

it('renders the sales report for a permitted user', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_sales.access'));

    $this->get(tenantUrl('/app/reports/sales'))->assertOk();
});

it('blocks the sales report without its access permission', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_invoices.access'));

    $this->get(tenantUrl('/app/reports/sales'))->assertForbidden();
});

it('computes the sales report summary over the selected window', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_sales.access'));
    $product = reportProduct();

    reportSale($branch, $product, qty: 2, paid: true);   // 200 paid
    reportSale($branch, $product, qty: 3, paid: false);  // 300 due

    $summary = Livewire::test(SalesReport::class)->instance()->summary();

    expect($summary['Total sales'])->toBe('Rs. 500.00');
    expect($summary['Total paid'])->toBe('Rs. 200.00');
    expect($summary['Total due'])->toBe('Rs. 300.00');
    expect($summary['Invoices'])->toBe('2');
});

it('excludes sales outside the selected date window', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_sales.access'));
    $product = reportProduct();
    reportSale($branch, $product, qty: 2, paid: true);

    // The report now uses the shared date-range preset: switch it to Custom
    // and pick a window a year back.
    $page = Livewire::test(SalesReport::class)
        ->set('tableFilters.date.range', 'custom')
        ->set('tableFilters.date.from', now()->subYear()->toDateString())
        ->set('tableFilters.date.to', now()->subYear()->addDay()->toDateString())
        ->instance();

    expect($page->rows())->toBe([]);
    expect($page->summary()['Invoices'])->toBe('0');
});

it('defaults the date window to today', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_sales.access'));

    $page = Livewire::test(SalesReport::class)->instance();

    expect($page->dateRangeDescription())->toBe('Today');
});

it('filters the inventory report by stock status', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access'));

    $outOfStock = reportProduct();
    $lowStock = reportProduct();
    $normalStock = reportProduct();
    reportStock($lowStock, $branch, 5);
    reportStock($normalStock, $branch, 15);

    $outRows = Livewire::test(InventoryReport::class)
        ->set('tableFilters.stock_status.value', 'out')
        ->instance()
        ->rows();
    $lowRows = Livewire::test(InventoryReport::class)
        ->set('tableFilters.stock_status.value', 'low')
        ->instance()
        ->rows();
    $normalRows = Livewire::test(InventoryReport::class)
        ->set('tableFilters.stock_status.value', 'normal')
        ->instance()
        ->rows();

    expect(collect($outRows)->pluck('name')->all())->toContain($outOfStock->name)
        ->and(collect($lowRows)->pluck('name')->all())->toContain($lowStock->name)
        ->and(collect($normalRows)->pluck('name')->all())->toContain($normalStock->name);
});

it('shows the inventory cost price column only when the tenant has costs', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access'));

    $noCostProduct = reportProduct();
    $withoutCosts = Livewire::test(InventoryReport::class)->instance();
    expect($withoutCosts->columns())->not->toHaveKey('cost_price');

    reportStock($noCostProduct, $branch, 5);

    $withCosts = Livewire::test(InventoryReport::class)->instance();
    expect($withCosts->columns())->toHaveKey('cost_price')
        ->and($withCosts->columns()['cost_price'])->toBe('Cost Price');
});

it('hides the branch filter for a single-branch tenant', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_invoices.access'));

    $singleBranchPage = Livewire::test(InvoicesReport::class)->instance();
    expect($singleBranchPage->shouldShowBranchFilter())->toBeFalse();
});

it('shows the branch filter for a multi-branch tenant', function (): void {
    testBranch();

    $secondBranch = new Branch;
    $secondBranch->forceFill([
        'name' => 'Second Branch',
        'is_active' => true,
        'tenant_id' => currentTestTenant()->id,
    ]);
    $secondBranch->save();
    expect(Branch::query()->active()->count())->toBe(2);
    expect(app(InvoicesReport::class)->shouldShowBranchFilter())->toBeTrue();
});

it('checks whether the tenant has employees for salesperson filters', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_invoices.access'));

    expect(Employee::tenantHasEmployees())->toBeFalse();

    Employee::create([
        'employee_id' => 'EMP-REPORT',
        'first_name' => 'Report',
        'last_name' => 'Employee',
        'is_active' => true,
    ]);

    expect(Employee::tenantHasEmployees())->toBeTrue();
});

it('offers the CSV export only to a user holding the export permission', function (): void {
    $branch = testBranch();

    // access only — no export.
    $this->actingAs(reportUser($branch, 'reports_sales.access'));
    expect(Livewire::test(SalesReport::class)->instance()->canExport())->toBeFalse();

    // access + export.
    $this->actingAs(reportUser($branch, 'reports_sales.access', 'reports_sales.export'));
    expect(Livewire::test(SalesReport::class)->instance()->canExport())->toBeTrue();
});

it('refuses a CSV export attempted without the export permission', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_sales.access'));

    // The guard lives in exportCsv() itself, not only on the button's
    // visibility — matching the source's abort_unless().
    expect(fn () => Livewire::test(SalesReport::class)->instance()->exportCsv())
        ->toThrow(HttpException::class);
});

it('streams a CSV whose header row matches the report columns', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_sales.access', 'reports_sales.export'));
    $product = reportProduct(salePrice: 250);
    reportSale($branch, $product, qty: 1, paid: true);

    $page = Livewire::test(SalesReport::class)->instance();
    $response = $page->exportCsv();

    ob_start();
    $response->sendContent();
    $csv = ob_get_clean();

    expect($response->headers->get('Content-Type'))->toContain('text/csv');
    expect($csv)->toContain('Date,"Invoice #",Customer,Total,Paid,Due,Status');
    expect($csv)->toContain('250');
});

it('exports a CSV that respects the applied date range', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_sales.access', 'reports_sales.export'));
    $product = reportProduct(salePrice: 250);
    reportSale($branch, $product, qty: 1, paid: true);

    // Sales were created today; asking for last month must produce a header
    // row only — the export is built from the table's filtered query.
    $page = Livewire::test(SalesReport::class)
        ->set('tableFilters.date.range', 'custom')
        ->set('tableFilters.date.from', now()->subMonthNoOverflow()->startOfMonth()->toDateString())
        ->set('tableFilters.date.to', now()->subMonthNoOverflow()->endOfMonth()->toDateString())
        ->instance();

    $response = $page->exportCsv();

    ob_start();
    $response->sendContent();
    $csv = ob_get_clean();

    expect($csv)->toContain('Date,"Invoice #",Customer,Total,Paid,Due,Status');
    expect($csv)->not->toContain('250');
});

it('builds the 80mm receipt payload from the filtered dataset', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_sales.access', 'reports_sales.export'));
    $product = reportProduct(salePrice: 250);
    reportSale($branch, $product, qty: 1, paid: true);

    $page = Livewire::test(SalesReport::class)->instance();

    $payload = invade($page)->receiptPayload();

    expect($payload['title'])->toBe('Sales Report');
    expect($payload['rows'])->toHaveCount(1);
    expect($payload['totals'][0])->toBe(['label' => 'Total sales', 'value' => 'Rs. 250.00']);
});

it('renders the invoices report and totals its rows', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_invoices.access'));
    $product = reportProduct(salePrice: 50);
    reportSale($branch, $product, qty: 4, paid: true);

    $this->get(tenantUrl('/app/reports/invoices'))
        ->assertOk()
        ->assertSee('Invoice Report');

    $summary = Livewire::test(InvoicesReport::class)->instance()->summary();
    expect($summary['Total invoiced'])->toBe('Rs. 200.00');
    expect($summary['Total paid'])->toBe('Rs. 200.00');
    expect($summary['Invoices'])->toBe('1');
});

it('prints a concise filtered invoice report on the 80mm roll', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_invoices.access', 'reports_invoices.export'));
    $product = reportProduct(salePrice: 50);
    reportSale($branch, $product, qty: 4, paid: true);

    $livewire = Livewire::test(InvoicesReport::class)
        ->call('printReceipt')
        ->assertDispatched('report-print-receipt');

    $payload = invade($livewire->instance())->receiptPayload();
    $html = view('filament.pages.reports.print-80', [
        ...$payload,
        'business' => InvoiceBusiness::forTenant(app(CurrentContext::class)->tenant()),
    ])->render();

    expect($payload['recordCount'])->toBe(1)
        ->and($payload['summary']['Total invoiced'])->toBe('Rs. 200.00')
        ->and($payload['rows'])->toHaveCount(1)
        ->and($html)->toContain('@page { size: 80mm auto; margin: 0; }')
        ->and($html)->toContain('Invoice Report')
        ->and($html)->toContain('Total outstanding')
        ->and($html)->not->toContain('Payment Status');
});

it('renders the inventory report with stock and value figures', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access'));
    $product = reportProduct(salePrice: 20);

    reportStock($product, $branch, 7);

    $this->get(tenantUrl('/app/reports/inventory'))->assertOk();

    $page = Livewire::test(InventoryReport::class)->instance();
    $summary = $page->summary();

    expect($summary['Total products'])->toBe('1');
    // 7 units at a 40.00 batch cost and a 20.00 sale price.
    expect(array_key_first($summary))->toBe('Total Stock Value')
        ->and($summary['Total Stock Value'])->toBe('Rs. 280.00')
        ->and($summary['Total Sales Value'])->toBe('Rs. 140.00');
    // 7 <= the default threshold of 10, and above zero → low, not out.
    expect($summary['Low stock'])->toBe('1');
    expect($summary['Out of stock'])->toBe('0');
});

it('filters inventory by product name and groups its barcode variants by the first default attribute', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access', 'reports_inventory.export'));
    setTenantSettings(['pos_default_product_attributes' => [['key' => 'Color'], ['key' => 'Size']]]);

    foreach ([['Green', '21', 3], ['Green', '22', 4], ['Red', '21', 5], ['Red', '25', 6], [null, '30', 0]] as $index => [$color, $size, $stock]) {
        $product = reportProduct();
        Product::whereKey($product->id)->update(['name' => 'pd21', 'barcode' => 'VAR-'.($index + 1)]);
        $product->attributes()->createMany([
            ['key' => 'Color', 'value' => $color],
            ['key' => 'Size', 'value' => $size, 'sort_order' => 1],
        ]);
        if ($stock > 0) {
            reportStock($product, $branch, $stock);
        }
    }
    $unrelated = reportProduct();
    reportStock($unrelated, $branch, 9);

    $otherTenant = Tenant::create(['name' => 'Other tenant', 'slug' => 'other-inventory', 'status' => Tenant::STATUS_ACTIVE]);
    app(CurrentContext::class)->runForTenant($otherTenant, function (): void {
        (new LookupSeeder)->run();
        Product::whereKey(reportProduct()->id)->update(['name' => 'Other tenant only']);
        Product::whereKey(reportProduct()->id)->update(['name' => 'pd21']);
    });

    $page = Livewire::test(InventoryReport::class);
    $options = $page->instance()->getTable()->getFilter('product_name')->getOptions();
    expect(array_values($options))->toContain('pd21', $unrelated->name)
        ->not->toContain('Other tenant only')
        ->and(array_count_values(array_values($options))['pd21'])->toBe(1);

    $page->set('tableFilters.product_name.value', 'pd21')
        ->assertSee('Color: Green')
        ->assertSee('Color: Red')
        ->assertSee('Color: Not specified')
        ->assertSee('Size: 22')
        ->assertSee('VAR-1')
        ->assertDontSee('Color: Green · Size: 22')
        ->assertSeeHtml('fi-ta-group-heading');

    $rows = $page->instance()->rows();
    expect($rows)->toHaveCount(5)
        ->and($page->instance()->getTableGrouping())->not->toBeNull()
        ->and(substr_count($page->html(), 'fi-ta-group-heading'))->toBe(3)
        ->and(array_column($rows, 'name'))->toBe(array_fill(0, 5, 'pd21'))
        ->and(collect($rows)->keyBy('barcode')['VAR-2']['attributes'])->toBe('Color: Green · Size: 22')
        ->and(collect($rows)->keyBy('barcode')['VAR-2']['stock'])->toBe(4.0)
        ->and($page->instance()->summary()['Total products'])->toBe('5');

    $page->set('tableFilters.stock_status.value', 'out');
    expect(array_column($page->instance()->rows(), 'barcode'))->toBe(['VAR-5']);

    $page->set('tableFilters.product_name.value', null)
        ->set('tableFilters.stock_status.value', null);
    expect($page->instance()->getTableGrouping())->toBeNull()
        ->and($page->instance()->rows())->toHaveCount(6);
});

it('filters Crystal current inventory by Art Number instead of product name', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access', 'reports_inventory.export'));
    currentTestTenant()->update(['name' => 'Crystal', 'slug' => 'crystal']);
    app(CurrentContext::class)->setTenant(currentTestTenant());
    setTenantSettings(['pos_default_product_attributes' => [
        ['key' => 'Art Number'],
        ['key' => 'Color'],
        ['key' => 'Size'],
    ]]);

    $first = reportProduct();
    Product::whereKey($first->id)->update(['name' => 'Crystal boot A']);
    $first->attributes()->createMany([
        ['key' => 'Art Number', 'value' => 'ART-100'],
        ['key' => 'Color', 'value' => 'Tan'],
        ['key' => 'Size', 'value' => '28'],
    ]);
    reportStock($first, $branch, 2);

    $second = reportProduct();
    Product::whereKey($second->id)->update(['name' => 'Crystal boot B']);
    $second->attributes()->createMany([
        ['key' => 'art number', 'value' => 'ART-100'],
        ['key' => 'Color', 'value' => 'Red'],
        ['key' => 'Size', 'value' => '30'],
    ]);
    reportStock($second, $branch, 3);

    $third = reportProduct();
    Product::whereKey($third->id)->update(['name' => 'Crystal boot C']);
    $third->attributes()->createMany([
        ['key' => 'Art Number', 'value' => 'ART-100'],
        ['key' => 'Color', 'value' => 'tAn'."\u{00A0}"],
        ['key' => 'Size', 'value' => '27'],
    ]);
    reportStock($third, $branch, 5);

    $different = reportProduct();
    Product::whereKey($different->id)->update(['name' => 'ART-100']);
    $different->attributes()->createMany([
        ['key' => 'Art Number', 'value' => 'ART-200'],
        ['key' => 'Color', 'value' => 'Red'],
        ['key' => 'Size', 'value' => '22'],
    ]);
    reportStock($different, $branch, 4);

    $page = Livewire::test(InventoryReport::class);
    $filter = $page->instance()->getTable()->getFilter('product_name');
    $options = $filter->getOptions();

    expect($filter->getLabel())->toBe('Art Number')
        ->and(array_values($options))->toContain('ART-100', 'ART-200', 'All Art Numbers')
        ->not->toContain('Crystal boot A', 'Crystal boot B');

    $page->set('tableFilters.product_name.value', 'ART-100')
        ->assertSee('Art Number: ART-100')
        ->assertSee('Color: Red')
        ->assertSee('Color: Tan')
        ->assertSee('Size: 28')
        ->assertSee('Size: 30')
        ->assertSee('Size: 27')
        ->assertDontSee('Color: Red · Size: 28')
        ->assertSeeHtml('bg-yellow-100 px-1 font-semibold text-yellow-900')
        ->assertDontSeeHtml('border-primary-300')
        ->assertDontSeeHtml('border-success-300');

    $rows = $page->instance()->rows();
    expect(array_column($rows, 'name'))->toBe(['Crystal boot A', 'Crystal boot B', 'Crystal boot C'])
        ->and(array_column($rows, 'attributes'))->toBe(['Size: 28', 'Size: 30', 'Size: 27'])
        ->and(substr_count($page->html(), 'fi-ta-group-heading'))->toBe(2);

    $csvResponse = $page->instance()->exportCsv();
    ob_start();
    $csvResponse->sendContent();
    $csv = ob_get_clean();
    expect($csv)->toContain('Size: 28')->not->toContain('Color: Red · Size: 28');
});

it('respects accessible and selected branches when filtering product variants', function (): void {
    $branch = testBranch();
    $second = Branch::create(['name' => 'Second branch', 'is_active' => true]);
    $restricted = Branch::create(['name' => 'Restricted branch', 'is_active' => true]);
    $user = reportUser($branch, 'reports_inventory.access');
    $user->warehouses()->attach($second->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setAllBranches();
    setTenantSettings(['pos_default_product_attributes' => [['key' => 'Color'], ['key' => 'Size']]]);

    $product = reportProduct();
    Product::whereKey($product->id)->update(['name' => 'pd21', 'barcode' => 'BRANCH-VAR']);
    $product->attributes()->createMany([['key' => 'Color', 'value' => 'Green'], ['key' => 'Size', 'value' => '21']]);
    reportStock($product, $branch, 2);
    reportStock($product, $second, 3);
    reportStock($product, $restricted, 50);

    $page = Livewire::test(InventoryReport::class)
        ->set('tableFilters.product_name.value', 'pd21');

    expect($page->instance()->rows()[0]['stock'])->toBe(5.0);

    $page->set('tableFilters.branch.value', (string) $second->id);
    expect($page->instance()->rows()[0]['stock'])->toBe(3.0);

    $page->set('tableFilters.branch.value', (string) $restricted->id);
    expect($page->instance()->rows()[0]['stock'])->toBe(5.0);
});

it('groups all product variants by name and default attribute while preserving other filters and exports', function (): void {
    $branch = testBranch();
    $second = Branch::create(['name' => 'Second branch', 'is_active' => true]);
    $restricted = Branch::create(['name' => 'Restricted branch', 'is_active' => true]);
    $user = reportUser($branch, 'reports_inventory.access', 'reports_inventory.export');
    $user->warehouses()->attach($second->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setAllBranches();
    setTenantSettings(['pos_default_product_attributes' => [['key' => 'Color'], ['key' => 'Size']]]);

    foreach ([
        ['PD21', 'A-GREEN21', 'Green', '21', 2],
        ['PD21', 'A-GREEN22', 'Green', '22', 4],
        ['PD21', 'A-RED', 'Red', '25', 0],
        ['PD22', 'B-GREEN', 'Green', '21', 3],
        ['PD22', 'B-UNSET', null, '30', 0],
    ] as [$name, $barcode, $color, $size, $stock]) {
        $product = reportProduct();
        Product::whereKey($product->id)->update(['name' => $name, 'barcode' => $barcode]);
        $product->attributes()->createMany([
            ['key' => 'Color', 'value' => $color],
            ['key' => 'Size', 'value' => $size, 'sort_order' => 1],
        ]);
        if ($stock > 0) {
            reportStock($product, $branch, $stock);
        }
        if ($barcode === 'A-GREEN21') {
            reportStock($product, $second, 5);
            reportStock($product, $restricted, 50);
        }
    }

    $otherTenant = Tenant::create(['name' => 'Other tenant', 'slug' => 'all-inventory-other', 'status' => Tenant::STATUS_ACTIVE]);
    app(CurrentContext::class)->runForTenant($otherTenant, function (): void {
        (new LookupSeeder)->run();
        Product::whereKey(reportProduct()->id)->update(['name' => 'Other tenant product']);
    });

    $page = Livewire::test(InventoryReport::class);
    $options = $page->instance()->getTable()->getFilter('product_name')->getOptions();
    $allValue = array_search('All products', $options, true);
    expect($allValue)->not->toBeFalse();
    $page->set('tableFilters.product_name.value', $allValue)
        ->assertSee('PD21 — Color: Green')
        ->assertSee('PD21 — Color: Red')
        ->assertSee('PD22 — Color: Green')
        ->assertSee('PD22 — Color: Not specified')
        ->assertSee('Size: 22')
        ->assertDontSee('Color: Green · Size: 22')
        ->assertDontSee('Other tenant product');
    $rows = collect($page->instance()->rows())->keyBy('barcode');
    expect($rows)->toHaveCount(5)
        ->and($rows['A-GREEN21']['stock'])->toBe(7.0)
        ->and($rows['A-GREEN22']['attributes'])->toBe('Color: Green · Size: 22')
        ->and($page->instance()->summary()['Total products'])->toBe('5')
        ->and(substr_count($page->html(), 'fi-ta-group-heading'))->toBe(4);
    $csvResponse = $page->instance()->exportCsv();
    ob_start();
    $csvResponse->sendContent();
    $csv = ob_get_clean();
    expect($csv)->toContain('Barcode', 'Attributes', 'A-GREEN22', 'Color: Green · Size: 22');
    $page->call('exportPdf')->assertFileDownloaded();
    $payload = invade($page->instance())->receiptPayload();
    expect(collect($payload['rows'])->pluck('label')->implode(' | '))->toContain('Color: Green · Size: 22');

    $page->set('tableFilters.branch.value', (string) $second->id);
    expect(collect($page->instance()->rows())->keyBy('barcode')['A-GREEN21']['stock'])->toBe(5.0);
    $page->set('tableFilters.stock_status.value', 'out');
    expect($page->instance()->rows())->toHaveCount(4);

    $page->set('tableFilters.product_name.value', null)
        ->set('tableFilters.branch.value', 'all')
        ->set('tableFilters.stock_status.value', null);
    expect($page->instance()->getTableGrouping())->toBeNull()
        ->and($page->instance()->rows())->toHaveCount(5);
});

it('groups all products by name without defaults and keeps reserved product names selectable', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access'));
    foreach (['__inventory_all_products__', '__inventory_product__:item'] as $name) {
        $product = reportProduct();
        Product::whereKey($product->id)->update(['name' => $name]);
        $product->attributes()->create(['key' => 'Material', 'value' => 'Leather']);
    }
    $page = Livewire::test(InventoryReport::class);
    $options = $page->instance()->getTable()->getFilter('product_name')->getOptions();
    $allValue = array_search('All products', $options, true);
    $page->set('tableFilters.product_name.value', $allValue)
        ->assertSee('Material: Leather')
        ->assertSee('__inventory_all_products__')
        ->assertSee('__inventory_product__:item');
    expect($page->instance()->getTableGrouping())->not->toBeNull()
        ->and($page->instance()->rows())->toHaveCount(2)
        ->and(substr_count($page->html(), 'fi-ta-group-heading'))->toBe(2);
    foreach (['__inventory_all_products__', '__inventory_product__:item'] as $name) {
        $page->set('tableFilters.product_name.value', array_search($name, $options, true));
        expect(array_column($page->instance()->rows(), 'name'))->toBe([$name]);
    }
});

it('shows attributes without grouping when no default attribute is configured', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access'));
    $product = reportProduct();
    Product::whereKey($product->id)->update(['name' => 'Unconfigured variant']);
    $product->attributes()->create(['key' => 'Material', 'value' => 'Leather']);

    $page = Livewire::test(InventoryReport::class)
        ->set('tableFilters.product_name.value', 'Unconfigured variant')
        ->assertSee('Material: Leather');

    expect($page->instance()->getTableGrouping())->toBeNull()
        ->and($page->instance()->rows()[0]['attributes'])->toBe('Material: Leather');
});

it('omits the grouping attribute only from the table, including when it is the only attribute', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access', 'reports_inventory.export'));
    setTenantSettings(['pos_default_product_attributes' => [['key' => 'Material']]]);
    $product = reportProduct();
    Product::whereKey($product->id)->update(['name' => 'Leather item']);
    $product->attributes()->create(['key' => 'material', 'value' => 'Leather']);

    $page = Livewire::test(InventoryReport::class)
        ->set('tableFilters.product_name.value', 'Leather item')
        ->assertSee('Material: Leather')
        ->assertDontSee('material: Leather');

    expect($page->instance()->rows()[0]['attributes'])->toBe('material: Leather');
});

it('filters current inventory rows by stock status', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access'));

    $low = reportProduct();
    Product::query()->whereKey($low->id)->update(['reorder_level' => 5]);
    reportStock($low, $branch, 2);

    $normal = reportProduct();
    Product::query()->whereKey($normal->id)->update(['reorder_level' => 5]);
    reportStock($normal, $branch, 20);

    $out = reportProduct();

    $lowComponent = Livewire::test(InventoryReport::class)
        ->set('tableFilters.stock_status.value', 'low');

    expect($lowComponent->instance()->getTableFilterState('stock_status'))->toBe(['value' => 'low']);

    $lowRows = $lowComponent->instance()->rows();
    $normalRows = Livewire::test(InventoryReport::class)
        ->set('tableFilters.stock_status.value', 'normal')
        ->instance()
        ->rows();
    $outRows = Livewire::test(InventoryReport::class)
        ->set('tableFilters.stock_status.value', 'out')
        ->instance()
        ->rows();

    expect(array_column($lowRows, 'name'))->toBe([$low->name])
        ->and(array_column($normalRows, 'name'))->toBe([$normal->name])
        ->and(array_column($outRows, 'name'))->toBe([$out->name]);
});

it('captures both cost and sales values in historical inventory snapshots', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access'));
    $product = reportProduct(salePrice: 20);
    reportStock($product, $branch, 7);
    $date = now()->subDay()->toDateString();

    expect(Artisan::call('app:capture-inventory-snapshot', ['--date' => $date]))->toBe(0);

    $snapshot = InventorySnapshot::query()
        ->whereDate('snapshot_date', $date)
        ->where('product_id', $product->id)
        ->where('branch_id', $branch->id)
        ->firstOrFail();

    expect((float) $snapshot->stock_cost_value)->toBe(280.0)
        ->and((float) $snapshot->stock_value)->toBe(140.0);

    $page = Livewire::withQueryParams(['view' => 'historical'])
        ->test(InventoryReport::class)
        ->instance();
    $summary = $page->summary();

    expect(array_key_first($summary))->toBe('Total Stock Value')
        ->and($summary['Total Stock Value'])->toBe('Rs. 280.00')
        ->and($summary['Total Sales Value'])->toBe('Rs. 140.00');
});

it('marks historical cost values unavailable when a snapshot predates cost capture', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access'));
    $product = reportProduct();

    InventorySnapshot::create([
        'snapshot_date' => now()->subDay()->toDateString(),
        'product_id' => $product->id,
        'branch_id' => $branch->id,
        'stock_quantity' => 3,
        'stock_value' => 120,
    ]);

    $page = Livewire::withQueryParams(['view' => 'historical'])
        ->test(InventoryReport::class)
        ->instance();
    $summary = $page->summary();

    expect($summary['Total Stock Value'])->toBe('Not captured')
        ->and($summary['Total Sales Value'])->toBe('Rs. 120.00');
});

it('hides the cost-based value when cost tracking is disabled', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access'));
    setTenantSettings(['cost_tracking_mode' => 'disabled']);
    $product = reportProduct(salePrice: 20);
    reportStock($product, $branch, 7);

    $summary = Livewire::test(InventoryReport::class)->instance()->summary();

    expect($summary)->not->toHaveKey('Total Stock Value')
        ->and($summary['Total Sales Value'])->toBe('Rs. 140.00');
});

it('classifies a zero-stock product as out of stock, not low', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_inventory.access'));
    reportProduct();

    $summary = Livewire::test(InventoryReport::class)->instance()->summary();

    expect($summary['Out of stock'])->toBe('1');
    expect($summary['Low stock'])->toBe('0');
});

it('renders the customers report with lifetime aggregates', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_customers.access'));

    $customer = Customer::create([
        'business_name' => 'Report Customer', 'phone' => '0788888888', 'is_active' => true,
    ]);

    $product = reportProduct();
    reportStock($product, $branch, 10);
    app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100]],
    );

    $this->get(tenantUrl('/app/reports/customers'))->assertOk();

    $rows = Livewire::test(CustomersReport::class)->instance()->rows();

    expect($rows)->toHaveCount(1);
    expect($rows[0]['name'])->toBe('Report Customer');
    expect($rows[0]['total_purchases'])->toBe(200.0);
    expect($rows[0]['total_due'])->toBe(200.0);
});

it('renders the returns report', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_purchases.access'));

    $this->get(tenantUrl('/app/reports/purchases'))->assertOk();

    expect(Livewire::test(ReturnsReport::class)->instance()->summary()['Count'])->toBe('0');
});

it('renders the payments report', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_payments.access'));
    $product = reportProduct(salePrice: 150);
    reportSale($branch, $product, qty: 2, paid: true);

    $this->get(tenantUrl('/app/reports/payments'))->assertOk();

    $summary = Livewire::test(PaymentsReport::class)->instance()->summary();
    expect($summary['Total collected'])->toBe('Rs. 300.00');
    expect($summary['Overdue cheques'])->toBe('0');
});

it('shows cheque columns only when the cheque payment method is selected', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_payments.access'));

    $withoutChequeFilter = Livewire::test(PaymentsReport::class)->instance();
    expect($withoutChequeFilter->columns())->not->toHaveKey('cheque_number')
        ->and($withoutChequeFilter->columns())->not->toHaveKey('cheque_date');

    $cheque = PaymentMethod::findActiveByCode(PaymentMethod::CHEQUE);
    expect($cheque)->not->toBeNull();

    $withChequeFilter = Livewire::test(PaymentsReport::class)
        ->set('tableFilters.payment_method.value', $cheque->id)
        ->instance();

    expect($withChequeFilter->columns())->toHaveKey('cheque_number')
        ->and($withChequeFilter->columns())->toHaveKey('cheque_date');
});

it('renders each placeholder report for a user holding its own permission', function (): void {
    // These three used to be gated on `dashboard.access`, which put them in the
    // sidebar of everyone who could see the dashboard with no way to hide them.
    // Each now carries a module of its own like every other report.
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'reports_expenses.access', 'reports_profit_loss.access'));

    $this->get(tenantUrl('/app/reports/expenses'))->assertOk();
    $this->get(tenantUrl('/app/reports/profit-loss'))->assertOk();
});

it('blocks the placeholder reports for a user holding only dashboard access', function (): void {
    $branch = testBranch();
    $this->actingAs(reportUser($branch, 'dashboard.access'));

    $this->get(tenantUrl('/app/reports/expenses'))->assertForbidden();
    $this->get(tenantUrl('/app/reports/profit-loss'))->assertForbidden();
    expect(ExpensesReport::canAccess())->toBeFalse();
});

it('grants the expiry report to a role holding reports_expiry.access and exports', function (): void {
    $branch = testBranch();

    // `reports_expiry` is defined in MenuDefinition (source parity, Decision #57
    // revision) and granted via the system role seed; a non-admin holding the
    // permission gets in, and export is separately gated.
    $restricted = reportUser($branch, 'reports_expiry.access');
    $this->actingAs($restricted);
    $this->get(tenantUrl('/app/reports/expiry'))->assertOk();
    expect(ExpiryReport::canAccess())->toBeTrue();
    expect(Livewire::test(ExpiryReport::class)->instance()->canExport())->toBeFalse();

    $this->actingAs(reportUser($branch, 'reports_expiry.access', 'reports_expiry.export'));
    expect(Livewire::test(ExpiryReport::class)->instance()->canExport())->toBeTrue();

    // A full admin bypasses every permission check and still gets in.
    $admin = fullAdmin();
    $admin->warehouses()->attach($branch->id);
    $this->actingAs($admin);
    $this->get(tenantUrl('/app/reports/expiry'))->assertOk();
});
