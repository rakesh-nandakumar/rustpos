<?php

use App\Filament\Central\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Pages\Reports\GrossProfitReport;
use App\Filament\Pages\Reports\SalesAccumulationReport;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Support\ReportDateRange;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductBundle;
use App\Models\Catalog\ProductUnit;
use App\Models\Finance\Expense;
use App\Models\Finance\ExpenseCategory;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\CashMovementReason;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\ReturnReason;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\Purchasing\SupplierPayment;
use App\Models\Sales\CashMovement;
use App\Models\Sales\SalesOrder;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\GrossProfitService;
use App\Services\InvoiceService;
use App\Services\MenuRenderer;
use App\Services\OpeningStockService;
use App\Services\PaymentService;
use App\Services\ReturnService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\View;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
});

function gpProduct(bool $tracked = true, array $extra = []): Product
{
    $category = MainCategory::firstOrCreate(['sort_code' => 'GP'], ['name' => 'GP', 'is_active' => true]);

    return Product::create(array_merge([
        'name' => 'Profit item '.uniqid(), 'sku' => uniqid('GP'), 'main_category_id' => $category->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => $tracked,
    ], $extra));
}

function gpReceive($branch, Product $product, float $quantity, ?float $cost, array $extra = []): StockBatch
{
    return app(CurrentContext::class)->runForBranch($branch->id, function () use ($branch, $product, $quantity, $cost, $extra): StockBatch {
        $grn = app(GrnService::class)->create(['branch_id' => $branch->id], [array_merge([
            'product_id' => $product->id, 'quantity' => $quantity, 'unit_cost' => $cost, 'sale_price' => 100,
        ], $extra)]);
        app(GrnService::class)->confirm($grn, auth()->id());

        return StockBatch::findOrFail($grn->fresh('items')->items->first()->stock_batch_id);
    });
}

function gpSell($branch, Product $product, float $quantity = 1, array $line = [], array $header = [])
{
    return app(CurrentContext::class)->runForBranch($branch->id, fn () => app(InvoiceService::class)->create(array_merge(['branch_id' => $branch->id, 'channel' => 'sales'], $header), [array_merge([
        'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => $quantity, 'unit_price' => 100,
    ], $line)])->fresh('items'));
}

function gpReturn($branch, $invoice, float $quantity = 1, bool $restock = true, array $extra = [])
{
    $item = $invoice->items->first();

    return app(ReturnService::class)->create(['branch_id' => $branch->id, 'refund_method' => 'cash'], [array_merge([
        'invoice_id' => $invoice->id, 'invoice_item_id' => $item->id, 'product_id' => $item->product_id,
        'quantity' => $quantity, 'unit_price' => 100, 'is_add_back_to_stock' => $restock,
        'reason_note' => $restock ? null : 'Goods not received back.',
    ], $extra)])->fresh('items');
}

it('renders the gross profit report with no sales or returns', function (): void {
    $this->get(tenantUrl('/app/reports/gross-profit'))
        ->assertOk()
        ->assertSee('No sales or returns in this period.');
});

it('renders the empty trend after filtering out all sales', function (): void {
    $product = gpProduct();
    gpReceive($this->branch, $product, 2, 20);
    gpSell($this->branch, $product);
    $yesterday = now()->subDay()->toDateString();

    Livewire::test(GrossProfitReport::class)
        ->filterTable('date', ['range' => 'custom', 'from' => $yesterday, 'to' => $yesterday])
        ->assertOk()
        ->assertSee('No sales or returns in this period.');
});

it('snapshots exact batch costs across multiple lots and keeps them after repricing', function (): void {
    $product = gpProduct();
    $first = gpReceive($this->branch, $product, 1, 20);
    $second = gpReceive($this->branch, $product, 2, 50);
    $invoice = gpSell($this->branch, $product, 3);
    expect($invoice->items)->toHaveCount(2);
    expect((float) $invoice->items->sum('cogs_total'))->toBe(120.0);
    $first->update(['batch_cost' => 99]);
    $second->update(['batch_cost' => 99]);
    $total = app(GrossProfitService::class)->report()['totals'];
    expect($total['net_sales'])->toBe(300.0)->and($total['cogs'])->toBe(120.0)->and($total['gross_profit'])->toBe(180.0);
});

it('uses rolling weighted average costs for non-batch inventory and returned original costs', function (): void {
    $product = gpProduct(false);
    gpReceive($this->branch, $product, 10, 20);
    $lot = gpReceive($this->branch, $product, 10, 40);
    expect((float) $lot->batch_cost)->toBe(30.0);
    $invoice = gpSell($this->branch, $product, 2);
    expect((float) $invoice->items->sum('cogs_total'))->toBe(60.0);
    gpReceive($this->branch, $product, 2, 50);
    expect((float) $lot->fresh()->batch_cost)->toBe(32.0);
    gpReturn($this->branch, $invoice, 1);
    expect((float) $lot->fresh()->batch_cost)->toEqualWithDelta((20 * 32 + 30) / 21, 0.000001);
    expect(app(GrossProfitService::class)->report()['totals']['cogs'])->toBe(30.0);
});

it('normalizes receipt and sale units to base quantities', function (): void {
    $product = gpProduct();
    $box = UnitOfMeasure::create(['code' => 'GPBOX', 'name' => 'Box', 'is_fractional' => false]);
    ProductUnit::create(['product_id' => $product->id, 'unit_id' => $box->id, 'conversion_factor' => 12]);
    $lot = gpReceive($this->branch, $product, 2, 120, ['unit_id' => $box->id]);
    expect((float) $lot->batch_cost)->toBe(10.0);
    $invoice = gpSell($this->branch, $product, 1, ['unit_id' => $box->id]);
    expect((float) $invoice->items->first()->cogs_total)->toBe(120.0);
    gpReturn($this->branch, $invoice);
    expect((float) $lot->fresh()->available_quantity)->toBe(24.0);
    expect(app(GrossProfitService::class)->report()['totals']['cogs'])->toBe(0.0);
});

