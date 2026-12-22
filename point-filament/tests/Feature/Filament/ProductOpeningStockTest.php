<?php

use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Department;
use App\Models\Inventory\Grn;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\GrnStatus;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\CurrentContext;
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

    $this->stockBranch = testBranch();
    $this->stockUser = productOpeningStockUser($this->stockBranch);
    $this->actingAs($this->stockUser);
});

function productOpeningStockUser(Branch $branch, bool $canConfirm = true): User
{
    $permissions = ['isms_products.access', 'isms_products.create', 'isms_products.edit', 'isms_grn.create'];
    if ($canConfirm) {
        $permissions[] = 'isms_grn.confirm';
    }

    $user = userWithPermissions(...$permissions);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function productOpeningStockData(array $overrides = []): array
{
    $department = Department::firstOrCreate(['name' => 'Opening stock'], ['is_active' => true]);
    $category = MainCategory::firstOrCreate(
        ['sort_code' => 'OPEN'],
        ['name' => 'Opening stock products', 'department_id' => $department->id, 'is_active' => true],
    );

    return array_replace([
        'name' => 'Opening Widget',
        'department_id' => $department->id,
        'main_category_id' => $category->id,
        'base_unit_id' => UnitOfMeasure::where('code', 'EACH')->firstOrFail()->id,
        'is_batch_tracked' => false,
        'is_serial_tracked' => false,
        'is_expiry_tracked' => false,
    ], $overrides);
}

function openingStockPayload(Branch $branch, array $items, array $extra = []): array
{
    foreach ($items as &$item) {
        if (isset($item['serial_numbers']) && is_array($item['serial_numbers'])) {
            $item['serial_numbers'] = array_map(fn (string $serial): array => ['serial' => $serial], $item['serial_numbers']);
        }
    }
    unset($item);

    return array_replace([
        'branch_id' => $branch->id,
        'items' => $items,
    ], $extra);
}

function assertNoOpeningStockCreated(): void
{
    expect(Product::where('name', 'Opening Widget')->exists())->toBeFalse()
        ->and(Grn::count())->toBe(0)
        ->and(StockBatch::count())->toBe(0)
        ->and(StockMovement::count())->toBe(0)
        ->and(ProductSerial::count())->toBe(0);
}

it('enables opening stock by default and toggles the fields in the browser', function (): void {
    $page = Livewire::test(CreateProduct::class)
        ->assertFormSet(['add_opening_stock' => true])
        ->assertSeeHtml('$wire.data.add_opening_stock');

    expect($page->form->getComponentByStatePath('add_opening_stock')->isLive())->toBeFalse();
});

it('creates an ordinary product without stock permissions or a hidden opening stock default', function (): void {
    $user = userWithPermissions('isms_products.access', 'isms_products.create');
    $user->warehouses()->attach($this->stockBranch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();

    Livewire::test(CreateProduct::class)->assertFormSet(['add_opening_stock' => false])
        ->fillForm(productOpeningStockData())->call('create')->assertHasNoFormErrors();

    expect(Product::where('name', 'Opening Widget')->exists())->toBeTrue()
        ->and(Grn::count())->toBe(0)->and(StockBatch::count())->toBe(0)->and(StockMovement::count())->toBe(0);
});

it('keeps opening stock optional and ignores stale receipt fields when switched off', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'add_opening_stock' => false,
            'opening_stock' => openingStockPayload($this->stockBranch, [
                ['quantity' => 8, 'unit_cost' => 50, 'sale_price' => 90],
            ]),
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Opening Widget')->firstOrFail();
    expect(BranchStock::quantityFor($this->stockBranch->id, $product->id))->toBe(0.0)
        ->and(Grn::count())->toBe(0)
        ->and(StockBatch::count())->toBe(0);
});

it('creates multiple products with opening stock and automatically generated references', function (): void {
    setTenantSettings([
        'pos_default_product_attributes' => [['key' => 'Color'], ['key' => 'Size']],
    ]);
    $department = Department::create(['name' => 'Shoes', 'is_active' => true]);
    $category = MainCategory::create(['name' => 'Baby', 'sort_code' => 'BABY', 'department_id' => $department->id, 'is_active' => true]);
    $subcategory = SubCategory::create(['name' => 'Loafers', 'sort_code' => 'LOAF', 'main_category_id' => $category->id, 'is_active' => true]);
    $data = productOpeningStockData([
        'department_id' => $department->id,
        'main_category_id' => $category->id,
        'is_batch_tracked' => true,
        'add_opening_stock' => true,
        'opening_stock' => openingStockPayload($this->stockBranch, [
            ['quantity' => 2, 'unit_cost' => 2000, 'sale_price' => 5000],
        ]),
        'attributes' => [['key' => 'Color', 'value' => 'Rose Gold'], ['key' => 'Size', 'value' => '21']],
    ]);

    $legacy = $data;
    $legacy['opening_stock']['reference'] = 'Opening stock';
    Livewire::test(CreateProduct::class)->fillForm($legacy)->set('data.main_category_id', $category->id)
        ->set('data.sub_category_id', $subcategory->id)
        ->call('create')->assertHasNoFormErrors();
    Livewire::test(CreateProduct::class)->assertFormSet(['opening_stock.reference' => null])
        ->fillForm(array_replace($data, ['name' => 'Second Widget']))
        ->set('data.main_category_id', $category->id)->set('data.sub_category_id', $subcategory->id)
        ->call('create')->assertHasNoFormErrors();
    Livewire::test(CreateProduct::class)->fillForm(array_replace($data, ['name' => 'Third Widget']))
        ->set('data.main_category_id', $category->id)->set('data.sub_category_id', $subcategory->id)
        ->call('create')->assertHasNoFormErrors();

    $product = Product::where('name', 'Second Widget')->firstOrFail();
    expect(Grn::count())->toBe(3)
        ->and(Grn::pluck('reference')->unique())->toHaveCount(3)
        ->and(Grn::where('reference', 'Opening stock')->exists())->toBeTrue()
        ->and(Product::whereIn('name', ['Opening Widget', 'Second Widget', 'Third Widget'])->count())->toBe(3)
        ->and((float) StockBatch::where('product_id', $product->id)->sole()->available_quantity)->toBe(2.0)
        ->and($product->attributes()->pluck('value', 'key')->all())->toBe(['Color' => 'Rose Gold', 'Size' => '21']);
});

it('allows opening stock receipts with the same reference', function (): void {
    $department = Department::create(['name' => 'Shoes', 'is_active' => true]);
    $category = MainCategory::create(['name' => 'Baby', 'sort_code' => 'BABY', 'department_id' => $department->id, 'is_active' => true]);
    $data = productOpeningStockData([
        'department_id' => $department->id,
        'main_category_id' => $category->id,
        'add_opening_stock' => true,
        'opening_stock' => openingStockPayload($this->stockBranch, [
            ['quantity' => 2, 'unit_cost' => 2000, 'sale_price' => 5000],
        ], ['reference' => 'BOOK-123']),
    ]);

    Livewire::test(CreateProduct::class)->fillForm($data)->set('data.main_category_id', $category->id)
        ->call('create')->assertHasNoFormErrors();
    Livewire::test(CreateProduct::class)->fillForm(array_replace($data, ['name' => 'Second Widget']))
        ->set('data.main_category_id', $category->id)->call('create')->assertHasNoFormErrors();

    expect(Product::where('name', 'Second Widget')->exists())->toBeTrue()
        ->and(Grn::where('reference', 'BOOK-123')->count())->toBe(2);
});

it('receives fractional opening stock with its cost and selling price in a confirmed GRN', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'base_unit_id' => UnitOfMeasure::where('code', 'KG')->firstOrFail()->id,
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [
                ['quantity' => 2.375, 'unit_cost' => 120.25, 'sale_price' => 195.50],
            ], ['reference' => 'OPEN-COUNT', 'note' => 'Counted during setup']),
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Opening Widget')->firstOrFail();
    $grn = Grn::sole();
    $item = $grn->items()->sole();
    $lot = StockBatch::where('product_id', $product->id)->sole();
    $movement = StockMovement::where('product_id', $product->id)->sole();

    expect($grn->grn_status_id)->toBe(GrnStatus::CONFIRMED)
        ->and((int) $grn->confirmed_by)->toBe($this->stockUser->id)
        ->and($grn->reference)->toBe('OPEN-COUNT')
        ->and($grn->note)->toBe('Counted during setup')
        ->and((int) $item->product_id)->toBe($product->id)
        ->and((int) $item->unit_id)->toBe($product->base_unit_id)
        ->and((float) $item->unit_cost)->toBe(120.25)
        ->and((float) $grn->net_total)->toBe(285.59)
        ->and((float) $lot->batch_cost)->toBe(120.248421)
        ->and((float) $lot->sale_price)->toBe(195.50)
        ->and((float) $lot->available_quantity)->toBe(2.375)
        ->and(BranchStock::quantityFor($this->stockBranch->id, $product->id))->toBe(2.375)
        ->and($movement->movementType->code)->toBe(MovementType::PURCHASE)
        ->and((float) $movement->quantity_change)->toBe(2.375)
        ->and(AuditLogModel::where('action', 'grn.confirmed')->where('subject_id', $grn->id)->exists())->toBeTrue();
});

