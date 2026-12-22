<?php

use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\AuditLog as AuditLogModel;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Department;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\BatchService;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Services\ProductBarcodes;
use App\Support\Quantity;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Database\Seeders\SystemCategorySeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 2 (docs/migration-plan.md) — ported from ProductController. Covers
 * SKU generation, sub-category/main-category consistency, active stock
 * display, and attribute sync.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function catalogUser(): User
{
    return userWithPermissions('isms_products.access', 'isms_products.create', 'isms_products.edit');
}

function baseUnit(): UnitOfMeasure
{
    return UnitOfMeasure::firstOrCreate(['code' => 'EACH'], ['name' => 'Each', 'is_active' => true, 'sort_order' => 1]);
}

it('generates a category-scoped SKU on create and audits it', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $unit = baseUnit();

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Gold Ring',
            'main_category_id' => $main->id,
            'base_unit_id' => $unit->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Gold Ring')->firstOrFail();
    expect($product->sku)->toBe('JWL-GEN-001');
    expect(AuditLogModel::where('action', 'product.created')->where('subject_id', $product->id)->exists())->toBeTrue();
});

it('does not reuse a SKU retained by a product moved to another category', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);
    $softDrinks = SubCategory::create(['main_category_id' => $main->id, 'name' => 'Soft Drinks', 'sort_code' => 'SOFT', 'is_active' => true]);
    $legacyCategory = SubCategory::create(['main_category_id' => $main->id, 'name' => 'Legacy', 'sort_code' => 'LEG', 'is_active' => true]);
    $unit = baseUnit();

    // This models a product whose category changed after creation. Its SKU is
    // intentionally stable, so its current category must not hide it from
    // the BEV-SOFT sequence.
    Product::create([
        'name' => 'Moved Soft Drink',
        'sku' => 'BEV-SOFT-248',
        'main_category_id' => $main->id,
        'sub_category_id' => $legacyCategory->id,
        'base_unit_id' => $unit->id,
    ]);

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'New Soft Drink',
            'main_category_id' => $main->id,
            'sub_category_id' => $softDrinks->id,
            'base_unit_id' => $unit->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::where('name', 'New Soft Drink')->firstOrFail()->sku)->toBe('BEV-SOFT-249');
});

it('increments SKU sequences numerically after 999', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);
    $unit = baseUnit();

    Product::create([
        'name' => 'Existing 999',
        'sku' => 'BEV-GEN-999',
        'main_category_id' => $main->id,
        'base_unit_id' => $unit->id,
    ]);
    Product::create([
        'name' => 'Existing 1000',
        'sku' => 'BEV-GEN-1000',
        'main_category_id' => $main->id,
        'base_unit_id' => $unit->id,
    ]);

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'New Beverage',
            'main_category_id' => $main->id,
            'base_unit_id' => $unit->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::where('name', 'New Beverage')->firstOrFail()->sku)->toBe('BEV-GEN-1001');
});

/**
 * Regression: the barcode TextInput had no ->unique() rule, so scanning a
 * barcode already on file for the tenant reached MySQL raw as an unhandled
 * UniqueConstraintViolationException (products_tenant_id_barcode_unique)
 * instead of a normal form validation error.
 */
it('rejects a duplicate barcode within the tenant as a form error, not a database exception', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);
    $unit = baseUnit();

    Product::create([
        'name' => 'Existing Cola',
        'sku' => 'BEV-'.uniqid(),
        'barcode' => '4792154291507',
        'main_category_id' => $main->id,
        'base_unit_id' => $unit->id,
        'sale_price' => 100,
    ]);

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'New Cola',
            'barcode' => '4792154291507',
            'main_category_id' => $main->id,
            'base_unit_id' => $unit->id,
        ])
        ->call('create')
        ->assertHasFormErrors(['barcode']);
});

/**
 * "This barcode is already used" with no such product anywhere in the item
 * master. The Products list hides deleted products by default (and Packaging &
 * Add-ons has a screen of its own), yet a deleted product kept its barcode and
 * blocked it for every other product — in the form AND at the database.
 */
