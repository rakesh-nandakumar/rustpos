<?php

use App\Filament\Resources\GrnResource\Pages\CreateGrn;
use App\Filament\Resources\GrnResource\Pages\EditGrn;
use App\Filament\Resources\GrnResource\Pages\ViewGrn;
use App\Filament\Resources\ReturnGrnResource\Pages\CreateReturnGrn;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductUnit;
use App\Models\Inventory\Grn;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\StockMovement;
use App\Services\CurrentContext;
use App\Services\GrnDiscountCalculator;
use App\Services\GrnService;
use App\Services\GrossProfitService;
use App\Services\InvoiceService;
use App\Services\NetProfitService;
use App\Services\ReturnService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
    $category = MainCategory::create(['name' => 'Discount test', 'sort_code' => 'DISC']);
    $this->product = Product::create([
        'name' => 'Discount product', 'sku' => uniqid('DISC'), 'main_category_id' => $category->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true,
    ]);
});

function receiptDiscount(float $value, string $type = 'fixed', ?string $scope = null, array $extra = []): array
{
    return array_merge(['label' => 'Supplier promotion', 'type' => $type, 'value' => $value],
        $scope === null ? [] : ['scope' => $scope], $extra);
}

it('stacks free quantities unit discounts line discounts and multiple bill discounts in order', function (): void {
    $result = app(GrnDiscountCalculator::class)->calculate([
        ['quantity' => 12, 'unit_cost' => 100, 'free_quantity' => 2, 'discounts' => [
            receiptDiscount(10, scope: 'unit'), receiptDiscount(10, 'percentage', 'unit'),
            receiptDiscount(100, scope: 'line'), receiptDiscount(10, 'percentage', 'line'),
        ]],
    ], [receiptDiscount(39), receiptDiscount(10, 'percentage'), receiptDiscount(40)]);

    expect($result['header'])->toMatchArray([
        'gross_total' => 1200.0, 'free_discount_total' => 200.0,
        'line_discount_total' => 361.0, 'bill_discount_total' => 139.0, 'net_total' => 500.0,
    ]);
    expect(array_column($result['items'][0]['discounts'], 'amount'))->toBe([100.0, 90.0, 100.0, 71.0]);
    expect(array_column($result['header']['discounts'], 'amount'))->toBe([39.0, 60.0, 40.0]);
    expect($result['items'][0]['effective_unit_cost'])->toBe(41.666667);
});

it('uses the original post-line subtotal and received quantity for every bill threshold', function (): void {
    $result = app(GrnDiscountCalculator::class)->calculate([
        ['quantity' => 13, 'free_quantity' => 1, 'unit_cost' => 1000],
    ], [
        receiptDiscount(1500, extra: ['minimum_amount' => 12000, 'minimum_quantity' => 13]),
        receiptDiscount(500, extra: ['label' => 'Cash payment', 'minimum_amount' => 12000]),
        receiptDiscount(200, extra: ['minimum_amount' => 12000.01]),
        receiptDiscount(100, extra: ['minimum_quantity' => 14]),
    ]);
    expect($result['header']['net_total'])->toBe(10000.0);
    expect(array_column($result['header']['discounts'], 'eligible'))->toBe([true, true, false, false]);
    expect(array_column($result['header']['discounts'], 'amount'))->toBe([1500.0, 500.0, 0.0, 0.0]);
});

it('allocates successive bill discounts to the cent and excludes fully free lines', function (): void {
    $result = app(GrnDiscountCalculator::class)->calculate([
        ['quantity' => 1, 'unit_cost' => 1], ['quantity' => 1, 'unit_cost' => 1],
        ['quantity' => 1, 'unit_cost' => 1], ['quantity' => 2, 'free_quantity' => 2, 'unit_cost' => 10],
    ], [receiptDiscount(0.01), receiptDiscount(50, 'percentage')]);
    expect($result['header']['net_total'])->toBe(1.49);
    expect(array_column($result['items'], 'net_total'))->toBe([0.49, 0.5, 0.5, 0.0]);
    expect(round(array_sum(array_column($result['items'], 'bill_discount_total')), 2))->toBe(1.51);
    expect($result['items'][3]['bill_discount_total'])->toBe(0.0);
});

