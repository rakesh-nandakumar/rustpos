<?php

use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductUnit;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Department;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Services\CurrentContext;
use App\Services\InHouseBarcodes;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Livewire\Livewire;

/**
 * A product saved without a barcode gets the next code in the series the shop
 * already gives products like it - letters by category (and supplier), then a
 * running number, as VISVAM TRADERS does (VGW885, TSR012, CT 023) - and the
 * Create page shows that code as the barcode's placeholder.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));

    $this->unit = UnitOfMeasure::firstOrCreate(['code' => 'EACH'], ['name' => 'Each', 'is_active' => true, 'sort_order' => 1]);
    $this->department = Department::create(['name' => 'General', 'is_active' => true]);
    $this->gifts = MainCategory::create(['name' => 'Gift Range', 'sort_code' => 'GIFTR', 'department_id' => $this->department->id, 'is_active' => true]);
    $this->mugs = SubCategory::create(['main_category_id' => $this->gifts->id, 'department_id' => $this->department->id, 'name' => 'Mug', 'sort_code' => 'MUG', 'is_active' => true]);
    $this->vases = SubCategory::create(['main_category_id' => $this->gifts->id, 'department_id' => $this->department->id, 'name' => 'Vase', 'sort_code' => 'VASE', 'is_active' => true]);
    $this->rado = inHouseSupplier('Rado Trading');
    $this->gehansa = inHouseSupplier('Gehansa Import');
});

function inHouseSupplier(string $name): Supplier
{
    return Supplier::create(['name' => $name, 'credit_limit' => 0, 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
}

/** A product on file as the VISVAM import leaves it: its item code is its SKU and its barcode. */
function inHouseProduct(string $code, MainCategory $main, ?SubCategory $sub = null, ?Supplier $supplier = null, array $attributes = []): Product
{
    return Product::create($attributes + [
        'name' => "Item {$code}",
        'sku' => $code,
        'barcode' => $code,
        'main_category_id' => $main->id,
        'sub_category_id' => $sub?->id,
        'supplier_id' => $supplier?->id,
        'base_unit_id' => UnitOfMeasure::where('code', 'EACH')->value('id'),
    ]);
}

it('continues the sub category\'s series from its highest number anywhere in the shop', function (): void {
    inHouseProduct('VGW10', $this->gifts, $this->mugs);
    inHouseProduct('VGW11', $this->gifts, $this->mugs);

    // One running count per series, whatever category a code went to.
    $porcelain = MainCategory::create(['name' => 'Porcelain Item', 'sort_code' => 'PORCE', 'department_id' => $this->department->id, 'is_active' => true]);
    inHouseProduct('VGW12', $porcelain);

    expect(app(InHouseBarcodes::class)->suggest($this->gifts->id, $this->mugs->id))->toBe('VGW13');
});

it('takes the series this supplier\'s products in the sub category carry, then the sub category\'s, then the main category\'s', function (): void {
    inHouseProduct('VGW10', $this->gifts, $this->mugs, $this->rado);
    inHouseProduct('VGW11', $this->gifts, $this->mugs, $this->rado);
    inHouseProduct('VGR20', $this->gifts, $this->mugs, $this->gehansa);

    $barcodes = app(InHouseBarcodes::class);

    expect($barcodes->suggest($this->gifts->id, $this->mugs->id, $this->gehansa->id))->toBe('VGR21')
        ->and($barcodes->suggest($this->gifts->id, $this->mugs->id, $this->rado->id))->toBe('VGW12')
        // No supplier yet, or a new one: the sub category's most used series.
        ->and($barcodes->suggest($this->gifts->id, $this->mugs->id))->toBe('VGW12')
        ->and($barcodes->suggest($this->gifts->id, $this->mugs->id, inHouseSupplier('New Supplier')->id))->toBe('VGW12')
        // A sub category with no codes of its own yet: the main category's,
        // this supplier's first.
        ->and($barcodes->suggest($this->gifts->id, $this->vases->id))->toBe('VGW12')
        ->and($barcodes->suggest($this->gifts->id, $this->vases->id, $this->gehansa->id))->toBe('VGR21');
});

it('counts every code a scan can land on - a deleted product\'s, a SKU, a pack\'s - however it is written', function (): void {
    $next = fn (): ?string => app(InHouseBarcodes::class)->suggest($this->gifts->id, $this->mugs->id);

    inHouseProduct('VGW1', $this->gifts, $this->mugs);
    inHouseProduct('VGW2', $this->gifts, $this->mugs)->delete();
    expect($next())->toBe('VGW3');

    // A SKU, in lower case, on a product scanned by its maker's barcode.
    $boxed = inHouseProduct('vgw3', $this->gifts, attributes: ['barcode' => '4792154291507']);
    expect($next())->toBe('VGW4');

    // A carton's own barcode, spaced and zero-padded - and the next code is
    // written the way the one it follows is.
    $box = UnitOfMeasure::firstOrCreate(['code' => 'BOX'], ['name' => 'Box', 'is_active' => true, 'sort_order' => 2]);
    ProductUnit::create(['product_id' => $boxed->id, 'unit_id' => $box->id, 'conversion_factor' => 12, 'barcode' => 'VGW 04']);
    expect($next())->toBe('VGW 05');
});

