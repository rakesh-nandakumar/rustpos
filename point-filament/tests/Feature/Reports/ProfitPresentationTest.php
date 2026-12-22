<?php

use App\Filament\Pages\Reports\GrossProfitReport;
use App\Filament\Pages\Reports\NetProfitReport;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Finance\Expense;
use App\Models\Finance\OtherIncome;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\GrossProfitService;
use App\Services\InvoiceService;
use App\Services\MissingCostService;
use App\Services\NetProfitService;
use App\Services\ProfitEntryService;
use App\Services\ReturnService;
use App\Support\Reports\ProfitPresentation;
use Carbon\Carbon;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
    Carbon::setTestNow('2026-11-15 12:00:00');
});

afterEach(fn () => Carbon::setTestNow());

function sheetSale(?float $cost = 40, string $name = 'Canvas Sneaker', array $header = [], array $line = [])
{
    $branch = app(CurrentContext::class)->branchId();
    $category = MainCategory::firstOrCreate(['sort_code' => 'SHEET'], ['name' => 'Footwear']);
    $product = Product::create(['name' => $name, 'sku' => uniqid('SHEET'), 'main_category_id' => $category->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true]);
    $grn = app(GrnService::class)->create(['branch_id' => $branch], [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => $cost, 'sale_price' => 100]]);
    app(GrnService::class)->confirm($grn, auth()->id());

    return app(InvoiceService::class)->create(['branch_id' => $branch, 'channel' => 'sales', ...$header], [[
        'product_id' => $product->id, 'product_name' => $name, 'quantity' => 10, 'unit_price' => 100, ...$line,
    ]])->fresh('items');
}

function sheetEntry(string $model, string $classification, float $amount, string $name = 'Recorded expense', string $date = '2026-11-10')
{
    $category = $model::CATEGORY::create(['name' => $name, 'classification' => $classification, 'is_active' => true]);

    return app(ProfitEntryService::class)->save(new $model, ['category_id' => $category->id,
        'branch_id' => app(CurrentContext::class)->branchId(), 'amount' => $amount, $model::DATE_COLUMN => $date,
        'payment_status' => array_key_first($model::PAYMENT_STATUSES)]);
}

it('reconciles the two-column statements without double-counting COGS details or profit subtotals', function (): void {
    sheetSale();
    sheetEntry(OtherIncome::class, 'operating', 100, 'Commission');
    sheetEntry(OtherIncome::class, 'non_operating', 50, 'Other income');
    sheetEntry(Expense::class, 'operating', 200, 'Rent');
    sheetEntry(Expense::class, 'non_operating', 30, 'Other expense');
    sheetEntry(Expense::class, 'finance', 20, 'Finance fees');
    sheetEntry(Expense::class, 'income_tax', 40, 'Tax');
    $gross = ProfitPresentation::make(app(GrossProfitService::class)->report());
    $net = ProfitPresentation::make(app(NetProfitService::class)->report(), net: true);
    foreach ([$gross, $net] as $sheet) {
        expect(array_sum(array_column(array_filter($sheet['statement'], fn ($row) => $row['kind'] === 'line'), 'amount')))->toBe($sheet['profit']);
        expect(end($sheet['bridge'])['end'])->toBe($sheet['profit']);
        foreach ($sheet['statement'] as $row) {
            if ($row['components'] !== []) {
                expect(round(array_sum($row['components']), 2))->toBe(round($row['amount'], 2));
            }
        }
        $html = view('filament.pages.reports.profit-statement', ['profit' => $sheet])->render();
        expect($html)->toContain('Income &amp; deductions', 'profit-negative', '(400.00)', 'Net Sales − COGS');
    }
    expect($gross['profit'])->toBe(600.0)->and($net['profit'])->toBe(460.0);
    $ratios = collect($net['metrics'])->keyBy('label');
    expect($ratios['Gross margin']['value'])->toBe(60.0)->and($ratios['Markup on cost']['value'])->toBe(150.0)
        ->and($ratios['Net profit margin']['value'])->toBe(46.0)->and($ratios['Operating margin']['value'])->toBe(50.0)
        ->and($ratios['Finance-cost coverage']['value'])->toBe(26.0);
    expect(view('filament.pages.reports.profit-statement', ['profit' => $net])->render())->toContain('(200.00)', '(30.00)', '(20.00)', '(40.00)');
});