it('keeps separate opening lots and prices for a batch tracked product', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'is_batch_tracked' => true,
            'is_expiry_tracked' => true,
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [
                ['quantity' => 3, 'unit_cost' => 40, 'sale_price' => 70, 'manufacture_date' => '2026-01-01', 'expiry_date' => '2028-01-01'],
                ['quantity' => 5, 'unit_cost' => 45, 'batch_cost' => 48, 'sale_price' => 85, 'expiry_date' => '2028-02-01'],
            ]),
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Opening Widget')->firstOrFail();
    $lots = StockBatch::where('product_id', $product->id)->orderBy('id')->get();

    expect($lots)->toHaveCount(2)
        ->and($lots->map(fn (StockBatch $lot): float => (float) $lot->available_quantity)->all())->toBe([3.0, 5.0])
        ->and($lots->map(fn (StockBatch $lot): float => (float) $lot->sale_price)->all())->toBe([70.0, 85.0])
        ->and($lots->map(fn (StockBatch $lot): float => (float) $lot->batch_cost)->all())->toBe([40.0, 48.0])
        ->and($lots->pluck('internal_batch_number')->unique())->toHaveCount(2)
        ->and($lots->first()->manufacture_date->toDateString())->toBe('2026-01-01')
        ->and($lots->last()->manufacture_date)->toBeNull()
        ->and(BranchStock::quantityFor($this->stockBranch->id, $product->id))->toBe(8.0)
        ->and(Grn::sole()->items()->count())->toBe(2);
});