it('lets a new product take a barcode that only a deleted product still holds', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);
    $unit = baseUnit();

    $gone = Product::create([
        'name' => 'Discontinued Cola',
        'sku' => 'BEV-GEN-900',
        'barcode' => '4792154291507',
        'main_category_id' => $main->id,
        'base_unit_id' => $unit->id,
    ]);
    $gone->delete();

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'New Cola',
            'barcode' => '4792154291507',
            'main_category_id' => $main->id,
            'base_unit_id' => $unit->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::where('name', 'New Cola')->firstOrFail()->barcode)->toBe('4792154291507');

    // The deleted product still exists (it can be restored) — it just no
    // longer owns the code, and the release is on the audit trail.
    expect(Product::withTrashed()->findOrFail($gone->id)->barcode)->toBeNull();
    expect(AuditLogModel::where('action', 'product.barcode_released')->where('subject_id', $gone->id)->exists())->toBeTrue();
});

it('lets an edited product take a barcode that only a deleted product still holds', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);
    $unit = baseUnit();

    $gone = Product::create(['name' => 'Old Cola', 'sku' => 'BEV-GEN-901', 'barcode' => '5000000000017', 'main_category_id' => $main->id, 'base_unit_id' => $unit->id]);
    $gone->delete();
    $keep = Product::create(['name' => 'Cola', 'sku' => 'BEV-GEN-902', 'barcode' => '5000000000024', 'main_category_id' => $main->id, 'base_unit_id' => $unit->id]);

    Livewire::test(EditProduct::class, ['record' => $keep->getKey()])
        ->fillForm(['barcode' => '5000000000017'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($keep->refresh()->barcode)->toBe('5000000000017');
    expect(Product::withTrashed()->findOrFail($gone->id)->barcode)->toBeNull();
});

it('names the product that really holds a barcode when it refuses it', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);
    $unit = baseUnit();

    // Switched off, not deleted: still hidden by the list's Active filter in
    // some views, and still the real owner of the code.
    Product::create([
        'name' => 'Parked Cola', 'sku' => 'BEV-GEN-910', 'barcode' => '6000000000011',
        'main_category_id' => $main->id, 'base_unit_id' => $unit->id, 'is_active' => false,
    ]);

    $component = Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Another Cola', 'barcode' => '6000000000011',
            'main_category_id' => $main->id, 'base_unit_id' => $unit->id,
        ])
        ->call('create')
        ->assertHasFormErrors(['barcode']);

    $message = $component->errors()->first('data.barcode');

    expect($message)->toContain('Parked Cola')->toContain('BEV-GEN-910')->toContain('inactive');
    expect(Product::where('name', 'Another Cola')->exists())->toBeFalse();
});

it('says so when the barcode belongs to a Packaging & Add-ons item, which the Products list never shows', function (): void {
    (new SystemCategorySeeder)->run();
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);
    $unit = baseUnit();
    $packaging = MainCategory::packaging();

    Product::create([
        'name' => 'Gift Bag', 'sku' => 'PKG-GEN-001', 'barcode' => 'PKG-GEN-001',
        'main_category_id' => $packaging->id, 'base_unit_id' => $unit->id,
    ]);

    $component = Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Cola', 'barcode' => 'PKG-GEN-001',
            'main_category_id' => $main->id, 'base_unit_id' => $unit->id,
        ])
        ->call('create')
        ->assertHasFormErrors(['barcode']);

    expect($component->errors()->first('data.barcode'))->toContain('Gift Bag')->toContain('Packaging & Add-ons');
});

it('gives a restored product a barcode again when its own was taken while it was deleted', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);
    $unit = baseUnit();

    $first = Product::create(['name' => 'First', 'sku' => 'BEV-GEN-920', 'barcode' => '7000000000019', 'main_category_id' => $main->id, 'base_unit_id' => $unit->id]);
    $first->delete();
    $second = Product::create(['name' => 'Second', 'sku' => 'BEV-GEN-921', 'barcode' => '7000000000019', 'main_category_id' => $main->id, 'base_unit_id' => $unit->id]);

    $first->restore();

    // Two live products never share a code: the one that took it keeps it, the
    // restored one falls back to its own SKU, which is what a new product gets.
    expect($second->refresh()->barcode)->toBe('7000000000019');
    expect($first->refresh()->barcode)->toBe('BEV-GEN-920');
});

