<?php

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\Storage\TenantStorage;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Editing a product must never silently drop the image it already had.
 *
 * The file lives on the platform R2 bucket (written through TenantStorage), a
 * different origin from the app — so the edit form does not bind an upload
 * widget to the stored path at all. It shows the current image as a plain
 * <img> and offers an always-empty upload control plus an explicit remove
 * toggle, which is why "saved without touching the image" and "removed the
 * image" are now two different payloads instead of one empty field.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function imageEditor(): User
{
    return userWithPermissions('isms_products.access', 'isms_products.create', 'isms_products.edit');
}

function productWithImage(string $path): Product
{
    $unit = UnitOfMeasure::firstOrCreate(['code' => 'EACH'], ['name' => 'Each', 'is_active' => true, 'sort_order' => 1]);
    $main = MainCategory::create(['name' => 'Cat '.uniqid(), 'sort_code' => 'C'.random_int(10, 99), 'is_active' => true]);

    return Product::create([
        'name' => 'Imaged Product',
        'sku' => 'IMG-'.uniqid(),
        'main_category_id' => $main->id,
        'base_unit_id' => $unit->id,
        'is_active' => true,
        'vat_rate' => 0,
        'image_url' => $path,
    ]);
}

it('shows the existing image without handing it to the upload widget', function (): void {
    $this->actingAs(imageEditor());

    $this->mock(TenantStorage::class, function ($mock): void {
        $mock->shouldReceive('resolveUrl')->andReturn('https://pub-test.r2.dev/existing.png');
    });

    $path = 'tenants/'.currentTestTenant()->id.'/products/existing.png';
    $product = productWithImage($path);

    $component = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertFormFieldExists('image_upload')
        // The image is rendered as a plain <img>, which the browser can load
        // cross-origin; the upload control must NOT be seeded with it, or
        // FilePond fetches the bucket URL and spins forever on the CORS block.
        ->assertSee('https://pub-test.r2.dev/existing.png');

    expect($component->get('data.image_upload'))->toBeEmpty();
});

it('preserves the existing image when saving an unrelated change', function (): void {
    $this->actingAs(imageEditor());

    $path = 'tenants/'.currentTestTenant()->id.'/products/existing.png';
    $product = productWithImage($path);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->fillForm(['name' => 'Renamed Product'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(DB::table('products')->where('id', $product->id)->value('image_url'))->toBe($path)
        ->and($product->fresh()->name)->toBe('Renamed Product');
});

it('replaces the image when a new one is uploaded, and drops the old file', function (): void {
    $this->actingAs(imageEditor());

    $path = 'tenants/'.currentTestTenant()->id.'/products/existing.png';
    $product = productWithImage($path);

    $this->mock(TenantStorage::class, function ($mock) use ($path): void {
        $mock->shouldReceive('putFile')->once()->andReturn('tenants/1/products/replacement.jpg');
        $mock->shouldReceive('resolveUrl')->andReturn('https://pub-test.r2.dev/x.png');
        // The superseded file is unreferenced once the new path is committed.
        $mock->shouldReceive('delete')->once()->with($path)->andReturnTrue();
    });

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->fillForm(['image_upload' => UploadedFile::fake()->image('replacement.jpg')])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(DB::table('products')->where('id', $product->id)->value('image_url'))
        ->toBe('tenants/1/products/replacement.jpg');
});

it('clears the image only when the operator explicitly removes it', function (): void {
    $this->actingAs(imageEditor());

    $path = 'tenants/'.currentTestTenant()->id.'/products/existing.png';
    $product = productWithImage($path);

    $this->mock(TenantStorage::class, function ($mock) use ($path): void {
        $mock->shouldReceive('resolveUrl')->andReturn('https://pub-test.r2.dev/x.png');
        $mock->shouldReceive('delete')->once()->with($path)->andReturnTrue();
    });

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->fillForm(['remove_image' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(DB::table('products')->where('id', $product->id)->value('image_url'))->toBeNull();
});
