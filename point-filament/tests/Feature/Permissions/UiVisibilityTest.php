<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\PackagingProductResource;
use App\Filament\Resources\ProductResource;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\PermissionCatalog;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

/**
 * A permission the user does not hold must leave NO TRACE in the interface — not
 * a menu entry, not a button, not a disabled button with a tooltip. Blocking the
 * request server-side is necessary but not sufficient: an administrator
 * configuring a role has to be able to trust that what a user can see is what a
 * user can do.
 *
 * Note the assertions are `DoesNotExist` rather than `Hidden`. Filament drops an
 * unauthorized action from the component altogether rather than rendering it
 * hidden, so non-existence is both the accurate assertion and the stronger one —
 * `Hidden` would still pass for an action that reached the page and was styled
 * away. These run against rendered output and Filament's own action resolution
 * rather than reading the gating code, so they hold regardless of how any
 * individual Resource implements its checks.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

/**
 * Every resource in the tenant panel that has a list page, mapped to the
 * absolute URL its navigation entry points at — which is exactly the string a
 * rendered sidebar link contains.
 *
 * @return array<class-string, string>
 */
function tenantResourceIndexUrls(): array
{
    $urls = [];

    foreach (Filament::getPanel('app')->getResources() as $resource) {
        if ($resource::hasPage('index')) {
            $urls[$resource] = $resource::getUrl('index');
        }
    }

    // Custom Pages carry navigation entries of their own (POS, every report,
    // Settings) and have to disappear on the same terms as a Resource.
    foreach (Filament::getPanel('app')->getPages() as $page) {
        $urls[$page] = $page::getUrl();
    }

    return $urls;
}

/**
 * @param  array<int, class-string>  $except
 * @return array<int, string>
 */
function modulesLinkedIn(string $html, array $except = []): array
{
    $leaked = [];

    foreach (tenantResourceIndexUrls() as $resource => $url) {
        if (in_array($resource, $except, true)) {
            continue;
        }

        if (str_contains($html, 'href="'.$url.'"')) {
            $leaked[] = class_basename($resource);
        }
    }

    sort($leaked);

    return $leaked;
}

function aProduct(): Product
{
    $category = MainCategory::firstOrCreate(
        ['sort_code' => 'GEN'],
        ['name' => 'General', 'is_active' => true],
    );

    return Product::create([
        'name' => 'Widget',
        'sku' => 'GEN-WID-'.fake()->unique()->numerify('###'),
        'main_category_id' => $category->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'sale_price' => 100,
        'is_active' => true,
    ]);
}

it('leaves no trace of any module in the navigation for a user with only dashboard access', function (): void {
    $this->actingAs(userWithPermissions('dashboard.access'));

    $html = $this->get(tenantUrl('/app'))->assertOk()->getContent();

    // Dashboard itself is the one thing this user holds.
    expect(modulesLinkedIn($html, except: [Dashboard::class]))->toBe([]);
});

it('renders no module links at all for a user with no permissions', function (): void {
    $this->actingAs(userWithPermissions());

    $html = $this->get(tenantUrl('/app'))->getContent();

    expect(modulesLinkedIn($html))->toBe([]);
});

it('adds only the granted module to the navigation', function (): void {
    $this->actingAs(userWithPermissions('dashboard.access', 'isms_products.access'));

    $html = $this->get(tenantUrl('/app'))->assertOk()->getContent();

    expect($html)->toContain('href="'.ProductResource::getUrl('index').'"');

    // PackagingProductResource is deliberately part of the same `isms_products`
    // module, so it appears with it; nothing else may.
    expect(modulesLinkedIn($html, except: [
        Dashboard::class,
        ProductResource::class,
        PackagingProductResource::class,
    ]))->toBe([]);
});

/**
 * What a user would actually see on the products listing, named by the button
 * they would click. Asserted against the rendered page rather than Filament's
 * in-memory action objects: an action can exist on the component and still never
 * reach the DOM, and it is the DOM that this requirement is about.
 *
 * @return array<int, string>
 */
function buttonsOnProductListing(string ...$permissions): array
{
    $product = aProduct();
    test()->actingAs(userWithPermissions(...$permissions));

    $html = test()->get(tenantUrl('/app/products'))->assertOk()->getContent();

    // Row actions render several different ways: Edit is a link to the edit
    // page, Delete is the product card's own Livewire method call (Products
    // uses a hand-rolled card grid, not Filament's table recordActions, so
    // there is no `mountAction('delete'` to match here), Export/Export PDF
    // are Filament actions — each matched on its own real marker.
    $markers = [
        'New product' => 'New product',
        'Edit' => '/app/products/'.$product->getRouteKey().'/edit',
        'Delete' => 'deleteProduct('.$product->getKey().')',
        'Export' => "mountAction('export'",
        'Export PDF' => 'exportPdf',
    ];

    $visible = [];
    foreach ($markers as $label => $needle) {
        if (str_contains($html, $needle)) {
            $visible[] = $label;
        }
    }

    return $visible;
}

it('shows no action button on a listing a user may only read', function (): void {
    expect(buttonsOnProductListing('isms_products.access'))->toBe([]);
});

it('shows each action button only once its own permission is granted', function (): void {
    expect(buttonsOnProductListing('isms_products.access', 'isms_products.create'))->toBe(['New product']);
    expect(buttonsOnProductListing('isms_products.access', 'isms_products.edit'))->toBe(['Edit']);
    expect(buttonsOnProductListing('isms_products.access', 'isms_products.delete'))->toBe(['Delete']);
});

it('shows both export buttons only with the export permission', function (): void {
    // Excel/CSV and PDF both come from HasStandardTableFeatures. Neither carried
    // any permission check at all before, so anyone who could open a listing
    // could download the whole table.
    expect(buttonsOnProductListing('isms_products.access'))->not->toContain('Export');
    expect(buttonsOnProductListing('isms_products.access', 'isms_products.export'))
        ->toBe(['Export', 'Export PDF']);
});

it('never disables an unauthorized action instead of hiding it', function (): void {
    // Filament renders a DISABLED action with a tooltip rather than removing it
    // as soon as authorizationTooltip()/authorizationNotification() is set. That
    // is the one way an action can leave a visible trace while being unusable,
    // so nothing in the app may opt into it.
    $offenders = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Filament')));
    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        if (preg_match('/->authorization(Tooltip|Notification)\(/', file_get_contents($file->getPathname()))) {
            $offenders[] = $file->getFilename();
        }
    }

    expect($offenders)->toBe([], 'These would render a visible-but-disabled action: '.implode(', ', $offenders));
});

it('keeps every permission in the catalog reachable from the permission picker', function (): void {
    // The pickers render from PermissionCatalog::matrix(); allPermissionNames()
    // is the flat projection of the same structure. If they diverge, a
    // permission could exist and be enforced yet be impossible to grant.
    $fromMatrix = [];
    foreach (PermissionCatalog::matrix() as $section) {
        foreach ($section['modules'] as $module) {
            foreach ($module['actions'] as $action) {
                $fromMatrix[] = "{$module['key']}.{$action}";
            }
        }
    }

    $fromMatrix = array_values(array_unique($fromMatrix));
    sort($fromMatrix);
    $flat = PermissionCatalog::allPermissionNames();
    sort($flat);

    expect($fromMatrix)->toBe($flat);
});