it('keeps a deleted product\'s barcode until somebody actually needs it, so a plain restore is lossless', function (): void {
    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);

    $product = Product::create(['name' => 'Cola', 'sku' => 'BEV-GEN-930', 'barcode' => '8000000000012', 'main_category_id' => $main->id, 'base_unit_id' => baseUnit()->id]);
    $product->delete();
    $product->restore();

    expect($product->refresh()->barcode)->toBe('8000000000012');
});

it('trims a scanned barcode and stores a blank one as none, then falls back to the SKU on create', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);
    $unit = baseUnit();

    Livewire::test(CreateProduct::class)
        ->fillForm(['name' => 'Scanned', 'barcode' => "  9000000000015 \n", 'main_category_id' => $main->id, 'base_unit_id' => $unit->id])
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::test(CreateProduct::class)
        ->fillForm(['name' => 'Blank', 'barcode' => '   ', 'main_category_id' => $main->id, 'base_unit_id' => $unit->id])
        ->call('create')
        ->assertHasNoFormErrors();

    $blank = Product::where('name', 'Blank')->firstOrFail();

    expect(Product::where('name', 'Scanned')->firstOrFail()->barcode)->toBe('9000000000015');
    expect($blank->barcode)->toBe($blank->sku);
});

it('leaves the auto barcode empty rather than failing when the SKU is already another product\'s barcode', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);
    $unit = baseUnit();

    // A custom barcode that happens to be the very SKU the next product is about to get.
    Product::create(['name' => 'Odd One', 'sku' => 'ODD-1', 'barcode' => 'BEV-GEN-001', 'main_category_id' => $main->id, 'base_unit_id' => $unit->id]);

    Livewire::test(CreateProduct::class)
        ->fillForm(['name' => 'Next', 'main_category_id' => $main->id, 'base_unit_id' => $unit->id])
        ->call('create')
        ->assertHasNoFormErrors();

    $next = Product::where('name', 'Next')->firstOrFail();

    expect($next->sku)->toBe('BEV-GEN-001');
    expect($next->barcode)->toBeNull();
});

it('only ever lets go of barcodes within its own tenant', function (): void {
    $main = MainCategory::create(['name' => 'Beverages', 'sort_code' => 'BEV', 'is_active' => true]);
    $unit = baseUnit();

    // Another business keeps a deleted product on the very same code. Barcodes
    // are unique per tenant, so the two never conflict - and one tenant taking
    // a code must not reach into the other's records.
    $other = Tenant::create([
        'name' => 'Other Shop',
        'slug' => 'other-shop-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);

    $otherProductId = app(CurrentContext::class)->runForTenant($other, function () use ($main, $unit): int {
        $product = Product::create(['name' => 'Their Cola', 'sku' => 'THEIR-1', 'barcode' => '4444444444441', 'main_category_id' => $main->id, 'base_unit_id' => $unit->id]);
        $product->delete();

        return $product->id;
    });

    $mine = Product::create(['name' => 'My Cola', 'sku' => 'MINE-1', 'barcode' => '4444444444441', 'main_category_id' => $main->id, 'base_unit_id' => $unit->id]);

    expect($mine->refresh()->barcode)->toBe('4444444444441');
    expect(app(CurrentContext::class)->runForTenant($other, fn () => Product::withTrashed()->findOrFail($otherProductId)->barcode))->toBe('4444444444441');
    expect(AuditLogModel::where('action', 'product.barcode_released')->count())->toBe(0);

    // ... and a live product in the other tenant is not a conflict here either.
    $theirs = app(CurrentContext::class)->runForTenant($other, fn () => Product::create(['name' => 'Their Live Cola', 'sku' => 'THEIR-2', 'barcode' => '4444444444442', 'main_category_id' => $main->id, 'base_unit_id' => $unit->id]));
    expect($theirs->exists)->toBeTrue()
        ->and(app(ProductBarcodes::class)->holder('4444444444442'))->toBeNull();
});

it('requires a sub category when the chosen main category has one', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    SubCategory::create(['main_category_id' => $main->id, 'name' => 'Rings', 'sort_code' => 'RING', 'is_active' => true]);

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Gold Ring',
            'main_category_id' => $main->id,
            'base_unit_id' => baseUnit()->id,
        ])
        ->call('create')
        ->assertHasFormErrors(['sub_category_id']);
});

