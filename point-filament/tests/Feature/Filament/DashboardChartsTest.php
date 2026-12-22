<?php

use App\Filament\Widgets\BranchSalesBarChart;
use App\Filament\Widgets\CategorySalesPolarAreaChart;
use App\Filament\Widgets\MarginBubbleChart;
use App\Filament\Widgets\MonthlySalesAreaChart;
use App\Filament\Widgets\PaymentStatusPieChart;
use App\Filament\Widgets\PriceVsStockScatterChart;
use App\Filament\Widgets\SalesChannelDoughnutChart;
use App\Filament\Widgets\SalesTrendLineChart;
use App\Filament\Widgets\TopSellingProductsBarChart;
use App\Filament\Widgets\WeekdaySalesRadarChart;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Sales\Invoice;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function chartUser(Branch $branch): User
{
    $user = userWithPermissions('dashboard.access');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function chartProduct(string $name, int $price): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'CHART'], ['name' => 'CHART', 'is_active' => true]);

    $product = Product::create([
        'name' => $name,
        'sku' => 'CHRT-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
    ]);
    // The product row no longer carries a price — keep the fixture's choice
    // in memory so chartInvoice()'s lot prices itself from it.
    $product->setAttribute('sale_price', $price);

    return $product;
}

function chartData(string $widget): array
{
    $widget = Livewire::test($widget)->instance();

    return (fn () => $this->getCachedData())->call($widget);
}

function chartLot(Branch $branch, Product $product, int $qty, float $salePrice, ?float $cost = null): StockBatch
{
    return StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'CHRT-L-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $salePrice,
        'batch_cost' => $cost,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

function chartInvoice(Branch $branch, Product $product, string $channel, int $qty, int $unitPrice, ?int $splits = null): void
{
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: $qty * 10, unitCost: 10,
    );

    // The lot IS the price: InvoiceService reprices from the sellable lot, so
    // the lot must carry the same authoritative price the product had before
    // the lot-pricing migration (charts assert on that product price even
    // when the payload unit_price differs).
    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'CHRT-B-'.uniqid(),
        'received_quantity' => $qty * 10,
        'available_quantity' => $qty * 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => (float) $product->sale_price,
        'batch_cost' => 10,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    app(InvoiceService::class)->create(
        header: ['channel' => $channel, 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => $qty, 'unit_price' => $unitPrice]],
        splits: $splits !== null ? [['method' => 'cash', 'amount' => $splits]] : [],
    );
}

it('returns a bucketed 30-day sales line for the selected branch', function (): void {
    $branch = testBranch();
    $this->actingAs(chartUser($branch));
    $product = chartProduct('Line Item', 100);

    chartInvoice($branch, $product, 'sales', 2, 100, 200);

    $data = chartData(SalesTrendLineChart::class);

    expect($data['datasets'][0]['label'])->toBe('Sales');
    expect($data['datasets'][1]['label'])->toBe('Collections');
    expect(count($data['labels']))->toBe(30);
    expect(array_sum($data['datasets'][0]['data']))->toBe(200.0);
    expect(array_sum($data['datasets'][1]['data']))->toBe(200.0);
});

it('returns a 12-month monthly sales area chart', function (): void {
    $branch = testBranch();
    $this->actingAs(chartUser($branch));
    $product = chartProduct('Area Item', 100);

    chartInvoice($branch, $product, 'sales', 1, 100);

    $data = chartData(MonthlySalesAreaChart::class);

    expect(count($data['labels']))->toBe(12);
    expect(array_sum($data['datasets'][0]['data']))->toBeGreaterThan(0);
});

it('ranks top selling products by units sold', function (): void {
    $branch = testBranch();
    $this->actingAs(chartUser($branch));
    $best = chartProduct('Best Seller', 100);
    $ok = chartProduct('Mid Seller', 100);

    chartInvoice($branch, $best, 'sales', 5, 100);
    chartInvoice($branch, $ok, 'sales', 2, 100);

    $data = chartData(TopSellingProductsBarChart::class);

    expect($data['datasets'][0]['data'])->toBe([5.0, 2.0]);
    expect($data['labels'])->toBe(['Best Seller', 'Mid Seller']);
});

it('splits revenue by branch on the bar chart', function (): void {
    $branch = testBranch();
    $other = Branch::create(['name' => 'Branch B', 'is_active' => true]);
    $user = chartUser($branch);
    $user->warehouses()->attach($other->id);
    app(CurrentContext::class)->setAllBranches();
    $this->actingAs($user);
    $product = chartProduct('Branch Item', 100);

    chartInvoice($branch, $product, 'sales', 1, 200);
    chartInvoice($other, $product, 'till', 1, 300);

    $data = chartData(BranchSalesBarChart::class);

    expect($data['labels'])->toContain('Test Branch');
    expect($data['labels'])->toContain('Branch B');
    expect($data['datasets'][0]['data'])->toContain(100.0);
});