it('uses the locked tracking profile when receiving opening stock with expiry and serials', function (): void {
    setTenantSettings(['inventory_tracking_mode' => 'batch_expiry_serial']);

    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [[
                'quantity' => 2,
                'unit_cost' => 100,
                'sale_price' => 150,
                'expiry_date' => '2028-12-31',
                'serial_numbers' => ['OPEN-SN-1', 'OPEN-SN-2'],
            ]]),
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Opening Widget')->firstOrFail();
    $lot = StockBatch::where('product_id', $product->id)->sole();
    $serials = ProductSerial::where('product_id', $product->id)->orderBy('id')->get();

    expect($product->is_batch_tracked)->toBeTrue()
        ->and($product->is_expiry_tracked)->toBeTrue()
        ->and($product->is_serial_tracked)->toBeTrue()
        ->and($lot->expiry_date->toDateString())->toBe('2028-12-31')
        ->and($serials->pluck('serial_number')->all())->toBe(['OPEN-SN-1', 'OPEN-SN-2'])
        ->and($serials->every(fn (ProductSerial $serial): bool => (int) $serial->stock_batch_id === $lot->id && $serial->isAvailable()))->toBeTrue()
        ->and(BranchStock::quantityFor($this->stockBranch->id, $product->id))->toBe(2.0);
});

it('uses a restricted flexible tracking choice for the opening receipt', function (): void {
    setTenantSettings([
        'inventory_tracking_mode' => 'flexible',
        'inventory_allowed_modes' => ['none', 'batch_expiry'],
    ]);

    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'tracking_profile' => 'batch_expiry',
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [[
                'quantity' => 4, 'sale_price' => 99, 'expiry_date' => '2029-06-30',
            ]]),
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Opening Widget')->firstOrFail();
    expect($product->is_batch_tracked)->toBeTrue()
        ->and($product->is_expiry_tracked)->toBeTrue()
        ->and(StockBatch::sole()->expiry_date->toDateString())->toBe('2029-06-30');
});

it('receives serialized opening stock without requiring expiry tracking', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'is_batch_tracked' => true,
            'is_serial_tracked' => true,
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [[
                'quantity' => 2, 'sale_price' => 80, 'serial_numbers' => ['SERIAL-ONLY-A', 'SERIAL-ONLY-B'],
            ]]),
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Opening Widget')->firstOrFail();
    expect($product->is_serial_tracked)->toBeTrue()
        ->and($product->is_expiry_tracked)->toBeFalse()
        ->and(StockBatch::sole()->expiry_date)->toBeNull()
        ->and(ProductSerial::where('product_id', $product->id)->pluck('serial_number')->all())->toBe(['SERIAL-ONLY-A', 'SERIAL-ONLY-B'])
        ->and(BranchStock::quantityFor($this->stockBranch->id, $product->id))->toBe(2.0);
});