it('explains line and invoice discounts VAT exclusions and original return cost reversals exactly', function (): void {
    setTenantSettings(['invoice_vat_enabled' => true]);
    $invoice = sheetSale(header: ['discount' => 100], line: ['discount_type' => 'percentage', 'discount_value' => 10, 'vat_rate' => 10]);
    $item = $invoice->items->first();
    app(ReturnService::class)->create(['branch_id' => $this->branch->id, 'refund_method' => 'cash'], [[
        'invoice_id' => $invoice->id, 'invoice_item_id' => $item->id, 'product_id' => $item->product_id,
        'quantity' => 1, 'unit_price' => 100, 'is_add_back_to_stock' => true,
    ]]);
    $report = app(GrossProfitService::class)->report();
    expect($report['breakdown'])->toBe(['gross_sales' => 1000.0, 'discounts' => 200.0, 'sales_returns' => 80.0, 'sold_cogs' => 400.0, 'returned_cogs' => 40.0]);
    expect($report['totals'])->toMatchArray(['net_sales' => 720.0, 'cogs' => 360.0, 'gross_profit' => 360.0]);
    expect($report['daily_metrics'][today()->toDateString()])->toMatchArray(['net_sales' => 720.0, 'cogs' => 360.0, 'gross_profit' => 360.0, 'sales_returns' => 80.0]);
    expect(ProfitPresentation::make($report)['margin'])->toBe(50.0);
    foreach ([GrossProfitReport::class, NetProfitReport::class] as $page) {
        Livewire::test($page)->assertSee('How net sales is calculated')
            ->assertSee('Sales before discounts')->assertSee('Less: sales discounts')->assertSee('Less: sales returns')
            ->assertSee('1,000.00')->assertSee('(200.00)')->assertSee('(80.00)')->assertSee('720.00');
    }
});

it('shows N/A for zero or negative bases and retains correct loss and credit signs', function (): void {
    expect(ProfitPresentation::ratio(5, 0))->toBeNull()->and(ProfitPresentation::ratio(-5, -10))->toBeNull()
        ->and(ProfitPresentation::ratio(INF, 1))->toBeNull()->and(ProfitPresentation::amount(-12.3))->toBe('(12.30)')
        ->and(ProfitPresentation::measure(-12.3))->toBe('(12.30%)');
    $empty = ProfitPresentation::make(app(GrossProfitService::class)->report());
    expect(collect($empty['metrics'])->pluck('value')->filter())->toBeEmpty();
    $invoice = sheetSale();
    $invoice->forceFill(['created_at' => now()->subDay()])->save();
    $item = $invoice->items->first();
    app(ReturnService::class)->create(['branch_id' => $this->branch->id, 'refund_method' => 'cash'], [[
        'invoice_id' => $invoice->id, 'invoice_item_id' => $item->id, 'product_id' => $item->product_id,
        'quantity' => 1, 'unit_price' => 100, 'is_add_back_to_stock' => true,
    ]]);
    $sheet = ProfitPresentation::make(app(GrossProfitService::class)->report());
    expect($sheet['margin'])->toBeNull()->and($sheet['composition'])->toBe([])->and($sheet['profit'])->toBe(-60.0);
    expect(view('filament.pages.reports.profit-statement', ['profit' => $sheet])->render())->toContain('net return credit', '(100.00)', '(60.00)');
});

it('distinguishes verified zero cost from missing costs and refreshes provisional ratios after correction', function (): void {
    $invoice = sheetSale(null);
    $page = Livewire::test(GrossProfitReport::class)->assertSee('Estimated / Provisional')->assertSee('Assumed COGS');
    expect($page->instance()->presentation()['estimated'])->toBeTrue();
    app(MissingCostService::class)->correct($invoice->items->first()->id, 0);
    $page->call('$refresh');
    $sheet = $page->instance()->presentation();
    expect($sheet['estimated'])->toBeFalse()->and($sheet['margin'])->toBe(100.0);
    expect(collect($sheet['metrics'])->firstWhere('label', 'Markup on cost')['value'])->toBeNull();
});