it('rejects a sub category that belongs to a different main category', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $otherMain = MainCategory::create(['name' => 'Watches', 'sort_code' => 'WATCH', 'is_active' => true]);
    $foreignSub = SubCategory::create(['main_category_id' => $otherMain->id, 'name' => 'Smart', 'sort_code' => 'SMART', 'is_active' => true]);

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Gold Ring',
            'main_category_id' => $main->id,
            'sub_category_id' => $foreignSub->id,
            'base_unit_id' => baseUnit()->id,
        ])
        ->call('create')
        ->assertHasFormErrors(['sub_category_id']);
});

it('syncs attributes wholesale on create', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Gold Ring',
            'main_category_id' => $main->id,
            'base_unit_id' => baseUnit()->id,
            'attributes' => [
                ['key' => 'Purity', 'value' => '22K'],
                ['key' => 'Weight', 'value' => '5g'],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Gold Ring')->firstOrFail();
    expect($product->attributes()->pluck('value', 'key')->all())->toBe(['Purity' => '22K', 'Weight' => '5g']);
});

it('prefills tenant default attributes on create without changing existing products', function (): void {
    $this->actingAs(catalogUser());
    setTenantSettings(['pos_default_product_attributes' => [['key' => 'Color'], ['key' => 'Size']]]);
    $department = Department::create(['name' => 'Footwear', 'is_active' => true]);
    $main = MainCategory::create(['name' => 'Shoes', 'sort_code' => 'SHO', 'department_id' => $department->id, 'is_active' => true]);

    $form = Livewire::test(CreateProduct::class);
    $sections = collect($form->instance()->getSchema('form')->getComponents());
    $sectionHeadings = $sections
        ->map(fn ($section) => $section->getHeading())
        ->all();

    $attributesSection = $sections->first(fn ($section) => $section->getHeading() === 'Attributes');

    expect(array_slice($sectionHeadings, 0, 2))->toBe(['Details', 'Attributes'])
        ->and($sectionHeadings[array_key_last($sectionHeadings)])->toBe('Image & description')
        ->and($attributesSection->getColumnSpan('default'))->toBe('full');

    expect(array_values($form->get('data.attributes')))->toBe([
        ['key' => 'Color', 'value' => null],
        ['key' => 'Size', 'value' => null],
    ]);

    $form->fillForm([
        'name' => 'Shoe',
        'department_id' => $department->id,
        'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id,
        'attributes' => [
            ['key' => 'Color', 'value' => 'Blue'],
            ['key' => 'Material', 'value' => 'Leather'],
        ],
    ])->call('create')->assertHasNoFormErrors();

    $product = Product::where('name', 'Shoe')->firstOrFail();
    expect($product->attributes()->pluck('value', 'key')->all())->toBe(['Color' => 'Blue', 'Material' => 'Leather']);

    Livewire::test(CreateProduct::class)
        ->set('data.name', 'Unspecified shoe')
        ->set('data.department_id', $department->id)
        ->set('data.main_category_id', $main->id)
        ->set('data.base_unit_id', baseUnit()->id)
        ->call('create')
        ->assertHasNoFormErrors();
    expect(Product::where('name', 'Unspecified shoe')->firstOrFail()->attributes()->pluck('value', 'key')->all())
        ->toBe(['Color' => null, 'Size' => null]);

    setTenantSettings(['pos_default_product_attributes' => [['key' => 'Brand']]]);
    $edit = Livewire::test(EditProduct::class, ['record' => $product->getKey()]);
    expect(array_values($edit->get('data.attributes')))->toBe([
        ['key' => 'Color', 'value' => 'Blue'],
        ['key' => 'Material', 'value' => 'Leather'],
    ]);
    expect(array_values(Livewire::test(CreateProduct::class)->get('data.attributes')))->toBe([
        ['key' => 'Brand', 'value' => null],
    ]);
});

