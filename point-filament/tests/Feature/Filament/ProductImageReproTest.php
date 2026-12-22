<?php

use App\Filament\Resources\ProductResource\Pages\CreateProduct;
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
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Storage::fake('public');
});

function reproUser(): User
{
    return userWithPermissions('isms_products.access', 'isms_products.create', 'isms_products.edit');
}

function reproUnit(): UnitOfMeasure
{
    return UnitOfMeasure::firstOrCreate(['code' => 'EACH'], ['name' => 'Each', 'is_active' => true, 'sort_order' => 1]);
}

it('creates a product when an image is uploaded', function (): void {
    $this->actingAs(reproUser());

    // Every tenant shares one platform R2 bucket now, so the real adapter
    // would make a genuine network call — that round trip belongs to
    // `storage:check`, not a form-submission test. Mock the boundary instead
    // and assert on what the form does with what storage hands back.
    $this->mock(TenantStorage::class, function ($mock): void {
        $mock->shouldReceive('putFile')
            ->once()
            ->andReturn('tenants/1/products/photo.jpg');
    });

    $main = MainCategory::create(['name' => 'Test Cat', 'sort_code' => 'TC', 'is_active' => true]);

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Photo Product',
            'main_category_id' => $main->id,
            'base_unit_id' => reproUnit()->id,
            'sale_price' => 100,
            'image_upload' => UploadedFile::fake()->image('photo.jpg'),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Photo Product')->firstOrFail();
    expect($product->image_url)->toBe('tenants/1/products/photo.jpg');
});

it('auto generates a barcode on create and renders it', function (): void {
    $this->actingAs(reproUser());

    $main = MainCategory::create(['name' => 'Test Cat', 'sort_code' => 'TC', 'is_active' => true]);

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'name' => 'Barcode Product',
            'main_category_id' => $main->id,
            'base_unit_id' => reproUnit()->id,
            'sale_price' => 100,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Barcode Product')->firstOrFail();
    expect($product->barcode)->not->toBeNull();
    expect($product->barcode)->toBe($product->sku);
});

it('serves the product barcode as inline SVG and as a downloadable PNG', function (): void {
    $this->actingAs(reproUser());

    $main = MainCategory::create(['name' => 'Test Cat', 'sort_code' => 'TC', 'is_active' => true]);
    $product = Product::create([
        'name' => 'Tagged Product', 'sku' => 'TAG-001', 'barcode' => 'TAG-001',
        'main_category_id' => $main->id, 'base_unit_id' => reproUnit()->id, 'sale_price' => 100,
    ]);

    $this->get(tenantUrl("/products/{$product->id}/barcode.svg"))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/svg+xml')
        ->assertSee('TAG-001');

    $this->get(tenantUrl("/products/{$product->id}/barcode.png?download=1"))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Content-Disposition', 'attachment; filename="barcode-TAG-001.png"');
});
