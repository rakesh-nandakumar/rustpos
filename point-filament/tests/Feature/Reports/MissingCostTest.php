<?php

use App\Filament\Pages\Reports\MissingCostReport;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\GrossProfitService;
use App\Services\InvoiceService;
use App\Services\MissingCostService;
use App\Services\NetProfitService;
use App\Services\ReturnService;
use Carbon\Carbon;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
    Carbon::setTestNow(Carbon::parse('2026-11-15 12:00:00'));
});

afterEach(fn () => Carbon::setTestNow());

function mcSale($branch, ?float $cost = null, array $header = [], array $line = [])
{
    return app(CurrentContext::class)->runForBranch($branch->id, function () use ($branch, $cost, $header, $line) {
        $category = MainCategory::firstOrCreate(['sort_code' => 'MC'], ['name' => 'Missing costs']);
        $product = Product::create(['name' => uniqid('Missing cost product '), 'sku' => uniqid('MC'),
            'main_category_id' => $category->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true]);
        $grn = app(GrnService::class)->create(['branch_id' => $branch->id], [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => $cost, 'sale_price' => 100]]);
        app(GrnService::class)->confirm($grn, auth()->id());

        return app(InvoiceService::class)->create(array_merge(['branch_id' => $branch->id, 'channel' => 'sales'], $header), [array_merge([
            'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 4, 'unit_price' => 100,
        ], $line)])->fresh('items');
    });
}

function mcReturn($branch, $invoice, bool $restock)
{
    $item = $invoice->items->first();

    return app(ReturnService::class)->create(['branch_id' => $branch->id, 'refund_method' => 'cash'], [[
        'invoice_id' => $invoice->id, 'invoice_item_id' => $item->id, 'product_id' => $item->product_id,
        'quantity' => 1, 'unit_price' => 100, 'is_add_back_to_stock' => $restock,
        'reason_note' => $restock ? null : 'Goods not received back.',
    ]])->fresh('items');
}

it('lists only unknown sold costs with the same discounted VAT-exclusive assumptions as Gross Profit', function (): void {
    setTenantSettings(['invoice_vat_enabled' => true]);
    $invoice = mcSale($this->branch, header: ['discount' => 20], line: ['discount_type' => 'percentage', 'discount_value' => 10, 'vat_rate' => 10]);
    mcSale($this->branch, 0);
    mcSale($this->branch, 40);
    $cancelled = mcSale($this->branch);
    $cancelled->update(['order_status_id' => Status::where('code', Status::CANCELLED)->firstOrFail()->id]);
    mcSale($this->branch)->delete();
    $items = app(MissingCostService::class)->query()->get();
    expect($items)->toHaveCount(1)->and($items->first()->id)->toBe($invoice->items->first()->id);
    expect(app(MissingCostService::class)->amounts($items->first()))->toBe(['net_sales' => 340.0, 'assumed_cogs' => 340.0]);
    expect(app(GrossProfitService::class)->report()['totals']['assumed_cogs'])->toBe(340.0);
});

it('corrects original invoice costs without changing inventory costs and immediately refreshes both profit reports', function (): void {
    $invoice = mcSale($this->branch, header: ['discount' => 40]);
    $item = $invoice->items->first();
    $batch = StockBatch::findOrFail($item->stock_batch_id);
    expect(app(NetProfitService::class)->report()['totals']['estimated'])->toBeTrue();
    $corrected = app(MissingCostService::class)->correct($item->id, '25.125');
    expect((float) $corrected->cogs_total)->toBe(100.5);
    expect($batch->fresh()->batch_cost)->toBeNull()->and((float) $batch->fresh()->available_quantity)->toBe(6.0);
    expect(app(MissingCostService::class)->query()->count())->toBe(0);
    expect(app(GrossProfitService::class)->report()['totals'])->toMatchArray(['net_sales' => 360.0, 'verified_cogs' => 100.5, 'assumed_cogs' => 0.0, 'gross_profit' => 259.5, 'estimated' => false]);
    expect(app(NetProfitService::class)->report()['totals'])->toMatchArray(['net_profit' => 259.5, 'estimated' => false]);
    $batch->update(['batch_cost' => 999]);
    expect(app(GrossProfitService::class)->report()['totals']['cogs'])->toBe(100.5);
    expect(fn () => app(MissingCostService::class)->correct($item->id, 30))->toThrow(ValidationException::class);
});

it('updates original return cost reversals while retaining cost for refund-only returns', function (bool $restock, float $expectedCost): void {
    $invoice = mcSale($this->branch, header: ['discount' => 40]);
    $returned = mcReturn($this->branch, $invoice, $restock)->items->first();
    app(MissingCostService::class)->correct($invoice->items->first()->id, 20);
    expect((float) $returned->fresh()->net_sales_reversal)->toBe(90.0)
        ->and((float) $returned->fresh()->verified_cogs_reversal)->toBe($restock ? 20.0 : 0.0)
        ->and((float) $returned->fresh()->assumed_cogs_reversal)->toBe(0.0);
    expect(app(GrossProfitService::class)->report()['totals'])->toMatchArray(['net_sales' => 270.0, 'cogs' => $expectedCost, 'estimated' => false]);
    expect(app(NetProfitService::class)->report()['totals'])->toMatchArray(['net_profit' => 270.0 - $expectedCost, 'estimated' => false]);
})->with([[true, 60.0], [false, 80.0]]);

