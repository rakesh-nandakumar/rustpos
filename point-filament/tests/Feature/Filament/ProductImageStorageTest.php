<?php

use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductBundle;
use App\Models\Central\StorageSetting;
use App\Models\Lookups\UnitOfMeasure;
use Illuminate\Support\Facades\DB;

/**
 * What goes in <img src> for a product or bundle image.
 *
 * The `image_url` column holds a storage PATH, so the file lives on the
 * platform's R2 bucket and the raw column value is not loadable from the
 * tenant's own origin. Everything that renders an image must go through
 * `image_display_url` ({@see HasStoredImage}).
 */
function configuredBucket(string $publicUrl = 'https://pub-test.r2.dev'): void
{
    StorageSetting::writeConfig([
        'bucket' => 'vellix-point',
        'region' => 'auto',
        'endpoint' => 'https://account.r2.cloudflarestorage.com',
        'url' => $publicUrl,
        'key' => 'k',
        'secret' => 's',
    ], null);
}

function imageProduct(string $imageUrl): Product
{
    $unit = UnitOfMeasure::firstOrCreate(
        ['code' => 'EACH'],
        ['name' => 'Each', 'is_active' => true, 'sort_order' => 1],
    );

    return Product::create([
        'name' => 'Widget '.uniqid(),
        'sku' => 'WID-'.uniqid(),
        'sale_price' => 10,
        'vat_rate' => 0,
        'main_category_id' => MainCategory::create([
            'name' => 'Cat '.uniqid(), 'sort_code' => 'C'.random_int(10, 99), 'is_active' => true,
        ])->id,
        'base_unit_id' => $unit->id,
        'is_active' => true,
        'image_url' => $imageUrl,
    ]);
}

it('renders a product image from the bucket, not the app origin', function (): void {
    configuredBucket();

    $path = 'tenants/'.currentTestTenant()->id.'/products/widget.png';
    $product = imageProduct($path);

    // The column is left exactly as stored — this is what survives a bucket
    // or public-URL change.
    expect(DB::table('products')->where('id', $product->id)->value('image_url'))->toBe($path);

    expect($product->fresh()->image_display_url)
        ->toBe('https://pub-test.r2.dev/'.$path);
});

it('renders a bundle image from the bucket too', function (): void {
    configuredBucket();

    $path = 'tenants/'.currentTestTenant()->id.'/products/combo.png';

    $bundle = ProductBundle::create([
        'name' => 'Combo', 'sku' => 'CMB-'.uniqid(), 'sale_price' => 20,
        'is_active' => true, 'image_url' => $path,
    ]);

    expect($bundle->fresh()->image_display_url)->toBe('https://pub-test.r2.dev/'.$path);
});

it('picks up a changed public URL immediately, without touching the stored row', function (): void {
    configuredBucket();

    $path = 'tenants/'.currentTestTenant()->id.'/products/widget.png';
    $product = imageProduct($path);

    expect($product->fresh()->image_display_url)->toStartWith('https://pub-test.r2.dev/');

    // Every tenant shares the one platform configuration — changing it changes
    // what every already-stored path resolves to, immediately.
    configuredBucket('https://pub-second.r2.dev');

    expect(Product::find($product->id)->image_display_url)->toBe('https://pub-second.r2.dev/'.$path)
        ->and(DB::table('products')->where('id', $product->id)->value('image_url'))->toBe($path);
});

it('keeps rendering the shapes older rows stored before storage was switchable', function (): void {
    configuredBucket();

    // A path that lost its leading slash, the double-prefix bug, an absolute
    // URL, and a root-relative one — none of these are storage paths, so none
    // may be re-pointed at the bucket.
    expect(Product::resolveStoredImage('storage/products/old.jpg'))->toBe('/storage/products/old.jpg')
        ->and(Product::resolveStoredImage('/storage//storage/products/old.jpg'))->toBe('/storage/products/old.jpg')
        ->and(Product::resolveStoredImage('https://cdn.example.com/x.png'))->toBe('https://cdn.example.com/x.png')
        ->and(Product::resolveStoredImage('/images/leo-lanka-impex-logo.png'))->toBe('/images/leo-lanka-impex-logo.png')
        ->and(Product::resolveStoredImage(null))->toBeNull()
        ->and(Product::resolveStoredImage('  '))->toBeNull();
});

it('degrades to null rather than throwing when storage is not configured', function (): void {
    // No StorageSetting row and no CLOUDFLARE_R2_* env — resolveUrl() must not
    // take down the page that asked for an image.
    config()->set('filesystems.disks.r2', ['key' => null, 'bucket' => null]);

    expect(Product::resolveStoredImage('tenants/1/products/widget.png'))->toBeNull();
});
