<?php

use App\Models\Central\TenantSetting;
use App\Support\Pwa\PwaIcons;
use App\Support\Pwa\PwaManifest;
use Illuminate\Support\Facades\File;

/**
 * The installable app (docs/pwa.md): every workspace has its own manifest —
 * its own name, colour, icon and scope — Master Control has one of its own,
 * and the panel pages point at the right one.
 */
function pwaManifestUrl(): string
{
    // "/<slug>/manifest.webmanifest" in path mode; the root of the tenant's
    // own host in subdomain mode.
    return tenantUrl('/manifest.webmanifest');
}

it('serves a workspace manifest named, scoped and coloured for that workspace', function (): void {
    setTenantSettings(TenantSetting::flatten(['branding' => ['app_name' => 'Acme Hardware']]));

    $tenant = currentTestTenant();
    $base = config('tenancy.routing') === 'path' ? '/'.$tenant->slug : '';

    $response = $this->get(pwaManifestUrl())
        ->assertOk()
        ->assertHeader('Content-Type', 'application/manifest+json');

    $manifest = $response->json();

    expect($manifest['name'])->toBe('Acme Hardware')
        ->and($manifest['short_name'])->toBe('Acme')
        ->and($manifest['id'])->toBe($base.'/app')
        ->and($manifest['start_url'])->toEndWith($base.'/app')
        ->and($manifest['scope'])->toEndWith($base.'/')
        ->and(str_starts_with(parse_url($manifest['start_url'], PHP_URL_PATH), parse_url($manifest['scope'], PHP_URL_PATH)))->toBeTrue()
        ->and($manifest['display'])->toBe('standalone')
        ->and($manifest['theme_color'])->toMatch('/^#[0-9a-f]{6}$/')
        ->and($manifest['shortcuts'][0]['url'])->toEndWith($base.'/app/pos');

    // Installability needs a 192px and a 512px icon, and a maskable one for Android.
    $sizes = collect($manifest['icons'])->map(fn (array $icon): string => $icon['sizes'].' '.$icon['purpose']);
    expect($sizes->all())->toContain('192x192 any', '512x512 any', '192x192 maskable', '512x512 maskable');
});

it('uses the platform icons for a workspace without a logo', function (): void {
    $icons = collect($this->get(pwaManifestUrl())->json('icons'));

    expect($icons->pluck('src')->every(fn (string $src): bool => str_contains($src, '/images/pwa/')))->toBeTrue();

    foreach (PwaIcons::VARIANTS as $variant) {
        foreach (PwaIcons::SIZES as $size) {
            expect(public_path(PwaIcons::platformPath($variant, $size)))->toBeFile();
        }
    }
});

it('draws the workspace icon from its logo', function (): void {
    if (! PwaIcons::canRender()) {
        $this->markTestSkipped('GD is not loaded.');
    }

    File::deleteDirectory(storage_path('app/pwa-icons'));
    setTenantSettings(TenantSetting::flatten(['branding' => ['logo_url' => '/images/vellix-point-logo.png']]));

    $src = collect($this->get(pwaManifestUrl())->json('icons'))->firstWhere('sizes', '512x512')['src'];
    expect($src)->toContain('/app-icon/icon-512.png?v=');

    $response = $this->get($src)->assertOk()->assertHeader('Content-Type', 'image/png');

    $size = getimagesizefromstring((string) file_get_contents($response->baseResponse->getFile()->getPathname()));
    expect([$size[0], $size[1]])->toBe([512, 512]);

    File::deleteDirectory(storage_path('app/pwa-icons'));
});

it('falls back to the platform icon when the workspace has no logo to draw', function (): void {
    $this->get(tenantUrl('/app-icon/maskable-192.png'))
        ->assertRedirect(asset('images/pwa/maskable-192.png'));
});

it('404s an icon size it does not draw', function (): void {
    $this->get(tenantUrl('/app-icon/icon-1000.png'))->assertNotFound();
});

it('serves Master Control its own manifest', function (): void {
    if (config('tenancy.routing') !== 'path') {
        $this->markTestSkipped('Path-mode URL shape.');
    }

    asCentral();
    $prefix = '/'.config('tenancy.central_prefix');

    $manifest = $this->get($prefix.'/manifest.webmanifest')->assertOk()->json();

    expect($manifest['short_name'])->toBe('Master Control')
        ->and($manifest['id'])->toBe($prefix)
        ->and(parse_url($manifest['start_url'], PHP_URL_PATH))->toBe($prefix)
        ->and(parse_url($manifest['scope'], PHP_URL_PATH))->toBe($prefix);
});

it('links the manifest and registers the service worker on the sign-in page', function (): void {
    $this->withoutVite()->get(tenantUrl('/app/login'))
        ->assertOk()
        ->assertSee('rel="manifest"', false)
        ->assertSee(pwaManifestUrl(), false)
        ->assertSee('name="theme-color"', false)
        ->assertSee('rel="apple-touch-icon"', false)
        ->assertSee('serviceWorker.register', false)
        ->assertSee('window.VellixPwa', false);
});

it('leaves every page alone when the PWA is switched off', function (): void {
    config(['pwa.enabled' => false]);

    $this->withoutVite()->get(tenantUrl('/app/login'))
        ->assertOk()
        ->assertDontSee('rel="manifest"', false)
        ->assertDontSee('serviceWorker.register', false);
});

it('publishes Android asset links only once an app is configured', function (): void {
    $this->get('/.well-known/assetlinks.json')->assertOk()->assertExactJson([]);

    config([
        'pwa.android.package_names' => ['com.vellix.point'],
        'pwa.android.sha256_cert_fingerprints' => ['AA:BB:CC'],
    ]);

    $this->get('/.well-known/assetlinks.json')
        ->assertOk()
        ->assertExactJson([[
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => 'com.vellix.point',
                'sha256_cert_fingerprints' => ['AA:BB:CC'],
            ],
        ]]);
});

it('turns theme colours into hex for the manifest', function (): void {
    expect(PwaManifest::cssColorToHex('oklch(0.6 0 0)'))->toBe('#808080')
        ->and(PwaManifest::cssColorToHex('oklch(1 0 0)'))->toBe('#ffffff')
        ->and(PwaManifest::cssColorToHex('oklch(0 0 0)'))->toBe('#000000')
        ->and(PwaManifest::cssColorToHex('#1E40AF'))->toBe('#1e40af')
        ->and(PwaManifest::cssColorToHex('rebeccapurple'))->toBeNull();
});
