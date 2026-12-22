<?php

use App\Filament\Resources\PackagingProductResource;
use App\Filament\Resources\PackagingProductResource\Pages\CreatePackagingProduct;
use App\Filament\Resources\PackagingProductResource\Pages\EditPackagingProduct;
use App\Filament\Resources\PackagingProductResource\Pages\ListPackagingProducts;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Database\Seeders\SystemCategorySeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * The split between the ordinary catalog and "Packaging & Add-ons": the same
 * underlying Product row, but a packaging item is created/edited only on its
 * own simplified page (no image, no barcode) and never appears — for listing,
 * creating, or editing — on the ordinary Products screen. See ProductResource
 * and PackagingProductResource's docblocks for the reasoning.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    (new SystemCategorySeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function pkgResUser(): User
{
    return userWithPermissions('isms_products.access', 'isms_products.create', 'isms_products.edit', 'isms_products.delete');
}

function pkgResUnit(): UnitOfMeasure
{
    return UnitOfMeasure::firstOrCreate(['code' => 'EACH'], ['name' => 'Each', 'is_active' => true, 'sort_order' => 1]);
}

function pkgResCategory(): MainCategory
{
    return MainCategory::packaging() ?? throw new RuntimeException('System packaging category missing.');
}

function pkgResSubCategory(): SubCategory
{
    return SubCategory::where('main_category_id', pkgResCategory()->id)->firstOrFail();
}

function pkgResOrdinaryMain(): MainCategory
{
    return MainCategory::firstOrCreate(['sort_code' => 'JWL'], ['name' => 'Jewellery', 'is_active' => true]);
}

// ── Creating a packaging item ───────────────────────────────────────────────