it('does not prefill another tenant default attributes', function (): void {
    $this->actingAs(catalogUser());
    setTenantSettings(['pos_default_product_attributes' => [['key' => 'Color']]]);
    expect(array_values(Livewire::test(CreateProduct::class)->get('data.attributes')))->toBe([
        ['key' => 'Color', 'value' => null],
    ]);

    testTenant();
    $this->actingAs(catalogUser());
    $form = Livewire::test(CreateProduct::class);

    $sectionHeadings = collect($form->instance()->getSchema('form')->getComponents())
        ->map(fn ($section) => $section->getHeading())
        ->all();

    expect(array_values($form->get('data.attributes')))->toBe([])
        ->and(array_slice($sectionHeadings, -2))
        ->toBe(['Image & description', 'Attributes']);
});

it('hides the inline create-main-category action without isms_main_categories.create', function (): void {
    $this->actingAs(catalogUser());

    $component = Livewire::test(CreateProduct::class);
    $field = $component->instance()->form->getComponent('main_category_id');

    expect($field->getCreateOptionAction()?->isVisible())->toBeFalse();
});

it('renders the product list page for a permitted user', function (): void {
    $this->actingAs(catalogUser());

    $this->get(tenantUrl('/app/products'))->assertOk();
});

it('shows the active stock count on the product edit page', function (): void {
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);
    $user = catalogUser();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $unit = baseUnit();
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => $unit->id, 'sale_price' => 100, 'is_active' => true,
    ]);

    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 7]);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertSee(Quantity::format(7, $unit));
});

it('shows the active stock column on the product list page', function (): void {
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);
    $user = catalogUser();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $unit = baseUnit();
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => $unit->id, 'sale_price' => 100, 'is_active' => true,
    ]);

    BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 7]);

    $this->get(tenantUrl('/app/products'))
        ->assertOk()
        ->assertSee(Quantity::format(7, $unit));
});

/**
 * Seed `$count` products in one category, SKUs numbered so each is unique.
 */
function numberedProducts(int $count): void
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'NUM'], ['name' => 'Numbered', 'is_active' => true]);
    $unit = baseUnit();

    foreach (range(1, $count) as $i) {
        Product::create([
            'name' => "Numbered Product {$i}",
            'sku' => sprintf('NUM-GEN-%03d', $i),
            'main_category_id' => $main->id,
            'base_unit_id' => $unit->id,
            'is_active' => true,
        ]);
    }
}

it('numbers the cards in the product list, so the last number is how many products there are', function (): void {
    $this->actingAs(catalogUser());
    numberedProducts(3);

    $this->get(tenantUrl('/app/products'))
        ->assertOk()
        ->assertSeeHtml('data-row-number="1"')
        ->assertSeeHtml('data-row-number="2"')
        ->assertSeeHtml('data-row-number="3"')
        ->assertDontSeeHtml('data-row-number="4"');
});

it('continues the product numbering across pages instead of restarting at 1', function (): void {
    $this->actingAs(catalogUser());
    numberedProducts(7);

    // Page 1 of 5: cards 1-5.
    Livewire::test(ListProducts::class)
        ->set('tableRecordsPerPage', 5)
        ->assertSeeHtml('data-row-number="1"')
        ->assertSeeHtml('data-row-number="5"')
        ->assertDontSeeHtml('data-row-number="6"')
        // Page 2 carries on from where page 1 stopped: cards 6 and 7.
        ->call('gotoPage', 2)
        ->assertSeeHtml('data-row-number="6"')
        ->assertSeeHtml('data-row-number="7"')
        ->assertDontSeeHtml('data-row-number="1"')
        ->assertDontSeeHtml('data-row-number="5"')
        ->assertDontSeeHtml('data-row-number="8"');
});

it('numbers every product from 1 when the list is shown on a single page', function (): void {
    $this->actingAs(catalogUser());
    numberedProducts(7);

    $page = Livewire::test(ListProducts::class)->set('tableRecordsPerPage', 'all');

    foreach (range(1, 7) as $number) {
        $page->assertSeeHtml('data-row-number="'.$number.'"');
    }

    $page->assertDontSeeHtml('data-row-number="8"');
});

