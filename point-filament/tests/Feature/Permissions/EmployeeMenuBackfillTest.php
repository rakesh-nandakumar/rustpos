<?php

use App\Filament\Pages\Reports\EmployeeKpiReport;
use App\Filament\Resources\EmployeeResource;
use App\Models\Central\Tenant;
use App\Models\Permission;
use App\Services\CurrentContext;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('makes the new menus visible to equivalent existing tenant and custom role grants', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('user_management_users.access', 'reports_sales.access');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    $tenant = currentTestTenant();
    $tenant->entitlements()->sync(Permission::whereIn('name', [
        'user_management_users.access', 'reports_sales.access',
    ])->pluck('id'));
    $tenant->flushEntitlementCache();

    expect(EmployeeResource::canViewAny())->toBeFalse()
        ->and(EmployeeKpiReport::canAccess())->toBeFalse();

    $migration = require database_path('migrations/2026_11_03_000002_grant_employee_menu_permissions.php');
    $migration->up();
    $migration->up();
    $this->artisan('menu:sync')->assertSuccessful();
    $user->flushPermissionCache();

    expect(EmployeeResource::canViewAny())->toBeTrue()
        ->and(EmployeeKpiReport::canAccess())->toBeTrue()
        ->and($user->hasPermissionTo('hris_employees.create'))->toBeFalse()
        ->and($user->hasPermissionTo('reports_employee_kpi.export'))->toBeFalse()
        ->and(DB::table('tenant_permissions')->where('tenant_id', $tenant->id)
            ->where('permission_id', Permission::where('name', 'hris_employees.access')->value('id'))->count())->toBe(1);

    $this->get(tenantUrl('/app/hris/employees'))->assertOk();
    $this->get(tenantUrl('/app/reports/employee-kpi'))->assertOk();
});

it('does not grant employee data to an unrelated existing tenant', function (): void {
    $other = Tenant::create(['name' => 'POS only', 'slug' => 'pos-only', 'status' => Tenant::STATUS_ACTIVE]);
    $other->entitlements()->sync([Permission::where('name', 'pos.access')->value('id')]);

    $migration = require database_path('migrations/2026_11_03_000002_grant_employee_menu_permissions.php');
    $migration->up();

    expect($other->entitledPermissionNames())->not->toContain('hris_employees.access', 'reports_employee_kpi.access');
});