it('allocates all discounts once excluding VAT and includes free-item costs', function (): void {
    setTenantSettings(['invoice_vat_enabled' => true]);
    $product = gpProduct();
    gpReceive($this->branch, $product, 10, 20);
    $invoice = app(InvoiceService::class)->create(['branch_id' => $this->branch->id, 'channel' => 'sales', 'discount' => 30], [
        ['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100, 'discount_type' => 'percentage', 'discount_value' => 10, 'vat_rate' => 10],
        ['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100, 'discount_type' => 'percentage', 'discount_value' => 100],
    ])->fresh('items');
    expect((float) $invoice->net_total)->toBe(168.0);
    expect((float) $invoice->items->sum('original_net_sales'))->toBe(150.0);
    $total = app(GrossProfitService::class)->report()['totals'];
    expect($total['net_sales'])->toBe(150.0)->and($total['cogs'])->toBe(60.0)->and($total['gross_profit'])->toBe(90.0);
});

it('separates assumed costs without writing assumed values to inventory', function (): void {
    $product = gpProduct();
    $lot = gpReceive($this->branch, $product, 4, null);
    $invoice = gpSell($this->branch, $product, 2, [], ['discount' => 20]);
    $total = app(GrossProfitService::class)->report()['totals'];
    expect($total['verified_cogs'])->toBe(0.0)->and($total['assumed_cogs'])->toBe(180.0)
        ->and($total['gross_profit'])->toBe(0.0)->and($total['estimated'])->toBeTrue();
    expect($lot->fresh()->batch_cost)->toBeNull()->and($invoice->items->first()->cogs_total)->toBeNull();
    gpReturn($this->branch, $invoice, 1, false);
    $total = app(GrossProfitService::class)->report()['totals'];
    expect($total['net_sales'])->toBe(90.0)->and($total['assumed_cogs'])->toBe(180.0)->and($total['gross_profit'])->toBe(-90.0);
});

it('reverses original discounted revenue and only saleable COGS', function (): void {
    $product = gpProduct();
    gpReceive($this->branch, $product, 8, 20);
    $invoice = gpSell($this->branch, $product, 3, [], ['discount' => 30]);
    gpReturn($this->branch, $invoice, 1);
    $reason = ReturnReason::where('triggers_damage', true)->firstOrFail();
    gpReturn($this->branch, $invoice, 1, true, ['return_reason_code' => $reason->code]);
    $total = app(GrossProfitService::class)->report()['totals'];
    expect($total['net_sales'])->toBe(90.0)->and($total['verified_cogs'])->toBe(40.0)->and($total['gross_profit'])->toBe(50.0);
    gpReturn($this->branch, $invoice, 1, false);
    expect(app(GrossProfitService::class)->report()['totals']['gross_profit'])->toBe(-40.0);
    expect(fn () => gpReturn($this->branch, $invoice))->toThrow(RuntimeException::class);
});

it('rejects duplicate quantities and invalid return references atomically', function (): void {
    $product = gpProduct();
    gpReceive($this->branch, $product, 5, 20);
    $invoice = gpSell($this->branch, $product);
    $line = ['invoice_id' => $invoice->id, 'invoice_item_id' => $invoice->items->first()->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 100];
    expect(fn () => app(ReturnService::class)->create(['branch_id' => $this->branch->id, 'refund_method' => 'cash'], [$line, $line]))->toThrow(RuntimeException::class);
    expect($invoice->items->first()->quantity)->toBe('1.0000');
    expect(fn () => gpReturn($this->branch, $invoice, 1, true, ['invoice_item_id' => 999999]))->toThrow(RuntimeException::class);
    expect(fn () => gpReturn($this->branch, $invoice, -1))->toThrow(RuntimeException::class);
});

it('requires costs on new confirmations, accepts zero, and allows historical unknown-cost sales', function (): void {
    $product = gpProduct();
    gpReceive($this->branch, $product, 4, null);
    setTenantSettings(['cost_tracking_mode' => 'required']);
    gpSell($this->branch, $product);
    expect(fn () => gpReceive($this->branch, $product, 1, null))->toThrow(ValidationException::class);
    $lot = gpReceive($this->branch, $product, 1, 0);
    $invoice = gpSell($this->branch, $product, 1, ['batch_id' => $lot->id]);
    expect((float) $invoice->items->first()->cogs_total)->toBe(0.0);
});

it('preserves existing costs while disabled and permits ordinary stock and sales', function (): void {
    $product = gpProduct(false);
    $lot = gpReceive($this->branch, $product, 3, 20);
    $draft = app(GrnService::class)->create(['branch_id' => $this->branch->id], [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 35, 'sale_price' => 100]]);
    $old = $draft->items->first();
    setTenantSettings(['cost_tracking_mode' => 'disabled']);
    expect(TextInput::make('unit_cost')->isHidden())->toBeTrue();
    $lot->update(['batch_cost' => 80]);
    expect((float) $lot->fresh()->batch_cost)->toBe(20.0);
    app(GrnService::class)->updateDraft($draft, [], [['source_item_id' => $old->id, 'product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 80, 'sale_price' => 100]]);
    expect((float) $draft->fresh('items')->items->first()->unit_cost)->toBe(35.0);
    gpReceive($this->branch, $product, 2, 99);
    gpSell($this->branch, $product);
    expect(GrossProfitReport::canAccess())->toBeFalse();
    expect(fn () => app(GrossProfitService::class)->report())->toThrow(HttpException::class);
});

it('saves the cost policy through Master Control', function (): void {
    $tenant = currentTestTenant();
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
    Livewire::test(EditTenant::class, ['record' => $tenant->id])
        ->fillForm(['name' => $tenant->name, 'slug' => $tenant->slug,
            'settings' => ['inventory' => ['tracking_mode' => 'none', 'cost_tracking_mode' => 'required']]])
        ->call('save')->assertHasNoFormErrors();
    expect($tenant->refresh()->settingsRow->cost_tracking_mode)->toBe('required');
});

it('enforces required opening-stock costs and permits verified zero', function (): void {
    $product = gpProduct(false);
    setTenantSettings(['cost_tracking_mode' => 'required']);
    $data = ['branch_id' => $this->branch->id, 'items' => [['quantity' => 2, 'sale_price' => 100]]];
    expect(fn () => app(OpeningStockService::class)->create($product, $data, auth()->id()))
        ->toThrow(ValidationException::class);
    $data['items'][0]['unit_cost'] = 0;
    app(OpeningStockService::class)->create($product, $data, auth()->id());
    expect((float) gpSell($this->branch, $product)->items->first()->cogs_total)->toBe(0.0);
});

it('captures serial and bundle component costs', function (): void {
    $serialProduct = gpProduct(true, ['is_serial_tracked' => true]);
    gpReceive($this->branch, $serialProduct, 2, 30, ['serial_numbers' => ['GP-S1', 'GP-S2']]);
    $serials = ProductSerial::where('product_id', $serialProduct->id)->pluck('id')->all();
    $invoice = gpSell($this->branch, $serialProduct, 2, ['serial_ids' => $serials]);
    expect($invoice->items)->toHaveCount(2)->and((float) $invoice->items->sum('cogs_total'))->toBe(60.0);
    $product = gpProduct();
    gpReceive($this->branch, $product, 4, 20);
    $bundle = ProductBundle::create(['name' => 'GP Bundle', 'sku' => 'GP-B', 'sale_price' => 50, 'is_active' => true]);
    $bundle->items()->create(['product_id' => $product->id, 'quantity' => 2, 'unit_id' => $product->base_unit_id]);
    $invoice = app(InvoiceService::class)->create(['branch_id' => $this->branch->id, 'channel' => 'sales'], [['product_bundle_id' => $bundle->id, 'quantity' => 1, 'product_name' => 'GP Bundle', 'unit_price' => 50]])->fresh('items');
    expect((float) $invoice->items->sum('cogs_total'))->toBe(40.0);
});

it('uses invoice and return creation dates and excludes cancelled or deleted sales', function (): void {
    $product = gpProduct();
    gpReceive($this->branch, $product, 10, 20);
    $yesterday = gpSell($this->branch, $product);
    // created_at is guarded on fill; set explicitly as existing backdate paths do.
    $yesterday->created_at = now()->subDay();
    $yesterday->save();
    gpReturn($this->branch, $yesterday);
    $today = gpSell($this->branch, $product);
    expect(app(GrossProfitService::class)->report()['totals']['net_sales'])->toBe(0.0);
    expect(app(GrossProfitService::class)->report(['range' => 'yesterday'])['totals']['net_sales'])->toBe(100.0);
    $today->update(['order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CANCELLED)]);
    expect(app(GrossProfitService::class)->report()['totals']['net_sales'])->toBe(-100.0);
    $yesterday->delete();
    expect(app(GrossProfitService::class)->report()['totals']['net_sales'])->toBe(0.0);
});

it('renders the report and exports with existing sales permissions and scopes all branches', function (): void {
    $product = gpProduct();
    gpReceive($this->branch, $product, 4, 20);
    gpSell($this->branch, $product);
    $other = testBranch();
    gpReceive($other, $product, 4, 70);
    gpSell($other, $product);
    $user = userWithPermissions('reports_gross_profit.access', 'reports_gross_profit.export');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setAllBranches();
    $page = Livewire::test(GrossProfitReport::class)->assertOk();
    expect($page->instance()->data()['totals']['net_sales'])->toBe(100.0);
    expect($page->instance()->rows())->toHaveCount(1);
    $page->call('exportCsv')->assertFileDownloaded('gross-profit.csv');
    $page->call('exportPdf')->assertFileDownloaded();
    expect(fn () => app(GrossProfitService::class)->report([], $other->id))->toThrow(HttpException::class);
    $this->get(tenantUrl('/app/reports/gross-profit'))->assertOk();
});

it('deduplicates retried return requests and rejects a changed payload under the same key', function (): void {
    $product = gpProduct();
    gpReceive($this->branch, $product, 8, 20);
    $invoice = gpSell($this->branch, $product, 4);
    $header = ['branch_id' => $this->branch->id, 'refund_method' => 'cash', 'request_key' => 'gp-retry'];
    $lines = [['invoice_id' => $invoice->id, 'invoice_item_id' => $invoice->items->first()->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 100]];
    $first = app(ReturnService::class)->create($header, $lines);
    $retry = app(ReturnService::class)->create($header, $lines);
    expect($retry->id)->toBe($first->id);
    expect(app(GrossProfitService::class)->report()['totals']['net_sales'])->toBe(300.0);
    $lines[0]['quantity'] = 2;
    expect(fn () => app(ReturnService::class)->create($header, $lines))->toThrow(RuntimeException::class);
});

it('keeps historical costs provisional even when the lot now has a purchase price', function (): void {
    $product = gpProduct();
    $lot = gpReceive($this->branch, $product, 6, 20);
    $invoice = gpSell($this->branch, $product, 2);
    $invoice->items->first()->update(['cogs_total' => null, 'original_net_sales' => null]);
    $lot->update(['batch_cost' => 999]);
    $totals = app(GrossProfitService::class)->report()['totals'];
    expect($totals['estimated'])->toBeTrue()->and($totals['assumed_cogs'])->toBe(200.0)->and($totals['verified_cogs'])->toBe(0.0);
    $return = gpReturn($this->branch, $invoice);
    $totals = app(GrossProfitService::class)->report()['totals'];
    expect($totals['assumed_cogs'])->toBe(100.0);
    app(ReturnService::class)->delete($return);
    expect(app(GrossProfitService::class)->report()['totals']['assumed_cogs'])->toBe(200.0);
});

it('reflects saved invoice discounts immediately and preserves COGS through invoice edits', function (): void {
    $product = gpProduct();
    $lot = gpReceive($this->branch, $product, 6, 20);
    $invoice = gpSell($this->branch, $product, 2);
    $lot->update(['batch_cost' => 95]);
    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->fillForm(['discount' => 30])->call('save')->assertHasNoFormErrors();
    $totals = app(GrossProfitService::class)->report()['totals'];
    expect($totals['net_sales'])->toBe(170.0)->and($totals['cogs'])->toBe(40.0)->and($totals['gross_profit'])->toBe(130.0);
    gpReturn($this->branch, $invoice);
    expect(app(GrossProfitService::class)->report()['totals']['net_sales'])->toBe(85.0);
    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->fillForm(['discount' => 40])->call('save')->assertHasNoFormErrors();
    expect(app(GrossProfitService::class)->report()['totals']['net_sales'])->toBe(80.0);
});

it('retains cost snapshots when a sales-order invoice is resynced', function (): void {
    $product = gpProduct();
    $lot = gpReceive($this->branch, $product, 8, 20);
    $invoice = gpSell($this->branch, $product, 2);
    $lot->update(['batch_cost' => 95]);
    $order = SalesOrder::create([
        'order_number' => 'GP-ORDER', 'branch_id' => $this->branch->id, 'order_date' => today(),
        'discount' => 30, 'vat_total' => 0,
        'status_id' => Status::idOf(Status::CTX_SALES_ORDER, Status::SO_DRAFT),
        'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::UNPAID),
    ]);
    $order->items()->create([
        'product_id' => $product->id, 'unit_id' => $product->base_unit_id, 'stock_batch_id' => $lot->id,
        'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100,
        'gross_total' => 200, 'line_total' => 200, 'vat_amount' => 0, 'discount_amount' => 0,
    ]);
    app(InvoiceService::class)->resyncFromSalesOrder($invoice, $order);
    expect(app(GrossProfitService::class)->report()['totals']['cogs'])->toBe(40.0);
    $invoice->refresh()->load('items');
    $originalId = $invoice->items->first()->id;
    gpReturn($this->branch, $invoice);
    $order->update(['discount' => 40]);
    app(InvoiceService::class)->resyncFromSalesOrder($invoice, $order);
    expect($invoice->fresh('items')->items->first()->id)->toBe($originalId);
    expect(app(GrossProfitService::class)->report()['totals']['net_sales'])->toBe(80.0);
});

it('applies product category and custom-date filters and denies report access without a sales grant', function (): void {
    $product = gpProduct();
    gpReceive($this->branch, $product, 4, 20);
    gpSell($this->branch, $product);
    $service = app(GrossProfitService::class);
    expect($service->report(['range' => 'custom', 'from' => today()->toDateString(), 'to' => today()->toDateString()], null, $product->id, $product->main_category_id)['totals']['net_sales'])->toBe(100.0);
    expect($service->report([], null, 999999)['products'])->toBe([]);
    expect($service->report([], null, null, 999999)['products'])->toBe([]);
    $this->actingAs(userWithPermissions('isms_invoices.access'));
    app(CurrentContext::class)->clearBranchCache();
    $this->get(tenantUrl('/app/reports/gross-profit'))->assertForbidden();
    expect(fn () => $service->report())->toThrow(HttpException::class);
});

it('isolates tenant sales and protects the separate export grant', function (): void {
    $tenant = currentTestTenant();
    $product = gpProduct();
    gpReceive($this->branch, $product, 4, 20);
    gpSell($this->branch, $product);
    testTenant();
    $this->seed(LookupSeeder::class);
    $otherBranch = testBranch();
    $otherProduct = gpProduct();
    gpReceive($otherBranch, $otherProduct, 4, 10);
    gpSell($otherBranch, $otherProduct, 2);
    app(CurrentContext::class)->setTenant($tenant);
    app(CurrentContext::class)->setBranch($this->branch->id);
    expect(app(GrossProfitService::class)->report()['totals']['net_sales'])->toBe(100.0);
    $user = userWithPermissions('reports_gross_profit.access');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    $page = Livewire::test(GrossProfitReport::class)->instance();
    expect($page->canExport())->toBeFalse();
    expect(fn () => $page->exportCsv())->toThrow(HttpException::class);
});

it('accumulates daily sales and returns with separate product variants and quantities', function (): void {
    $green = gpProduct(true, ['name' => 'PD21', 'barcode' => 'GREEN21']);
    $red = gpProduct(true, ['name' => 'PD21', 'barcode' => 'RED25']);
    $green->attributes()->createMany([['key' => 'Color', 'value' => 'Green'], ['key' => 'Size', 'value' => '21']]);
    $red->attributes()->createMany([['key' => 'Color', 'value' => 'Red'], ['key' => 'Size', 'value' => '25']]);
    gpReceive($this->branch, $green, 5, 20, ['unit_id' => $green->base_unit_id]);
    gpReceive($this->branch, $red, 5, 30, ['unit_id' => $red->base_unit_id]);
    $old = gpSell($this->branch, $green, 2, [], ['discount' => 20]);
    $old->created_at = now()->subDay();
    $old->save();
    gpReturn($this->branch, $old);
    gpSell($this->branch, $red, 2);

    $report = app(GrossProfitService::class)->salesAccumulation(['range' => 'custom', 'from' => now()->subDay()->toDateString(), 'to' => today()->toDateString()]);
    $gross = app(GrossProfitService::class)->report(['range' => 'custom', 'from' => now()->subDay()->toDateString(), 'to' => today()->toDateString()]);
    $today = $report['accumulation_days'][today()->toDateString()];
    $yesterday = $report['accumulation_days'][now()->subDay()->toDateString()];
    expect($today)->toMatchArray(['net_sales' => 110.0, 'cogs' => 40.0, 'gross_profit' => 70.0, 'invoice_count' => 1, 'pieces_sold' => 2.0, 'estimated' => false])
        ->and($yesterday)->toMatchArray(['net_sales' => 180.0, 'cogs' => 40.0, 'gross_profit' => 140.0, 'invoice_count' => 1, 'pieces_sold' => 2.0])
        ->and($today['products'])->toHaveCount(2)
        ->and(collect($today['products'])->firstWhere('barcode', 'GREEN21'))->toMatchArray(['sold' => 0.0, 'returned' => 1.0, 'attributes' => 'Color: Green, Size: 21'])
        ->and(collect($today['products'])->firstWhere('barcode', 'RED25'))->toMatchArray(['sold' => 2.0, 'returned' => 0.0])
        ->and($report['totals'])->toBe($gross['totals']);

    $page = Livewire::test(SalesAccumulationReport::class)
        ->filterTable('date', ['range' => 'daily'])
        ->assertOk()->assertSee('PD21')->assertSee('RED25')->assertSee('Color: Green')
        ->assertSee('text-green-600')
        ->assertSeeInOrder(['Invoices', 'Pieces Sold'])
        ->assertSeeInOrder([
            'View 2 product lines for '.today()->toDateString(),
            'View 1 product line for '.now()->subDay()->toDateString(),
        ]);
    expect($page->html())->not->toContain('>Result</th>');
    expect($page->instance()->rows())->toHaveCount(2)
        ->and($page->instance()->rows()[0]['products'])->toContain('RED25', 'GREEN21')
        ->and($page->instance()->rows()[0]['pieces_sold'])->toBe(2.0);
    $page->call('exportCsv')->assertFileDownloaded('day-book.csv');
    $page->call('exportJson')->assertFileDownloaded();
    $page->call('exportPdf')->assertFileDownloaded();
    $page->call('printReceipt')->assertDispatched('report-print-receipt');

    $yearly = Livewire::test(SalesAccumulationReport::class)->filterTable('date', ['range' => 'yearly']);
    $rows = $yearly->instance()->rows();
    $yearsSeen = collect([today(), now()->subDay()])->map->format('Y')->unique()->count();
    expect($rows)->toHaveCount($yearsSeen)
        ->and(array_sum(array_column($rows, 'net_sales')))->toBe(290.0)
        ->and(array_sum(array_column($rows, 'invoice_count')))->toBe(2);
    $monthly = Livewire::test(SalesAccumulationReport::class)->filterTable('date', ['range' => 'monthly']);
    expect(array_column($monthly->instance()->rows(), 'date'))->toContain(today()->format('Y-m'));
    $weekly = Livewire::test(SalesAccumulationReport::class)->filterTable('date', ['range' => 'weekly']);
    expect(array_column($weekly->instance()->rows(), 'date'))->toContain(today()->startOfWeek()->toDateString().' to '.today()->endOfWeek()->toDateString());
    $this->get(tenantUrl('/app/reports/sales-accumulation'))->assertOk();
});

it('includes recorded expenses, cleared supplier payments and manual till cash-outs without changing gross profit', function (): void {
    $today = today()->toDateString();
    $yesterday = today()->subDay()->toDateString();
    $product = gpProduct();
    gpReceive($this->branch, $product, 2, 20);
    gpSell($this->branch, $product);

    $category = ExpenseCategory::create(['name' => 'Utilities', 'classification' => 'operating', 'is_active' => true]);
    Expense::create([
        'branch_id' => $this->branch->id, 'category_id' => $category->id, 'amount' => 10,
        'expense_date' => $today, 'payment_status' => 'unpaid', 'description' => 'Electricity bill',
        'reference' => 'EXP-TODAY', 'is_template' => false,
    ]);
    Expense::create([
        'branch_id' => $this->branch->id, 'category_id' => $category->id, 'amount' => 100,
        'expense_date' => $yesterday, 'payment_status' => 'paid', 'description' => 'Internet bill',
        'reference' => 'EXP-YESTERDAY', 'is_template' => false,
    ]);
    Expense::create([
        'branch_id' => $this->branch->id, 'category_id' => $category->id, 'amount' => 500,
        'expense_date' => $today, 'payment_status' => 'unpaid', 'is_template' => true, 'recurrence' => 'monthly',
    ]);

    $supplier = Supplier::create([
        'name' => 'Day Book Supplier',
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
    $paymentMethodId = PaymentMethod::firstOrFail()->id;
    SupplierPayment::create([
        'branch_id' => $this->branch->id, 'supplier_id' => $supplier->id, 'payment_method_id' => $paymentMethodId,
        'payment_number' => 'SP-DAYBOOK-PAID', 'amount' => 15, 'payment_date' => $today,
        'settled_date' => $today, 'status' => 'paid', 'invoice_reference' => 'INV-DB-1',
    ]);
    SupplierPayment::create([
        'branch_id' => $this->branch->id, 'supplier_id' => $supplier->id, 'payment_method_id' => $paymentMethodId,
        'payment_number' => 'SP-DAYBOOK-UNCLEARED', 'amount' => 700, 'payment_date' => $today,
        'settled_date' => null, 'status' => 'pending',
    ]);
    SupplierPayment::create([
        'branch_id' => $this->branch->id, 'supplier_id' => $supplier->id, 'payment_method_id' => $paymentMethodId,
        'payment_number' => 'SP-DAYBOOK-NO-DATE', 'amount' => 800, 'payment_date' => $today,
        'settled_date' => null, 'status' => 'paid',
    ]);

    $session = openTestTill($this->branch);
    $reason = CashMovementReason::findByCode(CashMovementReason::PETTY_CASH);
    expect($reason)->not->toBeNull();
    CashMovement::create([
        'pos_session_id' => $session->id, 'type' => CashMovement::OUT, 'source' => CashMovement::SOURCE_MANUAL,
        'amount' => 20, 'reason_id' => $reason->id, 'note' => 'Office supplies', 'created_at' => now(),
    ]);
    CashMovement::create([
        'pos_session_id' => $session->id, 'type' => CashMovement::CASH_REFUND, 'source' => CashMovement::SOURCE_REFUND,
        'amount' => 900, 'created_at' => now(),
    ]);

    $otherBranch = testBranch();
    Expense::create([
        'branch_id' => $otherBranch->id, 'category_id' => $category->id, 'amount' => 900,
        'expense_date' => $today, 'payment_status' => 'paid', 'is_template' => false,
    ]);
    SupplierPayment::create([
        'branch_id' => $otherBranch->id, 'supplier_id' => $supplier->id, 'payment_method_id' => $paymentMethodId,
        'payment_number' => 'SP-DAYBOOK-OTHER', 'amount' => 950, 'payment_date' => $today,
        'settled_date' => $today, 'status' => 'paid',
    ]);
    $otherSession = openTestTill($otherBranch);
    CashMovement::create([
        'pos_session_id' => $otherSession->id, 'type' => CashMovement::OUT, 'source' => CashMovement::SOURCE_MANUAL,
        'amount' => 975, 'reason_id' => $reason->id, 'note' => 'Other branch', 'created_at' => now(),
    ]);

    $grossProfit = app(GrossProfitService::class)->report()['totals'];
    $user = userWithPermissions('reports_sales_accumulation.access', 'reports_sales_accumulation.export');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setAllBranches();

    $report = app(GrossProfitService::class)->salesAccumulation(['range' => ReportDateRange::ALL]);
    $todayData = $report['accumulation_days'][$today];
    $yesterdayData = $report['accumulation_days'][$yesterday];
    expect($report['totals'])->toBe($grossProfit)
        ->and($todayData)->toMatchArray(['net_sales' => 100.0, 'cogs' => 20.0, 'gross_profit' => 80.0, 'expense_total' => 45.0])
        ->and($todayData['expenses'])->toHaveCount(3)
        ->and($yesterdayData)->toMatchArray(['invoice_count' => 0, 'net_sales' => 0.0, 'gross_profit' => 0.0, 'expense_total' => 100.0])
        ->and($yesterdayData['expenses'])->toHaveCount(1)
        ->and(collect($todayData['expenses'])->pluck('source')->all())->toContain('Expense', 'Supplier payment', 'Till cash-out')
        ->and(collect($todayData['expenses'])->pluck('reference')->all())->not->toContain('SP-DAYBOOK-UNCLEARED', 'SP-DAYBOOK-NO-DATE');

    $page = Livewire::test(SalesAccumulationReport::class)
        ->filterTable('date', ['range' => 'daily'])
        ->assertOk()
        ->assertSee('Recorded Expenses / Cash-outs')
        ->assertSee('Electricity bill')
        ->assertSee('Day Book Supplier')
        ->assertSee('Office supplies')
        ->assertSee('may be counted more than once');
    expect($page->instance()->summary()['Recorded Expenses / Cash-outs'])->toBe('Rs. 145.00')
        ->and(array_sum(array_column($page->instance()->rows(), 'expense_total')))->toBe(145.0);
    $page->call('exportPdf')->assertFileDownloaded();
    $monthlyPage = Livewire::test(SalesAccumulationReport::class)
        ->filterTable('date', ['range' => 'monthly'])
        ->assertOk()
        ->assertSee('Date')
        ->assertSee($today)
        ->assertSee($yesterday);
    expect($monthlyPage->html())->not->toContain('data-sales-variants');
    $monthlyRows = $monthlyPage->instance()->rows();
    expect(array_sum(array_column($monthlyRows, 'expense_total')))->toBe(145.0)
        ->and(array_sum(array_column($monthlyRows, 'pieces_sold')))->toBe(1.0)
        ->and(implode('; ', array_column($monthlyRows, 'expenses')))->toContain($today, $yesterday);

    $yesterdayOnly = app(GrossProfitService::class)->salesAccumulation([
        'range' => 'custom', 'from' => $yesterday, 'to' => $yesterday,
    ]);
    expect(array_keys($yesterdayOnly['accumulation_days']))->toBe([$yesterday])
        ->and($yesterdayOnly['accumulation_days'][$yesterday]['expense_total'])->toBe(100.0);

    $customDay = Livewire::test(SalesAccumulationReport::class)
        ->filterTable('date', ['range' => 'custom', 'custom_date' => $yesterday])
        ->assertOk();
    expect(array_keys($customDay->instance()->data()['accumulation_days']))->toBe([$yesterday])
        ->and($customDay->instance()->dateRangeDescription())->toBe('Custom date: '.$yesterday);
});

it('summarizes approved invoice payments by sale period without counting voided or pending payments', function (): void {
    $product = gpProduct();
    gpReceive($this->branch, $product, 10, 20);
    $old = gpSell($this->branch, $product);
    $old->created_at = now()->subDay();
    $old->save();
    $current = gpSell($this->branch, $product);
    $pending = gpSell($this->branch, $product);
    $payments = app(PaymentService::class);
    $payments->settleInvoice($old, [
        ['method' => PaymentMethod::CASH, 'amount' => 40],
        ['method' => PaymentMethod::CARD, 'amount' => 30],
        ['method' => PaymentMethod::CASH, 'amount' => 10],
    ]);
    $voided = $payments->settleInvoice($current, [['method' => PaymentMethod::CARD, 'amount' => 20]]);
    $payments->voidInvoicePayment($current, $voided['claims'][0]);
    $payments->settleInvoice($current, [['method' => PaymentMethod::CASH, 'amount' => 50]]);
    $cheque = $payments->settleInvoice($pending, [[
        'method' => PaymentMethod::CHEQUE, 'amount' => 100, 'cheque_number' => 'TEST-1',
        'cheque_bank' => 'Test Bank', 'cheque_date' => today()->toDateString(),
    ]]);
    $cancelled = gpSell($this->branch, $product);
    $payments->settleInvoice($cancelled, [['method' => PaymentMethod::CARD, 'amount' => 100]]);
    $cancelled->update(['order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CANCELLED)]);

    $other = testBranch();
    gpReceive($other, $product, 2, 20);
    $otherInvoice = gpSell($other, $product);
    app(CurrentContext::class)->runForBranch($other->id, fn () => $payments->settleInvoice($otherInvoice, [['method' => PaymentMethod::CASH, 'amount' => 100]]));
    $user = userWithPermissions('reports_sales_accumulation.access', 'reports_sales_accumulation.export');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setAllBranches();

    $page = Livewire::test(SalesAccumulationReport::class)->filterTable('date', ['range' => 'daily'])->assertOk();
    $days = $page->instance()->data()['accumulation_days'];
    $today = today()->toDateString();
    $yesterday = now()->subDay()->toDateString();
    $cash = PaymentMethod::idOf(PaymentMethod::CASH);
    $card = PaymentMethod::idOf(PaymentMethod::CARD);
    expect($days[$yesterday]['payment_methods'][$cash])->toMatchArray(['sales' => 1, 'amount' => 50.0])
        ->and($days[$yesterday]['payment_methods'][$card])->toMatchArray(['sales' => 1, 'amount' => 30.0])
        ->and($days[$yesterday]['outstanding'])->toBe(20.0)
        ->and($days[$today]['payment_methods'][$cash])->toMatchArray(['sales' => 1, 'amount' => 50.0])
        ->and($days[$today]['payment_methods'])->toHaveCount(1)
        ->and($days[$today]['outstanding'])->toBe(150.0);
    $page->assertSee('Payments:')->assertSee('Total paid: Rs. 50.00')->assertSee('Outstanding: Rs. 150.00');
    $rows = $page->instance()->rows();
    expect($rows[0]['payment_methods'])->toContain('Cash: 1 sales', 'Rs. 50.00')
        ->and($rows[0]['payment_total'])->toBe(50.0)
        ->and($rows[0]['outstanding'])->toBe(150.0);

    $sections = null;
    View::composer('filament.exports.report-pdf', function ($view) use (&$sections): void {
        $sections = $view->getData()['sections'];
    });
    $page->call('exportPdf')->assertFileDownloaded();
    $paymentSection = collect($sections)->firstWhere('title', 'Payment Methods');
    expect($paymentSection['rows'])->toHaveCount(5)
        ->and($paymentSection['rows'])->toContain(['period' => $yesterday, 'method' => 'Card', 'sales' => 1, 'amount' => 'Rs. 30.00']);

    $yearly = Livewire::test(SalesAccumulationReport::class)->filterTable('date', ['range' => 'yearly']);
    expect(array_sum(array_map(fn ($day) => $day['payment_methods'][$cash]['sales'] ?? 0, $yearly->instance()->data()['accumulation_days'])))->toBe(2)
        ->and(array_sum(array_column($yearly->instance()->data()['accumulation_days'], 'outstanding')))->toBe(170.0);
    $monthly = Livewire::test(SalesAccumulationReport::class)->filterTable('date', ['range' => 'monthly']);
    expect(array_sum(array_map(fn ($day) => $day['payment_methods'][$cash]['amount'] ?? 0, $monthly->instance()->data()['accumulation_days'])))->toBe(100.0);
    $page->filterTable('date', ['range' => 'custom', 'custom_date' => $yesterday]);
    expect(array_keys($page->instance()->data()['accumulation_days']))->toBe([$yesterday]);

    $payments->approveTransaction($cheque['transactions'][0]);
    $refreshed = Livewire::test(SalesAccumulationReport::class)->filterTable('date', ['range' => 'daily']);
    $todayData = $refreshed->instance()->data()['accumulation_days'][$today];
    expect($todayData['payment_methods'][PaymentMethod::idOf(PaymentMethod::CHEQUE)])->toMatchArray(['sales' => 1, 'amount' => 100.0])
        ->and($todayData['outstanding'])->toBe(50.0);
});

it('shows each sold variant and its quantity in the expandable day breakdown', function (): void {
    foreach ([
        ['GREEN21', 'Green', '21', 2],
        ['GREEN22', 'Green', '22', 1],
        ['RED21', 'Red', '21', 3],
        ['RED25', 'Red', '25', 4],
    ] as [$barcode, $color, $size, $quantity]) {
        $product = gpProduct(true, ['name' => 'PD21', 'barcode' => $barcode]);
        $product->attributes()->createMany([['key' => 'Color', 'value' => $color], ['key' => 'Size', 'value' => $size]]);
        gpReceive($this->branch, $product, 8, 20, ['unit_id' => $product->base_unit_id]);
        $invoice = gpSell($this->branch, $product, $quantity);
        if ($barcode === 'RED25') {
            gpReturn($this->branch, $invoice);
        }
    }

    $page = Livewire::test(SalesAccumulationReport::class)
        ->filterTable('date', ['range' => 'today'])
        ->assertOk();
    $document = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$page->html());
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($document);
    $details = $xpath->query('//details[.//tbody[@data-sales-variants]]');
    expect($details->length)->toBe(1)
        ->and($details->item(0)->hasAttribute('open'))->toBeFalse()
        ->and(trim($xpath->query('./summary', $details->item(0))->item(0)->textContent))->toBe('View 4 product lines for '.today()->toDateString())
        ->and($xpath->query('.//table', $details->item(0))->item(0)->getAttribute('aria-label'))->toBe('Products for '.today()->toDateString());
    $rows = $xpath->query('//details//tbody[@data-sales-variants]/tr');
    $variants = [];
    foreach ($rows as $row) {
        $cells = $row->getElementsByTagName('td');
        $variants[trim($cells->item(1)->textContent)] = [
            trim($cells->item(0)->textContent),
            trim($cells->item(2)->textContent),
            trim($cells->item(4)->textContent),
            trim($cells->item(5)->textContent),
        ];
    }
    expect($variants)->toBe([
        'GREEN21' => ['PD21', 'Color: Green, Size: 21', '2', '0'],
        'GREEN22' => ['PD21', 'Color: Green, Size: 22', '1', '0'],
        'RED21' => ['PD21', 'Color: Red, Size: 21', '3', '0'],
        'RED25' => ['PD21', 'Color: Red, Size: 25', '4', '1'],
    ]);
    expect($page->instance()->data()['totals'])->toMatchArray(['net_sales' => 900.0, 'cogs' => 180.0]);
});

it('marks missing costs and return-only days and excludes cancelled invoices', function (): void {
    $product = gpProduct();
    gpReceive($this->branch, $product, 6, null, ['unit_id' => $product->base_unit_id]);
    $invoice = gpSell($this->branch, $product, 2);
    $invoice->items->first()->update(['cogs_total' => null]);
    $invoice->created_at = now()->subDay();
    $invoice->save();
    gpReturn($this->branch, $invoice, 1, false);
    $cancelled = gpSell($this->branch, $product);
    $cancelled->update(['order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CANCELLED)]);
    $day = app(GrossProfitService::class)->salesAccumulation()['accumulation_days'][today()->toDateString()];
    expect($day)->toMatchArray(['net_sales' => -100.0, 'cogs' => 0.0, 'gross_profit' => -100.0, 'invoice_count' => 0, 'estimated' => true])
        ->and($day['products'][0])->toMatchArray(['sold' => 0.0, 'returned' => 1.0]);
    Livewire::test(SalesAccumulationReport::class)->filterTable('date', ['range' => 'today'])->assertSee('Estimated')->assertSee('text-red-600');
});

it('enforces sales accumulation permissions and accessible branches independently', function (): void {
    $product = gpProduct();
    gpReceive($this->branch, $product, 4, 20, ['unit_id' => $product->base_unit_id]);
    gpSell($this->branch, $product);
    $other = testBranch();
    gpReceive($other, $product, 4, 20, ['unit_id' => $product->base_unit_id]);
    gpSell($other, $product, 2);
    $user = userWithPermissions('reports_sales_accumulation.access');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    app(CurrentContext::class)->setAllBranches();
    expect(GrossProfitReport::canAccess())->toBeFalse()
        ->and(app(GrossProfitService::class)->salesAccumulation()['totals']['net_sales'])->toBe(100.0);
    expect(fn () => app(GrossProfitService::class)->salesAccumulation([], $other->id))->toThrow(HttpException::class);
    $page = Livewire::test(SalesAccumulationReport::class)->assertOk();
    expect(fn () => $page->instance()->exportCsv())->toThrow(HttpException::class);
    $this->actingAs(userWithPermissions('reports_gross_profit.access'));
    expect(fn () => app(GrossProfitService::class)->salesAccumulation())->toThrow(HttpException::class);
    $this->get(tenantUrl('/app/reports/sales-accumulation'))->assertForbidden();
    $this->actingAs(fullAdmin());
    $menu = collect(MenuRenderer::forUser(auth()->user()));
    $pos = $menu->firstWhere('name', 'Point of Sale');
    $reports = $menu->firstWhere('name', 'Reports');
    expect(collect($pos['children'])->pluck('name')->all())->toContain('Day Book')
        ->and(collect($reports['children'])->pluck('name')->all())->not->toContain('Day Book')
        ->and(SalesAccumulationReport::getNavigationLabel())->toBe('Day Book')
        ->and(SalesAccumulationReport::getNavigationGroup())->toBe('Point of Sale');

    setTenantSettings(['cost_tracking_mode' => 'disabled']);
    expect(SalesAccumulationReport::canAccess())->toBeFalse();
    $menu = collect(MenuRenderer::forUser(auth()->user()));
    $pos = $menu->firstWhere('name', 'Point of Sale');
    expect(collect($pos['children'])->pluck('name')->all())->not->toContain('Day Book');
});

it('keeps accumulation tenant data isolated across all branches', function (): void {
    $tenant = currentTestTenant();
    $product = gpProduct();
    gpReceive($this->branch, $product, 4, 20, ['unit_id' => $product->base_unit_id]);
    gpSell($this->branch, $product);
    $otherBranch = testBranch();
    gpReceive($otherBranch, $product, 4, 40, ['unit_id' => $product->base_unit_id]);
    gpSell($otherBranch, $product, 2);
    testTenant();
    $this->seed(LookupSeeder::class);
    $foreignBranch = testBranch();
    $foreign = gpProduct();
    gpReceive($foreignBranch, $foreign, 4, 10, ['unit_id' => $foreign->base_unit_id]);
    gpSell($foreignBranch, $foreign, 3);
    app(CurrentContext::class)->setTenant($tenant);
    app(CurrentContext::class)->setBranch($this->branch->id);
    app(CurrentContext::class)->clearBranchCache();

    $page = Livewire::test(SalesAccumulationReport::class)->filterTable('date', ['range' => 'daily'])->assertOk();
    expect($page->instance()->data()['totals']['net_sales'])->toBe(300.0);
});

it('keeps quantities in different recorded selling units separate', function (): void {
    $product = gpProduct();
    $box = UnitOfMeasure::create(['code' => 'ACCBOX', 'name' => 'Accumulation box', 'is_fractional' => false]);
    ProductUnit::create(['product_id' => $product->id, 'unit_id' => $box->id, 'conversion_factor' => 3]);
    gpReceive($this->branch, $product, 8, 20, ['unit_id' => $product->base_unit_id]);
    gpSell($this->branch, $product, 2);
    gpSell($this->branch, $product, 1, ['unit_id' => $box->id]);
    $day = app(GrossProfitService::class)->salesAccumulation()['accumulation_days'][today()->toDateString()];
    expect($day['products'])->toHaveCount(2)
        ->and(collect($day['products'])->firstWhere('unit', $box->code)['sold'])->toBe(1.0)
        ->and(collect($day['products'])->firstWhere('unit', $product->baseUnit->code)['sold'])->toBe(2.0)
        ->and($day['pieces_sold'])->toBe(5.0);
});

it('includes unlisted items and historical invoices without product details', function (): void {
    app(InvoiceService::class)->create(['branch_id' => $this->branch->id, 'channel' => 'sales'], [[
        'product_name' => 'Unlisted shoes', 'is_unlisted' => true, 'quantity' => 2, 'unit_price' => 100,
    ]]);
    $historical = app(InvoiceService::class)->create(['branch_id' => $this->branch->id, 'channel' => 'sales'], [[
        'product_name' => 'Legacy shoes', 'is_unlisted' => true, 'quantity' => 1, 'unit_price' => 100,
    ]]);
    $historical->items()->delete();
    $day = app(GrossProfitService::class)->salesAccumulation()['accumulation_days'][today()->toDateString()];
    expect($day)->toMatchArray(['net_sales' => 300.0, 'invoice_count' => 2, 'estimated' => true])
        ->and($day['pieces_sold'])->toBe(2.0)
        ->and($day['products'])->toHaveCount(1)
        ->and($day['products'][0])->toMatchArray(['product' => 'Unlisted shoes', 'sold' => 2.0]);
});