it('numbers the cards of a filtered list from 1, counting only what matches', function (): void {
    $this->actingAs(catalogUser());
    numberedProducts(6);

    // The number is a position in what is on screen, not a stored value: a
    // filter that leaves one product numbers it 1.
    Livewire::test(ListProducts::class)
        ->filterTable('name', ['value' => 'Numbered Product 4'])
        ->assertSeeHtml('data-row-number="1"')
        ->assertDontSeeHtml('data-row-number="2"');
});

it('renders each active lot with its lot-owned price on the product edit page', function (): void {
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);
    $user = catalogUser();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id, 'is_active' => true,
    ]);

    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-A1-001',
        'received_quantity' => 5, 'available_quantity' => 5,
        'sale_price' => 425, 'batch_cost' => 300,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertSee('BATCH-A1-001')
        ->assertSee('425.00');
});

it('shows the latest lot price on the product list page', function (): void {
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);
    $user = catalogUser();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id, 'is_active' => true,
    ]);

    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-A1-001',
        'received_quantity' => 5, 'available_quantity' => 5,
        'sale_price' => 425, 'batch_cost' => 300,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $this->get(tenantUrl('/app/products'))
        ->assertOk()
        ->assertSee('425.00');
});

it('shows the latest price big and the min-max range small for a batch-tracked product with multiple lot prices', function (): void {
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);
    $user = catalogUser();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id, 'is_active' => true, 'is_batch_tracked' => true,
    ]);

    $older = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-A1-001',
        'received_quantity' => 5, 'available_quantity' => 5,
        'sale_price' => 100, 'batch_cost' => 70,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
    $older->forceFill(['created_at' => now()->subDay()])->save();

    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-A1-002',
        'received_quantity' => 5, 'available_quantity' => 5,
        'sale_price' => 150, 'batch_cost' => 90,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $this->get(tenantUrl('/app/products'))
        ->assertOk()
        ->assertSee('150.00')
        ->assertSee('100.00 – 150.00');
});

it('does not show a price when the product has no active stock', function (): void {
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);
    $user = catalogUser();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id, 'is_active' => true,
    ]);

    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-A1-001',
        'received_quantity' => 5, 'available_quantity' => 0,
        'sale_price' => 425, 'batch_cost' => 300,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $this->get(tenantUrl('/app/products'))
        ->assertOk()
        ->assertDontSee('425.00');
});

it('flags a product as serial-tracked from the create form', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Gold Ring',
            'main_category_id' => $main->id,
            'base_unit_id' => baseUnit()->id,
            'is_serial_tracked' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::where('name', 'Gold Ring')->firstOrFail()->is_serial_tracked)->toBeTrue();
});

it('disables the serial-tracked toggle when batch tracking is off', function (): void {
    $this->actingAs(catalogUser());

    Livewire::test(CreateProduct::class)
        ->fillForm(['is_batch_tracked' => false])
        ->assertFormFieldDisabled('is_serial_tracked');
});

it('never saves a product as serial-tracked without batch tracking, however the form was driven', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);

    // A serial number is a fact about one item inside a lot, so it cannot
    // exist without one — enforced server-side too, not just by disabling
    // the toggle, since a crafted request skips the browser entirely.
    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Gold Ring',
            'main_category_id' => $main->id,
            'base_unit_id' => baseUnit()->id,
            'is_batch_tracked' => false,
            'is_serial_tracked' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Gold Ring')->firstOrFail();
    expect($product->is_batch_tracked)->toBeFalse();
    expect($product->is_serial_tracked)->toBeFalse();
});

it('turns serial tracking off when batch tracking is switched off on an existing product', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id, 'is_active' => true,
        'is_batch_tracked' => true, 'is_serial_tracked' => true,
    ]);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->fillForm(['is_batch_tracked' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($product->refresh()->is_batch_tracked)->toBeFalse();
    expect($product->is_serial_tracked)->toBeFalse();
});

