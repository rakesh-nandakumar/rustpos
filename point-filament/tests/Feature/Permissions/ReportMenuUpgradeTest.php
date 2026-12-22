<?php

use App\Filament\Pages\Reports\InvoiceOperationsAuditReport;
use App\Filament\Pages\Reports\SalesAnalyticsReport;
use App\Filament\Pages\Reports\StockReorderReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function reportMenuUpgrade(): object
{
    return require database_path('migrations/2026_11_13_180000_backfill_report_menu_permissions.php');
}

it('makes new report menus visible to existing tenants and custom report readers', function (): void {
    $sources = ['reports_sales.access', 'reports_inventory.access', 'reports_purchases.access', 'reports_invoices.access', 'audit_logs.access'];
    $tenant = currentTestTenant();
    $tenant->entitlements()->sync(Permission::whereIn('name', $sources)->pluck('id'));
    $tenant->flushEntitlementCache();
    $admin = fullAdmin();
    $reader = userWithPermissions(...$sources);
    $this->actingAs($admin);

    expect(SalesAnalyticsReport::shouldRegisterNavigation())->toBeFalse()
        ->and(StockReorderReport::shouldRegisterNavigation())->toBeFalse()
        ->and(InvoiceOperationsAuditReport::shouldRegisterNavigation())->toBeFalse();
    // Warm both caches to exercise invalidation during the upgrade.
    $reader->cachedPermissionNames();

    reportMenuUpgrade()->up();
    reportMenuUpgrade()->up();
    $this->artisan('menu:sync')->assertSuccessful();

    foreach ([$admin, $reader] as $user) {
        $this->actingAs($user);
        expect(SalesAnalyticsReport::shouldRegisterNavigation())->toBeTrue()
            ->and(StockReorderReport::shouldRegisterNavigation())->toBeTrue()
            ->and(InvoiceOperationsAuditReport::shouldRegisterNavigation())->toBeTrue();
        foreach (['reports_sales_analytics', 'reports_customer_wise_sales', 'reports_item_discount_wise_sales', 'reports_suppliers', 'reports_stock_reorder', 'reports_invoice_operations_audit'] as $module) {
            expect($user->hasPermissionTo($module.'.access'))->toBeTrue()
                ->and($user->hasPermissionTo($module.'.export'))->toBeFalse();
        }
    }
    expect(DB::table('tenant_permissions')->where('tenant_id', $tenant->id)
        ->where('permission_id', Permission::where('name', 'reports_sales_analytics.access')->value('id'))->count())->toBe(1);
});

it('keeps exports separate and preserves explicit user decisions', function (): void {
    $tenant = currentTestTenant();
    $tenant->entitlements()->sync(Permission::whereIn('name', ['reports_sales.access', 'reports_sales.export'])->pluck('id'));
    $tenant->flushEntitlementCache();
    $reader = userWithPermissions('reports_sales.access', 'reports_sales.export');
    $reader->permissionOverrides()->attach(Permission::where('name', 'reports_sales_analytics.access')->value('id'), ['type' => 'deny']);
    $reader->permissionOverrides()->attach(Permission::where('name', 'reports_sales.export')->value('id'), ['type' => 'deny']);

    reportMenuUpgrade()->up();

    expect($reader->hasPermissionTo('reports_sales_analytics.access'))->toBeFalse()
        ->and($reader->hasPermissionTo('reports_sales_analytics.export'))->toBeFalse()
        ->and($reader->hasPermissionTo('reports_customer_wise_sales.access'))->toBeTrue()
        ->and($reader->hasPermissionTo('reports_customer_wise_sales.export'))->toBeFalse()
        ->and($tenant->entitledPermissionNames())->toContain('reports_sales_analytics.export');
});

it('carries user-only grants and denials forward without granting unrelated reports', function (): void {
    $reader = userWithPermissions();
    $reader->permissionOverrides()->attach(Permission::where('name', 'reports_sales.access')->value('id'), ['type' => 'allow']);
    $reader->permissionOverrides()->attach(Permission::where('name', 'reports_inventory.access')->value('id'), ['type' => 'deny']);
    $cashier = userWithPermissions('pos.access');

    reportMenuUpgrade()->up();

    expect($reader->hasPermissionTo('reports_sales_analytics.access'))->toBeTrue()
        ->and($reader->hasPermissionTo('reports_stock_reorder.access'))->toBeFalse()
        ->and($reader->permissionOverrideLists()['revoke'])->toContain('reports_stock_reorder.access')
        ->and($cashier->hasPermissionTo('reports_sales_analytics.access'))->toBeFalse()
        ->and($cashier->hasPermissionTo('reports_stock_reorder.access'))->toBeFalse();
});

it('does not grant audit reports without both invoice and audit access', function (): void {
    $tenant = currentTestTenant();
    $tenant->entitlements()->sync(Permission::where('name', 'reports_invoices.access')->pluck('id'));
    $tenant->flushEntitlementCache();
    $reader = userWithPermissions('reports_invoices.access');

    reportMenuUpgrade()->up();

    expect($tenant->entitledPermissionNames())->not->toContain('reports_invoice_operations_audit.access')
        ->and($reader->hasPermissionTo('reports_invoice_operations_audit.access'))->toBeFalse();
});

it('synchronizes deployment menus without replaying exported users or custom role grants', function (): void {
    $reader = userWithPermissions('reports_sales.access');
    $role = $reader->roles()->firstOrFail();
    $role->update(['name' => 'Live custom report reader']);
    $users = User::count();
    $permissions = $role->permissions()->pluck('name')->all();

    $migration = require database_path('migrations/2026_11_13_170438_run_permission_seeders.php');
    $migration->up();

    expect(User::count())->toBe($users)
        ->and($role->fresh()->permissions()->pluck('name')->all())->toBe($permissions);

    $manager = Role::where('name', 'Manager')->firstOrFail();
    expect($manager->permissions()->pluck('name')->all())->toContain('reports_stock_reorder.access', 'reports_stock_reorder.export');
});