it('groups revenue by payment status on the pie chart', function (): void {
    $branch = testBranch();
    $this->actingAs(chartUser($branch));
    $product = chartProduct('Pie Item', 100);

    chartInvoice($branch, $product, 'sales', 1, 100, 100);
    chartInvoice($branch, $product, 'sales', 1, 100);

    $data = chartData(PaymentStatusPieChart::class);

    expect($data['labels'])->toContain('Paid');
    expect($data['labels'])->toContain('Unpaid');
    expect(count($data['datasets'][0]['data']))->toBe(count($data['labels']));
});

it('groups revenue by channel on the doughnut chart', function (): void {
    $branch = testBranch();
    $this->actingAs(chartUser($branch));
    $product = chartProduct('Doughnut Item', 100);

    chartInvoice($branch, $product, 'till', 1, 100);

    $data = chartData(SalesChannelDoughnutChart::class);

    expect($data['labels'])->toBe(['Till']);
    expect($data['datasets'][0]['data'])->toBe([100.0]);
});

it('returns a 7-point radar for weekdays', function (): void {
    $branch = testBranch();
    $this->actingAs(chartUser($branch));
    $product = chartProduct('Radar Item', 100);

    chartInvoice($branch, $product, 'till', 1, 100);

    $data = chartData(WeekdaySalesRadarChart::class);

    expect(count($data['labels']))->toBe(7);
    expect(count($data['datasets']))->toBe(2);
    expect(array_sum($data['datasets'][0]['data']))->toBe(100.0);
});

it('aggregates category revenue on the polar area chart', function (): void {
    $branch = testBranch();
    $this->actingAs(chartUser($branch));
    $product = chartProduct('Polar Item', 100);

    chartInvoice($branch, $product, 'till', 1, 100);

    $data = chartData(CategorySalesPolarAreaChart::class);

    expect($data['labels'])->toBe(['CHART']);
    expect($data['datasets'][0]['data'])->toBe([100.0]);
});

it('plots products on the price vs stock scatter chart', function (): void {
    $branch = testBranch();
    $this->actingAs(chartUser($branch));
    $product = chartProduct('Scatter Item', 100);

    // One point per sellable lot: 10 units at Rs. 100.
    chartLot($branch, $product, 10, 100.0, 10);

    $data = chartData(PriceVsStockScatterChart::class);
    $points = $data['datasets'][0]['data'];

    expect($points)->toContain(['x' => 100.0, 'y' => 10.0]);
});

it('sizes bubble chart radii from stock on hand', function (): void {
    $branch = testBranch();
    $this->actingAs(chartUser($branch));
    $product = chartProduct('Bubble Item', 100);

    // One lot, 25 units at Rs. 100, no cost recorded on the consignment.
    chartLot($branch, $product, 25, 100.0);

    $data = chartData(MarginBubbleChart::class);
    $point = collect($data['datasets'][0]['data'])->first(fn ($p): bool => $p['y'] === 100.0);

    expect($point)->not->toBeNull();
    expect($point['x'])->toBe(0.0); // no purchase price recorded on the lot
    expect($point['r'])->toBe(6.0); // sqrt(25) + 1
});

it('is only visible to a user with dashboard.access', function (): void {
    $branch = testBranch();
    $unprivileged = userWithPermissions('isms_products.access');
    $unprivileged->warehouses()->attach($branch->id);
    $this->actingAs($unprivileged);

    expect(SalesTrendLineChart::canView())->toBeFalse();

    $this->actingAs(chartUser($branch));
    expect(SalesTrendLineChart::canView())->toBeTrue();
});

it('excludes an inaccessible branch from the top-selling-products and category charts in aggregate mode', function (): void {
    $branch = testBranch();
    $other = Branch::create(['name' => 'Branch Other', 'is_active' => true]);
    $user = chartUser($branch);
    app(CurrentContext::class)->setAllBranches();
    $this->actingAs($user);
    $mine = chartProduct('My Item', 100);
    $theirs = chartProduct('Their Item', 100);

    chartInvoice($branch, $mine, 'sales', 3, 100);
    chartInvoice($other, $theirs, 'sales', 5, 100);

    $topProducts = chartData(TopSellingProductsBarChart::class);
    expect($topProducts['labels'])->toBe(['My Item']);

    $categories = chartData(CategorySalesPolarAreaChart::class);
    expect(array_sum($categories['datasets'][0]['data']))->toBe(300.0);
});

it('excludes another branch on the revenue pie chart', function (): void {
    $branch = testBranch();
    $this->actingAs(chartUser($branch));
    $product = chartProduct('Branch Scoped', 100);

    $other = Branch::create(['name' => 'Branch C', 'is_active' => true]);
    app(StockMovementService::class)->record(
        branchId: $other->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: 10, unitCost: 10,
    );
    StockBatch::create([
        'branch_id' => $other->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'CHRT-C-'.uniqid(),
        'received_quantity' => 10,
        'available_quantity' => 10,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => 500,
        'batch_cost' => 10,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    app(InvoiceService::class)->create(
        header: ['channel' => 'sales', 'branch_id' => $other->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 500]],
    );

    $data = chartData(PaymentStatusPieChart::class);

    expect(array_sum($data['datasets'][0]['data']))->toBe(0);
    expect(Invoice::query()->withoutGlobalScope(BranchScope::class)->count())->toBe(1);
});
