<?php

use App\Filament\Pages\Reports\SalesItemSummaryReport;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Sales\Invoice;
use App\Models\SalesItemSummary;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
});

function itemSummarySale($branch, string $name, float $quantity = 1, array $line = []): Invoice
{
    $invoice = Invoice::create(['invoice_number' => uniqid('SUMMARY-'), 'branch_id' => $branch->id, 'channel' => 'sales',
        'order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::DELIVERED),
        'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::UNPAID),
        'subtotal' => $quantity * 100, 'net_total' => $quantity * 100]);
    $invoice->items()->create(array_merge(['product_id' => null, 'product_name' => $name, 'quantity' => $quantity,
        'unit_price' => 100, 'line_total' => $quantity * 100, 'vat_amount' => 0, 'discount_amount' => 0], $line));

    return $invoice;
}

it('renders multiple unlisted product groups with unique non-null row keys', function (): void {
    itemSummarySale($this->branch, 'Unlisted shoes', 2);
    itemSummarySale($this->branch, 'Unlisted shoes', 3);
    itemSummarySale($this->branch, 'Unlisted bag');
    // Reproduce the old view's nullable product key that triggered the 500.
    expect(SalesItemSummary::where('product_name', 'Unlisted shoes')->firstOrFail()->getKey())->toBeNull();

    $page = Livewire::test(SalesItemSummaryReport::class)->assertOk()->assertSee('Unlisted shoes')->assertSee('Unlisted bag');
    $records = $page->instance()->filteredQuery()->get();
    $keys = $records->map(fn ($record) => $page->instance()->getTableRecordKey($record));
    expect($keys)->toHaveCount(2)->and($keys->unique())->toHaveCount(2);
    expect($keys->every(fn ($key) => is_string($key) && $key !== ''))->toBeTrue();
    expect($page->instance()->summary())->toMatchArray(['Total quantity' => '6', 'Products' => '2']);
    $page->call('$refresh');
    expect($page->instance()->filteredQuery()->get()->map(fn ($record) => $page->instance()->getTableRecordKey($record))->all())->toBe($keys->all());
    $this->get(tenantUrl('/app/reports/sales-item-summary'))->assertOk();
});

it('keeps catalog product groups distinct after saved names or SKU snapshots change', function (): void {
    $category = MainCategory::create(['name' => 'Shoes', 'sort_code' => 'SUMMARY']);
    $product = Product::create(['name' => 'Catalog shoes', 'sku' => 'SUMMARY-SHOES', 'main_category_id' => $category->id, 'base_unit_id' => UnitOfMeasure::first()->id]);
    itemSummarySale($this->branch, 'Original shoes', line: ['product_id' => $product->id, 'product_sku' => 'OLD']);
    itemSummarySale($this->branch, 'Renamed shoes', line: ['product_id' => $product->id, 'product_sku' => 'NEW']);
    itemSummarySale($this->branch, 'Renamed shoes', line: ['product_id' => $product->id, 'product_sku' => null]);
    $page = Livewire::test(SalesItemSummaryReport::class)->assertOk();
    $records = $page->instance()->filteredQuery()->get();
    expect($records)->toHaveCount(3)->and($records->pluck('id')->unique())->toHaveCount(3);
    $page->searchTable('Original shoes')->assertSee('Original shoes');
    expect($page->instance()->rows())->toHaveCount(1);
    expect($page->instance()->rows()[0]['category'])->toBe('Shoes');
});

it('filters invoice dates before aggregating products across multiple days', function (): void {
    $older = itemSummarySale($this->branch, 'Repeat product', 4);
    $older->forceFill(['created_at' => now()->subDay()])->save();
    itemSummarySale($this->branch, 'Repeat product', 2);
    $page = Livewire::test(SalesItemSummaryReport::class)->assertOk();
    expect($page->instance()->summary()['Total quantity'])->toBe('2');
    $page->filterTable('date', ['range' => 'yesterday']);
    expect($page->instance()->summary()['Total quantity'])->toBe('4');
    $page->filterTable('date', ['range' => 'custom', 'from' => now()->subDay()->toDateString(), 'to' => today()->toDateString()]);
    expect($page->instance()->summary())->toMatchArray(['Total quantity' => '6', 'Products' => '1']);
    expect($page->instance()->rows()[0]['net_total'])->toBe(600.0);
});

it('restricts aggregation and forged branch selections to authorized branches', function (): void {
    itemSummarySale($this->branch, 'Shared product');
    $other = testBranch();
    app(CurrentContext::class)->clearBranchCache();
    itemSummarySale($other, 'Shared product', 50);
    $admin = auth()->user();
    $user = userWithPermissions('reports_sales_item_summary.access', 'reports_sales_item_summary.export');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setAllBranches();
    $page = Livewire::test(SalesItemSummaryReport::class)->assertOk();
    expect($page->instance()->rows()[0]['total_quantity'])->toBe(1.0);
    $page->set('branchId', (string) $other->id);
    expect($page->instance()->rows()[0]['total_quantity'])->toBe(1.0);
    $this->actingAs($admin);
    app(CurrentContext::class)->clearBranchCache();
    $page = Livewire::test(SalesItemSummaryReport::class)->set('branchId', (string) $other->id);
    expect($page->instance()->rows()[0]['total_quantity'])->toBe(50.0);
    $page->set('branchId', 'all');
    expect($page->instance()->rows()[0]['total_quantity'])->toBe(51.0);
});

it('isolates tenant totals even when another tenant sold an identically named unlisted item', function (): void {
    $tenant = currentTestTenant();
    itemSummarySale($this->branch, 'Shared product');
    testTenant();
    $this->seed(LookupSeeder::class);
    $other = testBranch();
    itemSummarySale($other, 'Shared product', 999);
    itemSummarySale($other, 'Foreign product');
    app(CurrentContext::class)->setTenant($tenant);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setAllBranches();
    $page = Livewire::test(SalesItemSummaryReport::class)->assertOk()->assertDontSee('Foreign product');
    expect($page->instance()->rows())->toHaveCount(1);
    expect($page->instance()->rows()[0]['total_quantity'])->toBe(1.0);
});

it('enforces report and export permissions and exports the filtered unlisted rows', function (): void {
    itemSummarySale($this->branch, 'Exported product');
    $page = Livewire::test(SalesItemSummaryReport::class)->assertOk();
    $page->call('exportCsv')->assertFileDownloaded('sales-item-summary-report.csv')->call('exportPdf')->assertFileDownloaded();
    $user = userWithPermissions('reports_sales_item_summary.access');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    $page = Livewire::test(SalesItemSummaryReport::class)->assertOk();
    expect($page->instance()->canExport())->toBeFalse();
    expect(fn () => $page->instance()->exportCsv())->toThrow(HttpException::class);
    $this->actingAs(userWithPermissions('reports_sales.access'));
    $this->get(tenantUrl('/app/reports/sales-item-summary'))->assertForbidden();
});

it('handles empty periods and excludes cancelled and deleted source invoices', function (): void {
    itemSummarySale($this->branch, 'Deleted product')->delete();
    itemSummarySale($this->branch, 'Cancelled product')->update(['order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CANCELLED)]);
    $page = Livewire::test(SalesItemSummaryReport::class)->assertOk();
    expect($page->instance()->rows())->toBe([])->and($page->instance()->summary()['Products'])->toBe('0');
    $page->call('exportCsv')->assertFileDownloaded('sales-item-summary-report.csv');
});