it('resets opening stock after create another so the following product receives no stale stock', function (): void {
    $page = Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [['quantity' => 7, 'sale_price' => 80]]),
        ]))
        ->call('create', true)
        ->assertHasNoFormErrors()
        ->assertFormSet(['add_opening_stock' => true]);

    $page->fillForm(productOpeningStockData(['name' => 'Next Widget', 'add_opening_stock' => false]))
        ->call('create')
        ->assertHasNoFormErrors();

    $first = Product::where('name', 'Opening Widget')->firstOrFail();
    $second = Product::where('name', 'Next Widget')->firstOrFail();
    expect(Grn::count())->toBe(1)
        ->and(BranchStock::quantityFor($this->stockBranch->id, $first->id))->toBe(7.0)
        ->and(BranchStock::quantityFor($this->stockBranch->id, $second->id))->toBe(0.0);
});

it('keeps the department, category and unit after create another but clears the product itself', function (): void {
    $data = productOpeningStockData(['barcode' => 'KEEP-ME-NOT-1', 'add_opening_stock' => false]);

    Livewire::test(CreateProduct::class)
        ->fillForm($data)
        ->call('create', true)
        ->assertHasNoFormErrors()
        ->assertFormSet([
            'department_id' => $data['department_id'],
            'main_category_id' => $data['main_category_id'],
            'base_unit_id' => $data['base_unit_id'],
            'name' => null,
            'barcode' => null,
        ]);

    expect(Product::where('name', 'Opening Widget')->exists())->toBeTrue();
});

it('requires expiry dates for expiry tracked opening stock before creating the product', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'is_batch_tracked' => true,
            'is_expiry_tracked' => true,
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [
                ['quantity' => 2, 'sale_price' => 80],
            ]),
        ]))
        ->call('create')
        ->assertHasFormErrors(['opening_stock.items.0.expiry_date']);

    assertNoOpeningStockCreated();
});

it('requires exactly one distinct serial per unit for serialized opening stock', function (array $serialNumbers): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'is_batch_tracked' => true,
            'is_serial_tracked' => true,
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [[
                'quantity' => 2, 'sale_price' => 80, 'serial_numbers' => $serialNumbers,
            ]]),
        ]))
        ->call('create')
        ->assertHasFormErrors();

    assertNoOpeningStockCreated();
})->with([
    'missing serials' => [[]],
    'too few serials' => [['OPEN-SN-1']],
    'duplicate serials' => [['OPEN-SN-1', 'OPEN-SN-1']],
]);

it('rejects serials repeated across separate opening lots', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'is_batch_tracked' => true,
            'is_serial_tracked' => true,
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [
                ['quantity' => 1, 'sale_price' => 80, 'serial_numbers' => ['REPEATED-SN']],
                ['quantity' => 1, 'sale_price' => 90, 'serial_numbers' => ['REPEATED-SN']],
            ]),
        ]))
        ->call('create')
        ->assertHasFormErrors();

    assertNoOpeningStockCreated();
});

it('attaches backend serial validation errors to the original repeater row key', function (): void {
    $rowKey = '14d27d73-59eb-4cd3-a368-dc5e9f123d8b';

    $page = Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'is_batch_tracked' => true,
            'is_serial_tracked' => true,
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [
                ['quantity' => 2, 'sale_price' => 80, 'serial_numbers' => ['DUPLICATE', 'DUPLICATE']],
            ]),
        ]))
        ->set('data.opening_stock.items', openingStockPayload($this->stockBranch, [
            $rowKey => ['quantity' => 2, 'sale_price' => 80, 'serial_numbers' => ['DUPLICATE', 'DUPLICATE']],
        ])['items'])
        ->call('create');

    expect($page->errors()->keys())->toBe(['data.opening_stock.items.'.$rowKey.'.serial_numbers']);

    assertNoOpeningStockCreated();
});

it('posts supplier credit for opening stock just like a confirmed GRN', function (): void {
    $this->actingAs(fullAdmin());
    $supplier = Supplier::create([
        'name' => 'Opening supplier',
        'credit_limit' => 0,
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);

    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'supplier_id' => $supplier->id,
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [
                ['quantity' => 2, 'unit_cost' => 40, 'sale_price' => 80],
            ]),
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    expect((float) $supplier->refresh()->outstanding_balance)->toBe(80.0)
        ->and((float) $supplier->ledgers()->sole()->amount)->toBe(80.0)
        ->and((int) Grn::sole()->supplier_id)->toBe($supplier->id);
});