it('keeps chart geometry finite for empty negative and long date ranges and combines duplicate chart labels', function (): void {
    $report = app(GrossProfitService::class)->report();
    $report['daily_metrics'] = ['2025-01-01' => ['net_sales' => 100, 'cogs' => 140, 'gross_profit' => -40],
        '2026-11-01' => ['net_sales' => 200, 'cogs' => 80, 'gross_profit' => 120]];
    $report['products'] = [
        ['product' => 'Same name', 'gross_profit' => 100], ['product' => 'Same name', 'gross_profit' => -20],
    ];
    $sheet = ProfitPresentation::make($report);
    expect($sheet['trend']['count'])->toBe(23)->and($sheet['contributions'])->toBe(['Same name' => 80]);
    foreach ($sheet['trend']['datasets'] as $dataset) {
        foreach ($dataset['points'] as $point) {
            expect(is_finite($point['x']) && is_finite($point['y']))->toBeTrue();
            expect($point['x'])->toBeBetween(62, 610)->and($point['y'])->toBeBetween(24, 182);
        }
    }
});

it('renders complete dashboards and PDF exports from filtered data with escaped names', function (): void {
    sheetSale(40, 'Canvas Sneaker');
    sheetSale(65, 'Sport Runner');
    sheetSale(110, '<img src=x onerror=alert(1)>');
    sheetEntry(Expense::class, 'operating', 250, 'Store rent');
    $gross = Livewire::test(GrossProfitReport::class)->assertOk()->assertSee('Gross Profit Statement')->assertSee('Financial ratios')->assertSee('Profit bridge');
    $gross->assertDontSeeHtml('<img src=x onerror=alert(1)>');
    $net = Livewire::test(NetProfitReport::class)->assertOk()->assertSee('Net Profit Statement')->assertSee('Net profit margin')->assertSee('Income vs Expenses');
    $gross->call('exportPdf')->assertFileDownloaded();
    $net->call('exportPdf')->assertFileDownloaded();
    $net->call('exportCsv')->assertFileDownloaded('net-profit.csv');
    $gross->filterTable('date', ['range' => 'yesterday']);
    expect($gross->instance()->presentation()['profit'])->toBe(0.0);
    $gross->assertSee('No sales or returns in this period.');
});

it('can render representative local preview artifacts without touching a live database', function (): void {
    foreach (['Canvas Sneaker' => 40, 'Sport Runner' => 65, 'Leather Loafer' => 30, 'Clearance Sandal' => 110] as $name => $cost) {
        $invoice = sheetSale($cost, $name);
        $invoice->forceFill(['created_at' => now()->startOfMonth()->addDays(count($invoice->items) + $cost % 11)])->save();
    }
    sheetSale(null, 'Heritage Trainer');
    sheetEntry(Expense::class, 'operating', 450, 'Store rent');
    sheetEntry(Expense::class, 'operating', 160, 'Team expenses');
    sheetEntry(Expense::class, 'non_operating', 50, 'One-time costs');
    sheetEntry(Expense::class, 'finance', 35, 'Finance fees');
    sheetEntry(Expense::class, 'income_tax', 80, 'Income tax');
    sheetEntry(OtherIncome::class, 'operating', 125, 'Commission');
    $gross = Livewire::test(GrossProfitReport::class)->filterTable('date', ['range' => 'this_month']);
    $net = Livewire::test(NetProfitReport::class);
    expect($gross->instance()->presentation()['estimated'])->toBeTrue()->and($net->instance()->presentation()['profit'])->toBe(900.0);
    if (getenv('VELLIX_PROFIT_PREVIEW')) {
        $directory = storage_path('framework/testing/profit-ui');
        File::ensureDirectoryExists($directory);
        foreach (['gross' => $gross, 'net' => $net] as $name => $page) {
            $profit = $page->instance()->presentation();
            $html = view('filament.pages.reports.profit-dashboard', ['profit' => $profit, 'period' => 'November 2026'])->render();
            $script = 'file:///'.str_replace('\\', '/', base_path('vendor/livewire/livewire/dist/livewire.min.js'));
            File::put($directory.'/'.$name.'.html', '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><style>body{margin:0;font-family:Segoe UI,sans-serif;background:#eef2f7}h2,h3,h4,p,dl,dd{margin:0}button{font:inherit;border:0;background:none;color:inherit}a{color:inherit}main{max-width:1280px;margin:24px auto}button:focus-visible,summary:focus-visible{outline:2px solid #3b82f6}'.File::get(resource_path('css/filament/app/profit-reports.css')).'</style></head><body><main>'.$html.'</main><script src="'.$script.'" data-csrf="preview" data-update-uri="/livewire/update"></script></body></html>');
        }
    }
});