it('continues where the series has got to, not from a lone code far above it', function (): void {
    foreach (['VGW1', 'VGW2', 'VGW3', 'VGW102034'] as $code) {
        inHouseProduct($code, $this->gifts, $this->mugs);
    }

    $barcodes = app(InHouseBarcodes::class);
    expect($barcodes->suggest($this->gifts->id, $this->mugs->id))->toBe('VGW4');

    // Two codes up there are a new run of numbers, and the series goes on from it.
    inHouseProduct('VGW5000', $this->gifts, $this->mugs);
    inHouseProduct('VGW5001', $this->gifts, $this->mugs);

    expect($barcodes->suggest($this->gifts->id, $this->mugs->id))->toBe('VGW5002');
});

it('spaces and zero-pads a code like the one it follows', function (): void {
    $tailoring = MainCategory::create(['name' => 'Tailoring Goods', 'sort_code' => 'TAILO', 'department_id' => $this->department->id, 'is_active' => true]);
    $embroidery = SubCategory::create(['main_category_id' => $tailoring->id, 'department_id' => $this->department->id, 'name' => 'Embroidery Treads', 'sort_code' => 'EMBRO', 'is_active' => true]);
    $cotton = SubCategory::create(['main_category_id' => $tailoring->id, 'department_id' => $this->department->id, 'name' => 'Cotton Tread', 'sort_code' => 'COTTO', 'is_active' => true]);

    inHouseProduct('ET05435', $tailoring, $embroidery);
    inHouseProduct('ET05436', $tailoring, $embroidery);
    inHouseProduct('CT 1219', $tailoring, $cotton);
    inHouseProduct('CT 1220', $tailoring, $cotton);

    $barcodes = app(InHouseBarcodes::class);

    expect($barcodes->suggest($tailoring->id, $embroidery->id))->toBe('ET05437')
        ->and($barcodes->suggest($tailoring->id, $cotton->id))->toBe('CT 1221');
});

it('finds no series in makers\' barcodes, generated SKUs or printed labels', function (): void {
    inHouseProduct('4792154291507', $this->gifts, $this->mugs);
    inHouseProduct('GIFTR-MUG-001', $this->gifts, $this->mugs);
    inHouseProduct('LBL-00000012', $this->gifts, $this->mugs);

    expect(app(InHouseBarcodes::class)->suggest($this->gifts->id, $this->mugs->id))->toBeNull();
});

it('keeps each shop\'s series to itself', function (): void {
    inHouseProduct('VGW10', $this->gifts, $this->mugs);

    $other = Tenant::create(['name' => 'Other Shop', 'slug' => 'other-shop-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    $theirs = app(CurrentContext::class)->runForTenant($other, function (): int {
        $main = MainCategory::create(['name' => 'Gift Range', 'sort_code' => 'GIFTR', 'is_active' => true]);
        inHouseProduct('VGW900', $main, attributes: ['base_unit_id' => $this->unit->id]);

        return $main->id;
    });

    expect(app(InHouseBarcodes::class)->suggest($this->gifts->id, $this->mugs->id))->toBe('VGW11')
        ->and(app(CurrentContext::class)->runForTenant($other, fn (): ?string => app(InHouseBarcodes::class)->suggest($theirs)))->toBe('VGW901');
});

it('shows the next code as the barcode placeholder and gives it to a product saved without one', function (): void {
    $this->actingAs(userWithPermissions('isms_products.access', 'isms_products.create', 'isms_suppliers.access'));

    inHouseProduct('VGW10', $this->gifts, $this->mugs, $this->rado);
    inHouseProduct('VGW11', $this->gifts, $this->mugs, $this->rado);

    $form = fn (string $name): array => [
        'name' => $name,
        'department_id' => $this->department->id,
        'main_category_id' => $this->gifts->id,
        'sub_category_id' => $this->mugs->id,
        'supplier_id' => $this->rado->id,
        'base_unit_id' => $this->unit->id,
    ];

    Livewire::test(CreateProduct::class)
        ->assertSchemaComponentExists('barcode', null, fn (TextInput $field): bool => $field->getPlaceholder() === null)
        ->fillForm($form('Printed mug'))
        ->assertSchemaComponentExists('barcode', null, fn (TextInput $field): bool => $field->getPlaceholder() === 'VGW12')
        ->call('create')
        ->assertHasNoFormErrors();

    // The next one gets the next code; the SKU is still the category's own.
    Livewire::test(CreateProduct::class)->fillForm($form('Plain mug'))->call('create')->assertHasNoFormErrors();

    // A scanned maker's barcode is kept as it is.
    Livewire::test(CreateProduct::class)->fillForm([...$form('Branded mug'), 'barcode' => '4792154291507'])->call('create')->assertHasNoFormErrors();

    expect(Product::where('name', 'Printed mug')->value('barcode'))->toBe('VGW12')
        ->and(Product::where('name', 'Printed mug')->value('sku'))->toBe('GIFTR-MUG-001')
        ->and(Product::where('name', 'Plain mug')->value('barcode'))->toBe('VGW13')
        ->and(Product::where('name', 'Branded mug')->value('barcode'))->toBe('4792154291507');
});

it('shows the SKU-to-be as the placeholder when the category has no series yet, and saves it as the barcode', function (): void {
    $this->actingAs(userWithPermissions('isms_products.access', 'isms_products.create'));

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Glass vase',
            'department_id' => $this->department->id,
            'main_category_id' => $this->gifts->id,
            'sub_category_id' => $this->vases->id,
            'base_unit_id' => $this->unit->id,
        ])
        ->assertSchemaComponentExists('barcode', null, fn (TextInput $field): bool => $field->getPlaceholder() === 'GIFTR-VASE-001')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::where('name', 'Glass vase')->value('barcode'))->toBe('GIFTR-VASE-001');
});