it('rolls back the product and posted opening stock when supplier credit confirmation fails', function (): void {
    $this->actingAs(fullAdmin());
    $supplier = Supplier::create([
        'name' => 'Limited opening supplier',
        'credit_limit' => 50,
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);

    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'supplier_id' => $supplier->id,
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [
                ['quantity' => 2, 'unit_cost' => 40, 'sale_price' => 80],
            ]),
        ]))
        ->call('create')
        ->assertHasFormErrors(['supplier_id']);

    assertNoOpeningStockCreated();
    expect((float) $supplier->refresh()->outstanding_balance)->toBe(0.0)
        ->and($supplier->ledgers()->count())->toBe(0)
        ->and(BranchStock::count())->toBe(0);
});

it('rejects invalid opening quantities and prices without leaving a product behind', function (array $line): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [$line]),
        ]))
        ->call('create')
        ->assertHasFormErrors();

    assertNoOpeningStockCreated();
})->with([
    'zero quantity' => [['quantity' => 0, 'sale_price' => 80]],
    'negative quantity' => [['quantity' => -2, 'sale_price' => 80]],
    'fractional discrete units' => [['quantity' => 1.5, 'sale_price' => 80]],
    'zero selling price' => [['quantity' => 2, 'sale_price' => 0]],
    'missing selling price' => [['quantity' => 2]],
    'negative purchase price' => [['quantity' => 2, 'unit_cost' => -1, 'sale_price' => 80]],
]);

it('requires at least one opening stock line', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, []),
        ]))
        ->call('create')
        ->assertHasFormErrors(['opening_stock.items']);

    assertNoOpeningStockCreated();
});

it('refuses multiple prices for a product received as one unified pool', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [
                ['quantity' => 2, 'sale_price' => 80],
                ['quantity' => 3, 'sale_price' => 95],
            ]),
        ]))
        ->call('create')
        ->assertHasFormErrors(['opening_stock.items']);

    assertNoOpeningStockCreated();
});

it('does not offer opening stock without GRN confirmation permission', function (): void {
    $user = productOpeningStockUser($this->stockBranch, canConfirm: false);
    $this->actingAs($user);

    expect(ProductResource::canAddOpeningStock())->toBeFalse();
    $page = Livewire::test(CreateProduct::class);
    $page->assertDontSee('Add opening stock');

});

it('does not offer opening stock when editing an existing product', function (): void {
    $product = Product::create(array_merge(productOpeningStockData(), ['sku' => 'OPEN-EXISTING']));

    Livewire::test(EditProduct::class, ['record' => $product->id])
        ->assertFormFieldHidden('add_opening_stock');
});

it('rejects a crafted opening stock submission without permission to confirm GRNs', function (): void {
    $this->actingAs(productOpeningStockUser($this->stockBranch, canConfirm: false));

    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($this->stockBranch, [['quantity' => 2, 'sale_price' => 80]]),
        ]))
        ->call('create')
        ->assertForbidden();

    assertNoOpeningStockCreated();
});

it('refuses to receive opening stock into a branch outside the users access', function (): void {
    $other = testBranch(['name' => 'Forbidden branch']);

    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($other, [['quantity' => 2, 'sale_price' => 80]]),
        ]))
        ->call('create')
        ->assertHasFormErrors(['opening_stock.branch_id']);

    assertNoOpeningStockCreated();
});

it('refuses opening stock in a branch from another tenant', function (): void {
    $otherTenant = Tenant::create(['name' => 'Other business', 'slug' => 'other-opening-business', 'status' => Tenant::STATUS_ACTIVE]);
    $foreignBranch = app(CurrentContext::class)->runForTenant($otherTenant, fn (): Branch => testBranch());

    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($foreignBranch, [['quantity' => 2, 'sale_price' => 80]]),
        ]))
        ->call('create')
        ->assertHasFormErrors(['opening_stock.branch_id']);

    assertNoOpeningStockCreated();
});

it('receives opening stock only in the selected accessible branch', function (): void {
    $other = testBranch(['name' => 'Other accessible branch']);
    $this->stockUser->warehouses()->attach($other->id);
    app(CurrentContext::class)->clearBranchCache();

    Livewire::test(CreateProduct::class)
        ->fillForm(productOpeningStockData([
            'add_opening_stock' => true,
            'opening_stock' => openingStockPayload($other, [['quantity' => 7, 'sale_price' => 80]]),
        ]))
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Opening Widget')->firstOrFail();
    expect(app(CurrentContext::class)->branchId())->toBe($this->stockBranch->id);
    app(CurrentContext::class)->setAllBranches();
    expect(BranchStock::quantityFor($other->id, $product->id))->toBe(7.0)
        ->and(BranchStock::quantityFor($this->stockBranch->id, $product->id))->toBe(0.0)
        ->and((int) Grn::sole()->branch_id)->toBe($other->id);
});