it('soft-deletes and restores a product from its card, keeping stock/invoice history resolvable', function (): void {
    $user = userWithPermissions('isms_products.access', 'isms_products.delete');
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Snacks', 'sort_code' => 'SNK', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Chips',
        'sku' => 'SNK-GEN-001',
        'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id,
    ]);

    Livewire::test(ListProducts::class)->call('deleteProduct', $product->id);

    expect($product->refresh()->trashed())->toBeTrue();
    expect(Product::query()->whereKey($product->id)->exists())->toBeFalse();
    expect(AuditLogModel::where('action', 'product.deleted')->where('subject_id', $product->id)->exists())->toBeTrue();

    Livewire::test(ListProducts::class)->call('restoreProduct', $product->id);

    expect($product->refresh()->trashed())->toBeFalse();
    expect(AuditLogModel::where('action', 'product.restored')->where('subject_id', $product->id)->exists())->toBeTrue();
});

it('blocks deleteProduct and restoreProduct without isms_products.delete', function (): void {
    $this->actingAs(catalogUser());

    $main = MainCategory::create(['name' => 'Snacks', 'sort_code' => 'SNK', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Chips',
        'sku' => 'SNK-GEN-001',
        'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id,
    ]);

    Livewire::test(ListProducts::class)->call('deleteProduct', $product->id)->assertForbidden();

    expect($product->refresh()->trashed())->toBeFalse();
});

function catalogUserWithLotToggle(): User
{
    return userWithPermissions(
        'isms_products.access', 'isms_products.create', 'isms_products.edit',
        'inventory_batches.deactivate',
    );
}

it('deactivates a lot with available stock from the product edit page, and audits it', function (): void {
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);
    $user = catalogUserWithLotToggle();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id, 'is_active' => true,
    ]);
    $lot = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-A1-001',
        'received_quantity' => 5, 'available_quantity' => 5, 'sale_price' => 425,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->call('toggleLotStatus', $lot->id);

    $lot->refresh();
    expect($lot->status->code)->toBe(Status::BATCH_INACTIVE);
    // Deactivation is a sellability flag, never a stock movement.
    expect((float) $lot->available_quantity)->toBe(5.0);
    expect(AuditLogModel::where('action', 'batch.deactivated')->where('subject_id', $lot->id)->exists())->toBeTrue();
});

it('reactivates a deactivated lot with available stock from the product edit page, and audits it', function (): void {
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);
    $user = catalogUserWithLotToggle();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id, 'is_active' => true,
    ]);
    $lot = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-A1-001',
        'received_quantity' => 5, 'available_quantity' => 5, 'sale_price' => 425,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_INACTIVE),
    ]);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->call('toggleLotStatus', $lot->id);

    expect($lot->refresh()->status->code)->toBe(Status::BATCH_ACTIVE);
    expect(AuditLogModel::where('action', 'batch.reactivated')->where('subject_id', $lot->id)->exists())->toBeTrue();
});

it('refuses to toggle a lot with no available stock to sell', function (): void {
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);
    $user = catalogUserWithLotToggle();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id, 'is_active' => true,
    ]);
    $lot = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-A1-001',
        'received_quantity' => 5, 'available_quantity' => 0, 'sale_price' => 425,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->call('toggleLotStatus', $lot->id);

    expect($lot->refresh()->status->code)->toBe(Status::BATCH_ACTIVE);
    expect(AuditLogModel::where('action', 'batch.deactivated')->where('subject_id', $lot->id)->exists())->toBeFalse();
});

it('blocks toggleLotStatus without inventory_batches.deactivate', function (): void {
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);
    $user = catalogUser();
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id, 'is_active' => true,
    ]);
    $lot = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-A1-001',
        'received_quantity' => 5, 'available_quantity' => 5, 'sale_price' => 425,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->call('toggleLotStatus', $lot->id)
        ->assertForbidden();

    expect($lot->refresh()->status->code)->toBe(Status::BATCH_ACTIVE);
});

/**
 * A non-batch product's "Selling price" field. The number lives on the
 * unified lot every GRN upserts into (BatchService::upsertUnifiedFromGrn),
 * never on the product row, so these all assert against stock_batches —
 * and against the fact that a receipt still outranks a hand edit.
 */