it('rejects invalid quantities rates and discounts before any receipt is saved', function (array $line, array $discounts): void {
    expect(fn () => app(GrnService::class)->create(['branch_id' => $this->branch->id, 'discounts' => $discounts], [array_merge([
        'product_id' => $this->product->id, 'quantity' => 5, 'unit_cost' => 100, 'sale_price' => 200,
    ], $line)]))->toThrow(ValidationException::class);
    expect(Grn::count())->toBe(0)->and(StockMovement::count())->toBe(0);
})->with([
    'too many free units' => [['free_quantity' => 6], []],
    'negative free units' => [['free_quantity' => -1], []],
    'zero quantity' => [['quantity' => 0], []],
    'invalid price' => [['unit_cost' => INF], []],
    'invalid overridden price' => [['unit_cost' => -1, 'batch_cost' => 80], []],
    'negative discount' => [[], [receiptDiscount(-1)]],
    'percentage over 100' => [['discounts' => [receiptDiscount(101, 'percentage', 'unit')]], []],
    'excessive per unit discount' => [['discounts' => [receiptDiscount(101, scope: 'unit')]], []],
    'excessive line discount' => [['discounts' => [receiptDiscount(501, scope: 'line')]], []],
    'excessive stacked bill discount' => [[], [receiptDiscount(400), receiptDiscount(101)]],
    'unknown line cost with discount' => [['unit_cost' => null, 'discounts' => [receiptDiscount(10, scope: 'line')]], []],
    'unknown cost with bill discount' => [['unit_cost' => null], [receiptDiscount(10)]],
]);

