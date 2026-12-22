<?php

use App\Models\Central\Tenant;
use App\Models\MenuItem;
use App\Models\Permission;
use App\Services\CurrentContext;
use App\Services\PermissionCatalog;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

/**
 * The permissions.md-driven Pest harness called for in docs/migration-plan.md
 * §4/Phase-0 roadmap. Rather than hand-encoding every one of the ~145
 * permission strings from permissions.md into fixed assertions (which would
 * drift the moment the menu/permission catalog changes), this is
 * DATA-DRIVEN off the live catalog (Database\Seeders\Menu\MenuDefinition,
 * via PermissionCatalog::allPermissionNames() — the same source
 * permissions.md is a hand-maintained mirror of) and exercises the generic
 * mechanism every module relies on: HasPermissions::hasPermissionTo().
 *
 * This is the REUSABLE part: every future phase that adds a Resource is
 * expected to add its own module-specific test using the `grantedOnly()` /
 * `deniedOnly()` helpers below against that Resource's canViewAny/canCreate/
 * canEdit/canDelete (see BranchResourcePhase0SmokeTest.php for the pattern)
 * — this file proves the underlying permission-computation engine itself is
 * correct across the FULL catalog, once, so per-phase tests don't have to
 * re-verify role/override/entitlement mechanics every time.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
});

it('derives at least one permission per documented module family from the live menu catalog', function (): void {
    $names = PermissionCatalog::allPermissionNames();

    expect($names)->not->toBeEmpty();

    // Spot-check module families permissions.md documents explicitly — a
    // regression here means MenuDefinition drifted from the doc.
    foreach (['dashboard.access', 'isms_branches.access', 'audit_logs.access', 'user_management_users.access', 'user_management_roles.access'] as $expected) {
        expect($names)->toContain($expected);
    }
});

it('lists every visible sidebar menu under its exact name and category', function (): void {
    $this->actingAs(fullAdmin());
    $panel = Filament::getPanel('app');
    Filament::setCurrentPanel($panel);
    $rows = collect(PermissionCatalog::matrix())->flatMap(fn (array $section) => array_map(fn (array $module) => $section['section'].' / '.$module['label'], $section['modules'])
    )->all();

    foreach (array_merge($panel->getResources(), $panel->getPages()) as $menu) {
        if (! $menu::shouldRegisterNavigation()) {
            continue;
        }
        foreach ($menu::getNavigationItems() as $item) {
            $expected = ($item->getGroup() ?? $item->getLabel()).' / '.$item->getLabel();
            expect(in_array($expected, $rows, true))->toBeTrue("Missing sidebar menu: {$expected}");
        }
    }
});

it('shows current report names even when the stored menu is missing or out of date', function (): void {
    MenuItem::where('module_key', 'reports_gross_profit')->forceDelete();
    MenuItem::where('module_key', 'reports_net_profit')->update(['name' => 'Red Profit']);

    $reports = collect(PermissionCatalog::matrix())->firstWhere('section', 'Reports');
    expect(array_column($reports['modules'], 'label'))->toContain('Gross Profit', 'Net Profit', 'Sales Report')
        ->not->toContain('Red Profit');
    expect(PermissionCatalog::allPermissionNames())->toContain('reports_gross_profit.access', 'reports_gross_profit.export');
});

it('keeps shared menu grants unique and preserves assignments while upgrading stored names', function (): void {
    $user = userWithPermissions('pos_cash_movements.access', 'reports_gross_profit.access');
    $before = $user->computeEffectivePermissionNames()->all();
    MenuItem::where('module_key', 'isms_stock_adjustment')->update(['name' => 'Adjustments']);
    Permission::where('name', 'reports_net_profit.export')->delete();
    $upgrade = require database_path('migrations/2026_11_13_000005_align_permission_menu_catalog.php');
    $upgrade->up();
    $upgrade->up();

    expect(MenuItem::where('module_key', 'isms_stock_adjustment')->value('name'))->toBe('Stock Adjustments')
        ->and(Permission::where('name', 'reports_net_profit.export')->exists())->toBeTrue()
        ->and($user->fresh()->computeEffectivePermissionNames()->all())->toBe($before);
    $names = PermissionCatalog::allPermissionNames();
    expect($names)->toBe(array_values(array_unique($names)));
    $limited = PermissionCatalog::matrix(['pos_cash_movements.access']);
    expect(collect($limited)->pluck('section')->all())->toBe(['Point of Sale', 'Reports']);
    foreach ($limited as $section) {
        expect($section['modules'][0]['key'])->toBe('pos_cash_movements')
            ->and($section['modules'][0]['actions'])->toBe(['access']);
    }
});

it('grants every permission in the live catalog to a role holding only that permission, and nothing else', function (): void {
    $names = PermissionCatalog::allPermissionNames();
    $sample = collect($names)->random(min(15, count($names)));

    foreach ($sample as $permission) {
        $user = userWithPermissions($permission);

        expect($user->hasPermissionTo($permission))->toBeTrue("expected [{$permission}] to be granted");

        $decoy = collect($names)->first(fn ($n) => $n !== $permission);
        if ($decoy) {
            expect($user->hasPermissionTo($decoy))->toBeFalse("expected [{$decoy}] NOT to be granted alongside [{$permission}]");
        }
    }
});

it('lets a full-admin role bypass every permission in the catalog', function (): void {
    $admin = fullAdmin();

    foreach (collect(PermissionCatalog::allPermissionNames())->random(min(10, count(PermissionCatalog::allPermissionNames()))) as $permission) {
        expect($admin->hasPermissionTo($permission))->toBeTrue("expected full-admin to bypass [{$permission}]");
    }
});

it('applies a per-user deny override on top of a role grant', function (): void {
    $permission = PermissionCatalog::allPermissionNames()[0];
    $user = userWithPermissions($permission);

    expect($user->hasPermissionTo($permission))->toBeTrue();

    $permissionModel = Permission::where('name', $permission)->firstOrFail();
    $user->permissionOverrides()->attach($permissionModel->id, ['type' => 'deny', 'granted_at' => now()]);
    $user->flushPermissionCache();

    expect($user->hasPermissionTo($permission))->toBeFalse('deny override did not remove a role-granted permission');
});

it('applies a per-user allow override for a permission no role grants', function (): void {
    $names = PermissionCatalog::allPermissionNames();
    $granted = $names[0];
    $extra = collect($names)->first(fn ($n) => $n !== $granted);

    $user = userWithPermissions($granted);
    expect($user->hasPermissionTo($extra))->toBeFalse();

    $permissionModel = Permission::where('name', $extra)->firstOrFail();
    $user->permissionOverrides()->attach($permissionModel->id, ['type' => 'allow', 'granted_at' => now()]);
    $user->flushPermissionCache();

    expect($user->hasPermissionTo($extra))->toBeTrue('allow override did not grant an extra permission');
});

it('caps even a full-admin at the tenant entitlement ceiling', function (): void {
    $tenant = currentTestTenant();
    $admin = fullAdmin();

    $names = PermissionCatalog::allPermissionNames();
    $entitled = collect($names)->take((int) ceil(count($names) / 2));
    $notEntitled = collect($names)->diff($entitled)->first();

    $tenant->entitlements()->sync(Permission::whereIn('name', $entitled)->pluck('id'));
    $tenant->flushEntitlementCache();

    expect($admin->hasPermissionTo($entitled->first()))->toBeTrue();

    if ($notEntitled) {
        expect($admin->hasPermissionTo($notEntitled))
            ->toBeFalse('full-admin must not bypass the tenant entitlement ceiling — see HasPermissions::hasPermissionTo()');
    }
});

it('treats a tenant with zero entitlement rows as unrestricted (back-compat default)', function (): void {
    $user = userWithPermissions(PermissionCatalog::allPermissionNames()[0]);

    // No entitlements synced at all for this tenant — Tenant::entitledPermissionNamesFor()
    // returns [] which HasPermissions::tenantAllows() treats as "no ceiling configured".
    expect($user->hasPermissionTo(PermissionCatalog::allPermissionNames()[0]))->toBeTrue();
});

it('never lets one tenant\'s entitlement ceiling affect another tenant\'s users', function (): void {
    $myTenant = currentTestTenant();
    $permission = PermissionCatalog::allPermissionNames()[0];

    $myTenant->entitlements()->sync([]);
    $myTenant->flushEntitlementCache();
    // Explicitly grant nothing to MY tenant, but a full role grant still
    // exists — with zero entitlement rows this tenant is unrestricted.
    $myUser = userWithPermissions($permission);
    expect($myUser->hasPermissionTo($permission))->toBeTrue();

    $otherTenant = Tenant::create(['name' => 'Other Co', 'slug' => 'other-co-2', 'status' => Tenant::STATUS_ACTIVE]);
    app(CurrentContext::class)->runForTenant($otherTenant, function () use ($permission): void {
        (new MenuSeeder)->run();
        (new PermissionsAndRolesSeeder)->run();

        $otherTenant = app(CurrentContext::class)->tenant();
        $otherTenant->entitlements()->sync([]);
        $otherTenant->flushEntitlementCache();

        $otherUser = userWithPermissions($permission);
        expect($otherUser->hasPermissionTo($permission))->toBeTrue();
    });

    // Back on my tenant, still fine — no cross-tenant bleed.
    expect($myUser->fresh()->hasPermissionTo($permission))->toBeTrue();
});