function unifiedPriceFixture(float $price = 425, bool $batchTracked = false): array
{
    $branch = testBranch();
    app(CurrentContext::class)->setBranch($branch->id);
    $user = catalogUser();
    $user->warehouses()->attach($branch->id);
    test()->actingAs($user);

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id,
        'base_unit_id' => baseUnit()->id, 'is_active' => true, 'is_batch_tracked' => $batchTracked,
    ]);

    $lot = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-A1-001',
        'received_quantity' => 5, 'available_quantity' => 5,
        'sale_price' => $price, 'batch_cost' => 300,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    return [$branch, $user, $product, $lot];
}

it('offers the unified lot price as an editable selling price on a non-batch product', function (): void {
    [, , $product, $lot] = unifiedPriceFixture(425);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertFormFieldExists('unified_sale_price')
        ->assertFormSet(['unified_sale_price' => $lot->sale_price])
        ->fillForm(['unified_sale_price' => 550])
        ->call('save')
        ->assertHasNoFormErrors();

    expect((float) $lot->refresh()->sale_price)->toBe(550.0);

    $audit = AuditLogModel::where('action', 'product.price_updated')->where('subject_id', $product->id)->first();
    expect($audit)->not->toBeNull();
    expect((float) $audit->context['from'])->toBe(425.0);
    expect((float) $audit->context['to'])->toBe(550.0);
    expect($audit->context['lots_repriced'])->toBe(1);
    // A GRN overwrites the same number silently, so this line is the only
    // record that a person chose the price rather than received it.
    expect($audit->description)->toContain('set the selling price of "Gold Ring" to 550');
});

it('never offers a product-wide selling price for a batch-tracked product', function (): void {
    [, , $product, $lot] = unifiedPriceFixture(425, batchTracked: true);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertFormFieldHidden('unified_sale_price');

    // Even reached directly — the field is gone from the form, so a crafted
    // request is the only way here — the per-consignment prices stand.
    expect(fn () => app(BatchService::class)->setUnifiedSalePrice($product, 550))
        ->toThrow(InvalidArgumentException::class);

    expect((float) $lot->refresh()->sale_price)->toBe(425.0);
});

it('hides the selling price for a non-batch product that has never been received', function (): void {
    [, , $product] = unifiedPriceFixture(425);
    $product->lots()->delete();

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertFormFieldHidden('unified_sale_price');
});

it('lets the next GRN overwrite a hand-edited selling price', function (): void {
    [$branch, $user, $product, $lot] = unifiedPriceFixture(425);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->fillForm(['unified_sale_price' => 550])
        ->call('save')
        ->assertHasNoFormErrors();

    expect((float) $lot->refresh()->sale_price)->toBe(550.0);

    // The whole point of the override being unmarked: a receipt does not have
    // to know one happened, and prices the pool exactly as it always does.
    $grn = app(GrnService::class)->create(
        header: ['branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 400, 'sale_price' => 610]],
    );
    app(GrnService::class)->confirm($grn, $user->id);

    expect((float) $lot->refresh()->sale_price)->toBe(610.0);
    // One unified pool, not a second lot beside it.
    expect($product->lots()->count())->toBe(1);
    expect((float) $lot->available_quantity)->toBe(8.0);
});

it('leaves the lot price alone when the selling price is left blank', function (): void {
    [, , $product, $lot] = unifiedPriceFixture(425);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->fillForm(['unified_sale_price' => null, 'name' => 'Gold Ring II'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($product->refresh()->name)->toBe('Gold Ring II');
    expect((float) $lot->refresh()->sale_price)->toBe(425.0);
    expect(AuditLogModel::where('action', 'product.price_updated')->exists())->toBeFalse();
});

it('does not reprice parked lots alongside the active pool', function (): void {
    [$branch, , $product, $lot] = unifiedPriceFixture(425);

    $parked = StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'BATCH-A1-002',
        'received_quantity' => 2, 'available_quantity' => 2, 'sale_price' => 300,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_INACTIVE),
    ]);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->fillForm(['unified_sale_price' => 550])
        ->call('save')
        ->assertHasNoFormErrors();

    expect((float) $lot->refresh()->sale_price)->toBe(550.0);
    expect((float) $parked->refresh()->sale_price)->toBe(300.0);
});
