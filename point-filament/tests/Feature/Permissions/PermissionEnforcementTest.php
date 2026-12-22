<?php

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Widgets\InvoiceTotalsOverview;
use App\Filament\Widgets\SalesOrderTotalsOverview;
use App\Models\Inventory\Grn;
use App\Models\Lookups\GrnStatus;
use App\Models\Permission;
use App\Models\Sales\Invoice;
use App\Services\PermissionCatalog;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

/**
 * Catalog ↔ enforcement consistency. PermissionCatalogTest proves the permission
 * *engine* is correct; this file proves the app's ~30 Resources are wired to it
 * correctly, in both directions:
 *
 *   - nothing is gated on a permission the catalog cannot grant (a check on a
 *     name MenuDefinition never declares can never pass, so the action is dead
 *     for every non-full-admin — silently, because full admins bypass the whole
 *     layer and are usually who tests and demos run as);
 *   - nothing sensitive is left ungated (an action with no `->visible()` /
 *     `->authorize()` is reachable by anyone who can open the page).
 *
 * Both are asserted by reflection over every Resource rather than by listing
 * them, so a new Resource is covered the day it is added.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

/**
 * @return array<int, class-string>
 */
function resourceClassesUsing(string $trait): array
{
    $classes = [];

    foreach (glob(app_path('Filament/Resources/*.php')) as $file) {
        $class = 'App\\Filament\\Resources\\'.basename($file, '.php');

        if (class_exists($class) && ! (new ReflectionClass($class))->isAbstract() && in_array($trait, class_uses_recursive($class), true)) {
            $classes[] = $class;
        }
    }

    sort($classes);

    return $classes;
}

/**
 * The Resources that actually put an export in front of a user.
 *
 * HasStandardTableFeatures is two things in one: the table ergonomics every
 * listing shares (standardTableDefaults/standardRecordUrl) and the export
 * machinery. Most Resources take it for the former only — they never call
 * standardExportActions(), so their canExport() is a trait method for a verb
 * the Resource never exposes, exactly the case the sweep below skips for
 * canCreate/canView/canEdit. The trait's contract is that a Resource which
 * exports declares an $exporter, so that is the signal used here.
 *
 * @return array<int, class-string>
 */
function resourceClassesThatExport(): array
{
    return array_values(array_filter(
        resourceClassesUsing(HasStandardTableFeatures::class),
        fn (string $resource): bool => property_exists($resource, 'exporter'),
    ));
}

it('never gates a reachable resource page on a permission the catalog cannot grant', function (): void {
    // Holds literally every permission the platform defines, but is NOT a full
    // admin — so nothing is bypassed and every check below has to resolve
    // through a real, grantable permission name. A check against a name
    // MenuDefinition does not declare can never pass for anyone, which is
    // invisible in practice because full admins skip the layer entirely.
    //
    // Scoped to the pages each Resource actually registers (its own getPages(),
    // not a guess): a trait method for a verb the Resource never exposes is
    // simply unused, and the modules that are list-only on purpose should not
    // have to carry catalog verbs nothing reads.
    $this->actingAs(userWithPermissions(...PermissionCatalog::allPermissionNames()));

    $failures = [];

    foreach (resourceClassesUsing(HasModulePermissions::class) as $resource) {
        $model = $resource::getModel();
        $record = new $model;
        // Draft GRNs are editable; use an eligible state when checking that
        // the permission catalog can grant access to the edit page.
        if ($record instanceof Grn) {
            $record->grn_status_id = GrnStatus::DRAFT;
        }
        $pages = array_keys($resource::getPages());

        $checks = ['canViewAny' => fn (): bool => $resource::canViewAny()];

        if (in_array('create', $pages, true)) {
            $checks['canCreate'] = fn (): bool => $resource::canCreate();
        }
        if (in_array('view', $pages, true)) {
            $checks['canView'] = fn (): bool => $resource::canView($record);
        }
        if (in_array('edit', $pages, true)) {
            $checks['canEdit'] = fn (): bool => $resource::canEdit($record);
        }
        if (in_array($resource, resourceClassesThatExport(), true)) {
            $checks['canExport'] = fn (): bool => $resource::canExport();
        }

        foreach ($checks as $name => $check) {
            if (! $check()) {
                $failures[] = class_basename($resource)."::{$name}()";
            }
        }
    }

    expect($failures)->toBe([], 'These stay false for a user holding the ENTIRE catalog, so they are gated on a permission no one can ever be granted: '.implode(', ', $failures));
});

it('never gates a custom page on a permission the catalog cannot grant', function (): void {
    // The Resource sweep above misses custom Pages (POS, every report,
    // Settings), which is where this last slipped through: the three placeholder
    // reports were moved off `dashboard.access` onto modules of their own
    // (`reports_expenses`, `reports_profit_loss`) without
    // those modules being added to MenuDefinition, so all three 403'd for
    // everybody and vanished from the menu permanently.
    $this->actingAs(userWithPermissions(...PermissionCatalog::allPermissionNames()));

    $failures = [];

    foreach (Filament::getPanel('app')->getPages() as $page) {
        if (! $page::canAccess()) {
            $failures[] = class_basename($page);
        }
    }

    expect($failures)->toBe([], 'These pages stay unreachable for a user holding the ENTIRE catalog: '.implode(', ', $failures));
});