it('posts the discounted supplier balance within its limit and reverses exactly that debit', function (): void {
    $supplier = Supplier::create(['name' => 'Discount supplier', 'credit_limit' => 11000, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    $grn = app(GrnService::class)->create([
        'branch_id' => $this->branch->id, 'supplier_id' => $supplier->id,
        'discounts' => [receiptDiscount(1500, extra: ['minimum_amount' => 12000]), receiptDiscount(500, extra: ['label' => 'Cash payment'])],
    ], [['product_id' => $this->product->id, 'quantity' => 13, 'unit_cost' => 1000, 'sale_price' => 1500]]);
    expect((float) $supplier->fresh()->outstanding_balance)->toBe(0.0);
    app(GrnService::class)->confirm($grn, auth()->id());
    expect((float) $supplier->fresh()->outstanding_balance)->toBe(11000.0);
    expect((float) $supplier->ledgers()->first()->amount)->toBe(11000.0);
    $item = $grn->fresh('items')->items->first();
    expect((float) $item->net_total)->toBe(11000.0);
    expect((float) $item->stockBatch->batch_cost)->toBe(846.153846);

    app(GrnService::class)->delete($grn, auth()->id());
    expect((float) $supplier->fresh()->outstanding_balance)->toBe(0.0);
    expect($supplier->ledgers()->count())->toBe(2);
    expect((float) BranchStock::where('product_id', $this->product->id)->first()->quantity)->toBe(0.0);
    expect((float) StockMovement::where('movement_type_id', MovementType::idOf(MovementType::GRN_REVERSAL))->first()->unit_cost)->toBe(846.153846);
});

it('carries net acquisition cost into both profit reports and reverses original discounted costs on customer returns', function (): void {
    $grn = app(GrnService::class)->create(['branch_id' => $this->branch->id, 'discounts' => [receiptDiscount(90)]], [[
        'product_id' => $this->product->id, 'quantity' => 12, 'free_quantity' => 2, 'unit_cost' => 120, 'sale_price' => 200,
        'discounts' => [receiptDiscount(10, scope: 'unit'), receiptDiscount(10, 'percentage', 'line')],
    ]]);
    app(GrnService::class)->confirm($grn, auth()->id());
    $batch = $grn->fresh('items')->items->first()->stockBatch;
    expect((float) $batch->available_quantity)->toBe(12.0)->and((float) $batch->batch_cost)->toBe(75.0);
    expect(app(NetProfitService::class)->report()['totals']['net_profit'])->toBe(0.0);
    $invoice = app(InvoiceService::class)->create(['branch_id' => $this->branch->id, 'channel' => 'sales'], [[
        'product_id' => $this->product->id, 'product_name' => $this->product->name, 'quantity' => 6, 'unit_price' => 200,
    ]])->fresh('items');
    expect((float) $invoice->items->sum('cogs_total'))->toBe(450.0);
    expect(app(GrossProfitService::class)->report()['totals'])->toMatchArray(['net_sales' => 1200.0, 'cogs' => 450.0, 'gross_profit' => 750.0, 'estimated' => false]);
    expect(app(NetProfitService::class)->report()['totals'])->toMatchArray(['cogs' => 450.0, 'gross_profit' => 750.0, 'net_profit' => 750.0]);
    $batch->update(['batch_cost' => 999]);
    app(ReturnService::class)->create(['branch_id' => $this->branch->id, 'refund_method' => 'cash'], [[
        'invoice_id' => $invoice->id, 'invoice_item_id' => $invoice->items->first()->id,
        'product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 200, 'is_add_back_to_stock' => true,
    ]]);
    expect(app(GrossProfitService::class)->report()['totals'])->toMatchArray(['net_sales' => 800.0, 'cogs' => 300.0, 'gross_profit' => 500.0]);
    expect(app(NetProfitService::class)->report()['totals']['net_profit'])->toBe(500.0);
});

it('uses discounted receipt costs for weighted average inventory and converted purchase units', function (): void {
    $this->product->update(['is_batch_tracked' => false]);
    $box = UnitOfMeasure::create(['code' => 'DSBOX', 'name' => 'Discount box']);
    ProductUnit::create(['product_id' => $this->product->id, 'unit_id' => $box->id, 'conversion_factor' => 12]);
    $first = app(GrnService::class)->create(['branch_id' => $this->branch->id], [[
        'product_id' => $this->product->id, 'quantity' => 1, 'unit_id' => $box->id, 'unit_cost' => 120, 'sale_price' => 50,
    ]]);
    app(GrnService::class)->confirm($first, auth()->id());
    $second = app(GrnService::class)->create(['branch_id' => $this->branch->id, 'discounts' => [receiptDiscount(60)]], [[
        'product_id' => $this->product->id, 'quantity' => 2, 'unit_id' => $box->id,
        'free_quantity' => 1, 'unit_cost' => 120, 'sale_price' => 50,
    ]]);
    app(GrnService::class)->confirm($second, auth()->id());
    $lot = StockBatch::first();
    expect((float) $lot->available_quantity)->toBe(36.0)->and((float) $lot->batch_cost)->toBe(5.0);
    $invoice = app(InvoiceService::class)->create(['branch_id' => $this->branch->id, 'channel' => 'sales'], [[
        'product_id' => $this->product->id, 'product_name' => $this->product->name, 'quantity' => 6, 'unit_price' => 50,
    ]])->fresh('items');
    expect((float) $invoice->items->sum('cogs_total'))->toBe(30.0);
});

it('uses batch cost overrides consistently for inventory and supplier amounts', function (): void {
    $supplier = Supplier::create(['name' => 'Override supplier', 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    $grn = app(GrnService::class)->create(['branch_id' => $this->branch->id, 'supplier_id' => $supplier->id], [[
        'product_id' => $this->product->id, 'quantity' => 5, 'unit_cost' => 100, 'batch_cost' => 80,
        'sale_price' => 200, 'discounts' => [receiptDiscount(50, scope: 'line')],
    ]]);
    app(GrnService::class)->confirm($grn, auth()->id());
    expect((float) $supplier->fresh()->outstanding_balance)->toBe(350.0);
    expect((float) $grn->fresh('items')->items->first()->stockBatch->batch_cost)->toBe(70.0);
});

it('preserves unknown costs and reverses only the known supplier debit', function (): void {
    $supplier = Supplier::create(['name' => 'Partial cost supplier', 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    $grn = app(GrnService::class)->create(['branch_id' => $this->branch->id, 'supplier_id' => $supplier->id], [
        ['product_id' => $this->product->id, 'quantity' => 1, 'unit_cost' => 100, 'sale_price' => 200],
        ['product_id' => $this->product->id, 'quantity' => 1, 'unit_cost' => null, 'sale_price' => 200],
    ]);
    app(GrnService::class)->confirm($grn, auth()->id());
    expect($grn->fresh()->net_total)->toBeNull()->and((float) $supplier->fresh()->outstanding_balance)->toBe(100.0);
    expect($grn->fresh('items')->items->last()->stockBatch->batch_cost)->toBeNull();
    app(GrnService::class)->delete($grn, auth()->id());
    expect((float) $supplier->fresh()->outstanding_balance)->toBe(0.0);
});

it('accepts fully discounted verified zero costs when purchase costs are required', function (): void {
    setTenantSettings(['cost_tracking_mode' => 'required']);
    $grn = app(GrnService::class)->create(['branch_id' => $this->branch->id, 'discounts' => [receiptDiscount(100, 'percentage')]], [[
        'product_id' => $this->product->id, 'quantity' => 5, 'unit_cost' => 100, 'sale_price' => 200,
    ]]);
    app(GrnService::class)->confirm($grn, auth()->id());
    expect((float) $grn->fresh('items')->items->first()->stockBatch->batch_cost)->toBe(0.0);
});

it('saves edits and displays every discount through the GRN forms', function (): void {
    Livewire::test(CreateGrn::class)->fillForm([
        'branch_id' => $this->branch->id,
        'discounts' => [receiptDiscount(50, extra: ['label' => 'Cash saving'])],
        'items' => [[
            'product_id' => $this->product->id, 'quantity' => 10, 'free_quantity' => 2, 'unit_cost' => 100, 'sale_price' => 200,
            'discounts' => [receiptDiscount(10, scope: 'unit', extra: ['label' => 'Per unit saving'])],
        ]],
    ])->assertSee('Net purchase total')->call('create')->assertHasNoFormErrors();
    $grn = Grn::firstOrFail();
    expect((float) $grn->net_total)->toBe(850.0);
    expect($grn->items->first()->discounts[0]['amount'])->toEqual(100);

    Livewire::test(EditGrn::class, ['record' => $grn->id])->call('save')->assertHasNoFormErrors();
    expect((float) $grn->fresh()->net_total)->toBe(850.0);
    expect((float) $grn->fresh('items')->items->first()->free_quantity)->toBe(2.0);
    Livewire::test(ViewGrn::class, ['record' => $grn->id])->assertOk()->assertSee('Cash saving')->assertSee('Per unit saving');

    Livewire::test(EditGrn::class, ['record' => $grn->id])->fillForm(['discounts' => []])->call('save')->assertHasNoFormErrors();
    expect((float) $grn->fresh()->net_total)->toBe(900.0);
    expect(StockMovement::count())->toBe(0);
});

it('shows invalid stacked discounts on the form without saving a receipt', function (): void {
    Livewire::test(CreateGrn::class)->fillForm([
        'branch_id' => $this->branch->id, 'discounts' => [receiptDiscount(400), receiptDiscount(101)],
        'items' => [['product_id' => $this->product->id, 'quantity' => 5, 'unit_cost' => 100, 'sale_price' => 200]],
    ])->call('create')->assertHasFormErrors(['discounts']);
    expect(Grn::count())->toBe(0);
});

it('prefills supplier returns with the discounted acquisition cost instead of the gross purchase price', function (): void {
    $grn = app(GrnService::class)->create(['branch_id' => $this->branch->id, 'discounts' => [receiptDiscount(200)]], [[
        'product_id' => $this->product->id, 'quantity' => 12, 'free_quantity' => 2, 'unit_cost' => 100, 'sale_price' => 200,
    ]]);
    app(GrnService::class)->confirm($grn, auth()->id());
    $item = $grn->fresh('items')->items->first();
    Livewire::test(CreateReturnGrn::class)->fillForm([
        'branch_id' => $this->branch->id, 'items' => [['product_id' => $this->product->id, 'quantity' => 12]],
    ])->set('data.items.0.source_grn_item_id', $item->id)
        ->assertFormSet(fn (array $state): array => [
            'items' => [array_merge(array_values($state['items'])[0], ['unit_cost' => 66.666667])],
        ]);
});

it('recalculates untrusted draft pricing at confirmation and records all received serials including free goods', function (): void {
    $this->product->update(['is_serial_tracked' => true]);
    $grn = app(GrnService::class)->create(['branch_id' => $this->branch->id, 'discounts' => [receiptDiscount(60)]], [[
        'product_id' => $this->product->id, 'quantity' => 3, 'free_quantity' => 1, 'unit_cost' => 120, 'sale_price' => 200,
        'serial_numbers' => ['PAID-1', 'PAID-2', 'FREE-1'],
    ]]);
    $grn->update(['net_total' => 1, 'total_cost' => 1, 'discounts' => [receiptDiscount(60, extra: ['amount' => 1, 'eligible' => false])]]);
    $grn->items->first()->update(['net_total' => 1, 'effective_unit_cost' => 0]);
    app(GrnService::class)->confirm($grn, auth()->id());
    expect((float) $grn->fresh()->net_total)->toBe(180.0);
    expect((float) $grn->fresh('items')->items->first()->stockBatch->batch_cost)->toBe(60.0);
    expect(ProductSerial::where('product_id', $this->product->id)->count())->toBe(3);
});

it('takes the quantity paid for on the form, with the free units on top of it', function (): void {
    Livewire::test(CreateGrn::class)->fillForm([
        'branch_id' => $this->branch->id,
        'items' => [
            ['product_id' => $this->product->id, 'quantity' => 10, 'free_quantity' => 2, 'unit_cost' => 100, 'sale_price' => 200],
            // Wholly free: nothing paid for.
            ['product_id' => $this->product->id, 'quantity' => 0, 'free_quantity' => 3, 'unit_cost' => 100, 'sale_price' => 200],
        ],
    ])->call('create')->assertHasNoFormErrors();
    $grn = Grn::firstOrFail();
    expect((float) $grn->net_total)->toBe(1000.0)
        ->and($grn->items->map(fn ($item): array => [(float) $item->quantity, (float) $item->free_quantity, $item->paidQuantity()])->all())
        ->toBe([[12.0, 2.0, 10.0], [3.0, 3.0, 0.0]]);

    // Opened again it reads as it was entered, and saving it again changes nothing.
    $edit = Livewire::test(EditGrn::class, ['record' => $grn->id]);
    expect(collect($edit->get('data.items'))->map(fn (array $line): array => [(float) $line['quantity'], (float) $line['free_quantity']])->values()->all())
        ->toBe([[10.0, 2.0], [0.0, 3.0]]);
    $edit->call('save')->assertHasNoFormErrors();
    expect((float) $grn->fresh()->net_total)->toBe(1000.0)
        ->and($grn->fresh()->items->map(fn ($item): float => (float) $item->quantity)->all())->toBe([12.0, 3.0]);

    Livewire::test(ViewGrn::class, ['record' => $grn->id])->assertOk()
        ->assertSee('Free quantity')->assertSee('Total received')->assertDontSee('(included');
    app(GrnService::class)->confirm($grn->fresh(), auth()->id());
    expect((float) BranchStock::first()->quantity)->toBe(15.0);
});

it('needs something received: no quantity and nothing free is refused', function (): void {
    Livewire::test(CreateGrn::class)->fillForm([
        'branch_id' => $this->branch->id,
        'items' => [['product_id' => $this->product->id, 'quantity' => 0, 'free_quantity' => 0, 'unit_cost' => 100, 'sale_price' => 200]],
    ])->call('create')->assertHasErrors();
    expect(Grn::count())->toBe(0);
});

it('keeps the receipt workflow available without costs or discounts when cost tracking is disabled', function (): void {
    setTenantSettings(['cost_tracking_mode' => 'disabled']);
    Livewire::test(CreateGrn::class)->fillForm([
        'branch_id' => $this->branch->id,
        'items' => [['product_id' => $this->product->id, 'quantity' => 5, 'sale_price' => 200]],
    ])->call('create')->assertHasNoFormErrors();
    $grn = Grn::firstOrFail();
    app(GrnService::class)->confirm($grn, auth()->id());
    expect($grn->fresh()->net_total)->toBeNull();
    expect($grn->fresh('items')->items->first()->stockBatch->batch_cost)->toBeNull();
    expect((float) BranchStock::first()->quantity)->toBe(5.0);
});

it('removes the discounted acquisition value when deleting a receipt from pooled inventory', function (): void {
    $this->product->update(['is_batch_tracked' => false]);
    $first = app(GrnService::class)->create(['branch_id' => $this->branch->id], [[
        'product_id' => $this->product->id, 'quantity' => 12, 'unit_cost' => 10, 'sale_price' => 100,
    ]]);
    app(GrnService::class)->confirm($first, auth()->id());
    $second = app(GrnService::class)->create(['branch_id' => $this->branch->id, 'discounts' => [receiptDiscount(60)]], [[
        'product_id' => $this->product->id, 'quantity' => 12, 'free_quantity' => 2, 'unit_cost' => 12, 'sale_price' => 100,
    ]]);
    app(GrnService::class)->confirm($second, auth()->id());
    expect((float) StockBatch::first()->batch_cost)->toBe(7.5);
    app(GrnService::class)->delete($second, auth()->id());
    expect((float) StockBatch::first()->batch_cost)->toBe(10.0);
    expect((float) StockBatch::first()->available_quantity)->toBe(12.0);
    app(InvoiceService::class)->create(['branch_id' => $this->branch->id, 'channel' => 'sales'], [[
        'product_id' => $this->product->id, 'product_name' => $this->product->name, 'quantity' => 5, 'unit_price' => 100,
    ]]);
    expect(app(GrossProfitService::class)->report()['totals']['cogs'])->toBe(50.0);
});

it('rolls back a receipt deletion when later sales have consumed its pooled acquisition value', function (): void {
    $this->product->update(['is_batch_tracked' => false]);
    $supplier = Supplier::create(['name' => 'Pool supplier', 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    $header = ['branch_id' => $this->branch->id, 'supplier_id' => $supplier->id];
    $first = app(GrnService::class)->create($header, [[
        'product_id' => $this->product->id, 'quantity' => 10, 'unit_cost' => 10, 'sale_price' => 200,
    ]]);
    app(GrnService::class)->confirm($first, auth()->id());
    $second = app(GrnService::class)->create(array_merge($header, ['discounts' => [receiptDiscount(100)]]), [[
        'product_id' => $this->product->id, 'quantity' => 10, 'unit_cost' => 100, 'sale_price' => 200,
    ]]);
    app(GrnService::class)->confirm($second, auth()->id());
    app(InvoiceService::class)->create(['branch_id' => $this->branch->id, 'channel' => 'sales'], [[
        'product_id' => $this->product->id, 'product_name' => $this->product->name, 'quantity' => 5, 'unit_price' => 200,
    ]]);
    expect(fn () => app(GrnService::class)->delete($second, auth()->id()))->toThrow(RuntimeException::class, 'cost has already been used');
    expect($second->fresh()->isConfirmed())->toBeTrue();
    expect((float) StockBatch::first()->available_quantity)->toBe(15.0);
    expect((float) StockBatch::first()->batch_cost)->toBe(50.0);
    expect((float) $supplier->fresh()->outstanding_balance)->toBe(1000.0);
    expect(StockMovement::where('movement_type_id', MovementType::idOf(MovementType::GRN_REVERSAL))->count())->toBe(0);
});