it('creates a packaging product filed under the system category automatically', function (): void {
    $this->actingAs(pkgResUser());

    Livewire::test(CreatePackagingProduct::class)
        ->fillForm([
            'name' => 'Small Shopping Bag',
            'sub_category_id' => pkgResSubCategory()->id,
            'base_unit_id' => pkgResUnit()->id,
            'sale_price' => 2,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Small Shopping Bag')->firstOrFail();
    expect($product->main_category_id)->toBe(pkgResCategory()->id)
        ->and($product->sku)->not->toBeEmpty()
        // The record still gets a barcode value (auto = SKU, same as an
        // ordinary product) — the page just never shows it.
        ->and($product->barcode)->toBe($product->sku);

    expect(AuditLogModel::where('action', 'product.created')->where('subject_id', $product->id)->exists())->toBeTrue();
});

it('cannot be filed under any category other than packaging, even by a crafted request', function (): void {
    $this->actingAs(pkgResUser());

    $component = Livewire::test(CreatePackagingProduct::class)->fillForm([
        'name' => 'Sneaky Item',
        'sub_category_id' => pkgResSubCategory()->id,
        'base_unit_id' => pkgResUnit()->id,
        'sale_price' => 2,
    ]);

    // The hidden field defaults correctly, but confirm the form has no live
    // control that could ever be pointed elsewhere: setting it directly and
    // submitting still lands on the packaging category, because the page
    // hard-codes it rather than trusting client state.
    $component->set('data.main_category_id', pkgResOrdinaryMain()->id);
    $component->call('create')->assertHasNoFormErrors();

    // mutateFormDataBeforeCreate reads main_category_id from form data to
    // resolve the SKU category — this only holds if the Hidden field's own
    // dehydrated value, not a tampered one, ends up in $data. Confirm the
    // stored row is packaging regardless of what was poked into Livewire state.
    $product = Product::where('name', 'Sneaky Item')->sole();
    expect($product->main_category_id)->toBe(pkgResCategory()->id);
});

it('rejects a type that does not belong to the packaging category', function (): void {
    $this->actingAs(pkgResUser());
    $foreignSub = SubCategory::create([
        'main_category_id' => pkgResOrdinaryMain()->id, 'name' => 'Rings', 'sort_code' => 'RING', 'is_active' => true,
    ]);

    Livewire::test(CreatePackagingProduct::class)
        ->fillForm([
            'name' => 'Bad Row',
            'sub_category_id' => $foreignSub->id,
            'base_unit_id' => pkgResUnit()->id,
            'sale_price' => 2,
        ])
        ->call('create')
        ->assertHasFormErrors(['sub_category_id']);
});

it('has no image or barcode field on the form', function (): void {
    $this->actingAs(pkgResUser());

    $form = Livewire::test(CreatePackagingProduct::class)->instance()->form;

    expect($form->getComponent('image_url'))->toBeNull()
        ->and($form->getComponent('barcode'))->toBeNull();
});

// ── Editing ──────────────────────────────────────────────────────────────

it('edits a packaging product and audits the change', function (): void {
    $this->actingAs(pkgResUser());
    $bag = Product::create([
        'name' => 'Medium Bag', 'sku' => 'PKG-MED', 'main_category_id' => pkgResCategory()->id,
        'sub_category_id' => pkgResSubCategory()->id, 'base_unit_id' => pkgResUnit()->id,
        'sale_price' => 5, 'is_active' => true,
    ]);

    // Price is a property of the receipt lot now, so the packaging form no
    // longer carries sale_price — editing another field still audits.
    Livewire::test(EditPackagingProduct::class, ['record' => $bag->getRouteKey()])
        ->fillForm(['name' => 'Medium Bag XL'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($bag->refresh()->name)->toBe('Medium Bag XL');
    expect(AuditLogModel::where('action', 'product.updated')->where('subject_id', $bag->id)->exists())->toBeTrue();
});

// ── Kept out of the ordinary Products screen ────────────────────────────────

it('never lists a packaging product on the ordinary Products screen', function (): void {
    $this->actingAs(pkgResUser());
    $bag = Product::create([
        'name' => 'Large Bag', 'sku' => 'PKG-LRG', 'main_category_id' => pkgResCategory()->id,
        'sub_category_id' => pkgResSubCategory()->id, 'base_unit_id' => pkgResUnit()->id,
        'sale_price' => 10, 'is_active' => true,
    ]);
    $cola = Product::create([
        'name' => 'Cola', 'sku' => 'BEV-001', 'main_category_id' => pkgResOrdinaryMain()->id,
        'base_unit_id' => pkgResUnit()->id, 'sale_price' => 250, 'is_active' => true,
    ]);

    Livewire::test(ListProducts::class)
        ->assertCanSeeTableRecords([$cola])
        ->assertCanNotSeeTableRecords([$bag]);
});

it('404s a direct link to a packaging product\'s edit page under the ordinary Products resource', function (): void {
    $this->actingAs(pkgResUser());
    $bag = Product::create([
        'name' => 'Direct Link Bag', 'sku' => 'PKG-DIRECT', 'main_category_id' => pkgResCategory()->id,
        'sub_category_id' => pkgResSubCategory()->id, 'base_unit_id' => pkgResUnit()->id,
        'sale_price' => 10, 'is_active' => true,
    ]);

    expect(ProductResource::getEloquentQuery()->whereKey($bag->id)->exists())->toBeFalse();

    $path = parse_url(ProductResource::getUrl('edit', ['record' => $bag]), PHP_URL_PATH);
    $this->get(tenantUrl($path))->assertNotFound();
});

it('never offers the packaging category in the ordinary product form\'s category picker', function (): void {
    $this->actingAs(pkgResUser());

    $options = Livewire::test(CreateProduct::class)->instance()
        ->form->getComponent('main_category_id')->getOptions();

    expect($options)->not->toHaveKey((string) pkgResCategory()->id);
});

it('does not offer the packaging category as an ordinary Products filter option', function (): void {
    $this->actingAs(pkgResUser());
    Product::create([
        'name' => 'Filter Bag', 'sku' => 'PKG-FLT', 'main_category_id' => pkgResCategory()->id,
        'sub_category_id' => pkgResSubCategory()->id, 'base_unit_id' => pkgResUnit()->id,
        'sale_price' => 10, 'is_active' => true,
    ]);

    $filter = Livewire::test(ListProducts::class)->instance()
        ->getTable()->getFilter('main_category_id');

    expect($filter->getOptions())->not->toHaveKey((string) pkgResCategory()->id);
});

// ── Kept out of the packaging screen (the other direction) ─────────────────

it('never lists an ordinary product on the packaging screen', function (): void {
    $this->actingAs(pkgResUser());
    $bag = Product::create([
        'name' => 'Only Bag', 'sku' => 'PKG-ONLY', 'main_category_id' => pkgResCategory()->id,
        'sub_category_id' => pkgResSubCategory()->id, 'base_unit_id' => pkgResUnit()->id,
        'sale_price' => 10, 'is_active' => true,
    ]);
    $cola = Product::create([
        'name' => 'Not Packaging Cola', 'sku' => 'BEV-002', 'main_category_id' => pkgResOrdinaryMain()->id,
        'base_unit_id' => pkgResUnit()->id, 'sale_price' => 250, 'is_active' => true,
    ]);

    Livewire::test(ListPackagingProducts::class)
        ->assertCanSeeTableRecords([$bag])
        ->assertCanNotSeeTableRecords([$cola]);
});

it('404s a direct link to an ordinary product\'s edit page under the packaging resource', function (): void {
    $this->actingAs(pkgResUser());
    $cola = Product::create([
        'name' => 'Fenced Cola', 'sku' => 'BEV-003', 'main_category_id' => pkgResOrdinaryMain()->id,
        'base_unit_id' => pkgResUnit()->id, 'sale_price' => 250, 'is_active' => true,
    ]);

    $path = parse_url(PackagingProductResource::getUrl('edit', ['record' => $cola]), PHP_URL_PATH);
    $this->get(tenantUrl($path))->assertNotFound();
});

// ── Permissions: same module as Products, not a separate gate ──────────────

it('is reachable by the same isms_products permissions Products uses, no extra grant needed', function (): void {
    $user = userWithPermissions('isms_products.access', 'isms_products.create');
    $this->actingAs($user);

    expect(PackagingProductResource::canViewAny())->toBeTrue()
        ->and(PackagingProductResource::canCreate())->toBeTrue();
});

it('denies packaging management to a user without isms_products permissions, same as Products', function (): void {
    $this->actingAs(userWithPermissions());

    expect(PackagingProductResource::canViewAny())->toBeFalse();
});