it('accepts verified zero and rejects negative excessive or invalid costs', function (): void {
    $item = mcSale($this->branch)->items->first();
    foreach ([-1, 'abc', '', '1.1234567', '10000000000', INF] as $invalid) {
        expect(fn () => app(MissingCostService::class)->correct($item->id, $invalid))->toThrow(ValidationException::class);
    }
    expect((float) app(MissingCostService::class)->correct($item->id, 0)->cogs_total)->toBe(0.0);
    expect(app(GrossProfitService::class)->report()['totals'])->toMatchArray(['gross_profit' => 400.0, 'estimated' => false]);
});

it('enforces branch and report permissions on reads corrections and exports', function (): void {
    $own = mcSale($this->branch)->items->first();
    $other = testBranch();
    app(CurrentContext::class)->clearBranchCache();
    $foreign = mcSale($other)->items->first();
    $user = userWithPermissions('reports_missing_cost.access', 'reports_missing_cost.edit');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setAllBranches();
    expect(app(MissingCostService::class)->query()->pluck('id')->all())->toBe([$own->id]);
    expect(fn () => app(MissingCostService::class)->query($other->id))->toThrow(HttpException::class);
    expect(fn () => app(MissingCostService::class)->correct($foreign->id, 1))->toThrow(HttpException::class);
    $page = Livewire::test(MissingCostReport::class)->assertOk();
    expect(fn () => $page->instance()->exportCsv())->toThrow(HttpException::class);
    $reader = userWithPermissions('reports_missing_cost.access');
    $reader->warehouses()->attach($this->branch->id);
    $this->actingAs($reader);
    app(CurrentContext::class)->clearBranchCache();
    expect(fn () => app(MissingCostService::class)->correct($own->id, 1))->toThrow(HttpException::class);
    Livewire::test(MissingCostReport::class)->assertTableActionHidden('correctCost', $own);
    $this->actingAs(userWithPermissions('isms_grn.edit'));
    expect(fn () => app(MissingCostService::class)->query())->toThrow(HttpException::class);
    $this->get(tenantUrl('/app/reports/missing-cost'))->assertForbidden();
});

it('isolates invoice correction references by tenant and disables the report with cost tracking', function (): void {
    $tenant = currentTestTenant();
    $own = mcSale($this->branch)->items->first();
    testTenant();
    $this->seed(LookupSeeder::class);
    $branch = testBranch();
    app(CurrentContext::class)->clearBranchCache();
    $foreign = mcSale($branch)->items->first();
    app(CurrentContext::class)->setTenant($tenant);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setBranch($this->branch->id);
    expect(app(MissingCostService::class)->query()->pluck('id')->all())->toBe([$own->id]);
    expect(fn () => app(MissingCostService::class)->correct($foreign->id, 1))->toThrow(ModelNotFoundException::class);
    setTenantSettings(['cost_tracking_mode' => 'disabled']);
    expect(MissingCostReport::canAccess())->toBeFalse();
    expect(fn () => app(MissingCostService::class)->query())->toThrow(HttpException::class);
    expect(fn () => app(MissingCostService::class)->correct($own->id, 1))->toThrow(HttpException::class);
});

it('renders filters totals exports and the authorized correction action', function (): void {
    $invoice = mcSale($this->branch);
    $item = $invoice->items->first();
    $page = Livewire::test(MissingCostReport::class)->assertOk()->assertCanSeeTableRecords([$item]);
    expect($page->instance()->summary()['Affected Items'])->toBe('1');
    expect($page->instance()->rows()[0]['net_sales'])->toBe(400.0);
    $page->call('exportCsv')->assertFileDownloaded('missing-cost.csv')->call('exportPdf')->assertFileDownloaded();
    $page->filterTable('date', ['range' => 'custom', 'from' => '2026-11-14', 'to' => '2026-11-14'])->assertCanNotSeeTableRecords([$item]);
    $page->filterTable('date', ['range' => 'today'])->filterTable('product', ['id' => $item->product_id])->assertCanSeeTableRecords([$item]);
    $page->callTableAction('correctCost', $item, data: ['unit_cost' => '15.25'])->assertHasNoTableActionErrors()->assertCanNotSeeTableRecords([$item]);
    expect((float) $item->fresh()->cogs_total)->toBe(61.0)->and($page->instance()->summary()['Affected Items'])->toBe('0');
    $this->get(tenantUrl('/app/reports/missing-cost'))->assertOk();
});