it('gates every table export behind a permission', function (): void {
    // Bulk data extraction is a different capability from reading a listing, so
    // a user with no permissions at all must not be able to export. Before this
    // was enforced, the shared export trait carried no check whatsoever and the
    // two modules that did define an `export` permission only applied it to
    // their own hand-rolled CSV button, leaving Excel and PDF wide open.
    $resources = resourceClassesThatExport();
    expect($resources)->not->toBeEmpty();

    $this->actingAs(userWithPermissions());

    $ungated = [];
    foreach ($resources as $resource) {
        if ($resource::canExport()) {
            $ungated[] = class_basename($resource);
        }
    }

    expect($ungated)->toBe([], 'Exports reachable with no permissions at all: '.implode(', ', $ungated));
});

it('lets a permitted user export', function (): void {
    $this->actingAs(userWithPermissions(...PermissionCatalog::allPermissionNames()));

    foreach (resourceClassesThatExport() as $resource) {
        expect($resource::canExport())->toBeTrue(class_basename($resource).'::canExport()');
    }
});

it('declares no permission the app never checks for the print action', function (): void {
    // `isms_invoices.print` is granted to the seeded Sales Person role, so it
    // has to actually gate something.
    expect(PermissionCatalog::allPermissionNames())->toContain('isms_invoices.print');

    // The two modules that declared a `print` action with no printable document
    // behind it are gone, so an administrator can no longer grant a permission
    // that does nothing.
    expect(PermissionCatalog::allPermissionNames())
        ->not->toContain('isms_returns.print')
        ->not->toContain('isms_credit_notes.print');
});

/**
 * canPrint() only reads `created_by` off the record, so an unsaved model keeps
 * these tests on the authorization rule instead of on invoice construction.
 */
function invoiceCreatedBy(?int $userId): Invoice
{
    return (new Invoice)->forceFill(['created_by' => $userId]);
}

it('requires isms_invoices.print to print an invoice', function (): void {
    $viewer = userWithPermissions('isms_invoices.access', 'isms_invoices.view', 'isms_invoices.view_all');
    $printer = userWithPermissions('isms_invoices.access', 'isms_invoices.view', 'isms_invoices.view_all', 'isms_invoices.print');

    $this->actingAs($viewer);
    expect(InvoiceResource::canPrint(invoiceCreatedBy($viewer->getKey())))->toBeFalse();

    $this->actingAs($printer);
    expect(InvoiceResource::canPrint(invoiceCreatedBy($printer->getKey())))->toBeTrue();
});

it('lets a POS cashier print the receipt for their own sale without invoice permissions', function (): void {
    // A register user who can take the money must be able to hand over the
    // receipt. The print route used to require `isms_invoices.view`, which
    // POS-only roles deliberately do not hold, so checkout succeeded and then
    // produced no receipt at all.
    $cashier = userWithPermissions('pos.access', 'pos.checkout');
    $this->actingAs($cashier);

    expect(InvoiceResource::canPrint(invoiceCreatedBy($cashier->getKey())))->toBeTrue();
    expect(InvoiceResource::canPrint(invoiceCreatedBy(null)))->toBeFalse();
});

it('hides permissions outside the tenant entitlement ceiling from the permission editors', function (): void {
    // A permission the landlord has not entitled the tenant to is refused for
    // everyone in that tenant, full admins included. Offering it in a role or
    // user editor advertises access that can never take effect, so the pickers
    // render the entitled matrix rather than the whole catalog.
    $tenant = currentTestTenant();
    $names = PermissionCatalog::allPermissionNames();
    $entitled = collect($names)->take((int) ceil(count($names) / 2))->values();
    $excluded = collect($names)->diff($entitled)->values();

    $tenant->entitlements()->sync(Permission::whereIn('name', $entitled)->pluck('id'));
    $tenant->flushEntitlementCache();

    $this->actingAs(fullAdmin());

    $rendered = [];
    foreach (PermissionCatalog::entitledMatrix() as $section) {
        foreach ($section['modules'] as $module) {
            foreach ($module['actions'] as $action) {
                $rendered[] = "{$module['key']}.{$action}";
            }
        }
    }

    expect(array_intersect($rendered, $excluded->all()))->toBe([]);
    expect(array_diff($entitled->all(), $rendered))->toBe([]);
});

it('renders the whole catalog when no entitlement ceiling is configured', function (): void {
    $this->actingAs(fullAdmin());

    $rendered = [];
    foreach (PermissionCatalog::entitledMatrix() as $section) {
        foreach ($section['modules'] as $module) {
            foreach ($module['actions'] as $action) {
                $rendered[] = "{$module['key']}.{$action}";
            }
        }
    }

    $rendered = array_values(array_unique($rendered));
    sort($rendered);
    $all = PermissionCatalog::allPermissionNames();
    sort($all);

    expect($rendered)->toBe($all);
});

it('hides the dashboard money widgets from users without the underlying module', function (): void {
    $this->actingAs(userWithPermissions('dashboard.access'));
    expect(InvoiceTotalsOverview::canView())->toBeFalse();
    expect(SalesOrderTotalsOverview::canView())->toBeFalse();

    $this->actingAs(userWithPermissions('dashboard.access', 'isms_invoices.access'));
    expect(InvoiceTotalsOverview::canView())->toBeTrue();
    expect(SalesOrderTotalsOverview::canView())->toBeFalse();

    $this->actingAs(userWithPermissions('dashboard.access', 'isms_sales_orders.access'));
    expect(SalesOrderTotalsOverview::canView())->toBeTrue();
});
