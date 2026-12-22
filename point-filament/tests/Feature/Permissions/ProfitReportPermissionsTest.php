<?php

use App\Filament\Pages\Reports\GrossProfitReport;
use App\Filament\Pages\Reports\MissingCostReport;
use App\Filament\Pages\Reports\NetProfitReport;
use App\Filament\Pages\Reports\PaymentMethodReport;
use App\Filament\Pages\Reports\ReturnBox;
use App\Filament\Pages\Reports\SalesAccumulationReport;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\Central\Tenant;
use App\Models\MenuItem;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\GrossProfitService;
use App\Services\MissingCostService;
use App\Services\NetProfitService;
use App\Services\PermissionCatalog;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
});

function profitPermissionsUpgrade(): object
{
    return require database_path('migrations/2026_11_13_000004_register_profit_report_permissions.php');
}

it('shows named report permissions in user and role management and saves a user exception', function (): void {
    $this->actingAs(fullAdmin());
    $role = Role::create(['name' => 'Report reader', 'is_active' => true]);
    $user = User::factory()->create();
    $page = Livewire::test(EditUser::class, ['record' => $user->id])->assertOk();
    foreach (['Gross Profit', 'Net Profit', 'Missing Cost Report', 'Return Box', 'Other Income', 'Expenses'] as $label) {
        $page->assertSee($label);
    }
    Livewire::test(EditRole::class, ['record' => $role->id])->assertOk()
        ->assertSee('Gross Profit')->assertSee('Net Profit')->assertSee('Missing Cost Report')->assertSee('Return Box');
    $page->fillForm(['permission_overrides' => ['grant' => ['reports_net_profit.access'], 'revoke' => []]])
        ->call('save')->assertHasNoFormErrors();
    $this->actingAs($user->fresh());
    expect(NetProfitReport::canAccess())->toBeTrue()->and(GrossProfitReport::canAccess())->toBeFalse()
        ->and(MissingCostReport::canAccess())->toBeFalse();
});

it('grants each report independently and enforces its own export permission', function (): void {
    foreach ([GrossProfitReport::class => 'reports_gross_profit', NetProfitReport::class => 'reports_net_profit', MissingCostReport::class => 'reports_missing_cost'] as $pageClass => $module) {
        $user = userWithPermissions($module.'.access');
        $user->warehouses()->attach($this->branch->id);
        $this->actingAs($user);
        app(CurrentContext::class)->clearBranchCache();
        $page = Livewire::test($pageClass)->assertOk();
        expect($page->instance()->canExport())->toBeFalse();
        expect(fn () => $page->instance()->exportCsv())->toThrow(HttpException::class);
        $user->permissionOverrides()->attach(Permission::where('name', $module.'.export')->value('id'), ['type' => 'allow']);
        $user->flushPermissionCache();
        $page->call('exportCsv')->assertFileDownloaded();
        foreach ([GrossProfitReport::class, NetProfitReport::class, MissingCostReport::class] as $other) {
            expect($other::canAccess())->toBe($other === $pageClass);
        }
    }
});

it('does not use unrelated sales or GRN grants as a bypass and caps reports by tenant entitlements', function (): void {
    $user = userWithPermissions('reports_sales.access', 'reports_sales.export', 'reports_profit_loss.access', 'isms_grn.edit');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    expect(GrossProfitReport::canAccess())->toBeFalse()->and(NetProfitReport::canAccess())->toBeFalse()->and(MissingCostReport::canAccess())->toBeFalse();
    expect(fn () => app(GrossProfitService::class)->report())->toThrow(HttpException::class);
    expect(fn () => app(NetProfitService::class)->report())->toThrow(HttpException::class);
    expect(fn () => app(MissingCostService::class)->query())->toThrow(HttpException::class);
    $user->permissionOverrides()->attach(Permission::where('name', 'reports_missing_cost.access')->value('id'), ['type' => 'allow']);
    $user->flushPermissionCache();
    expect(MissingCostReport::canAccess())->toBeTrue()->and(app(MissingCostService::class)->canCorrect())->toBeFalse();
    $user->permissionOverrides()->attach(Permission::where('name', 'reports_missing_cost.edit')->value('id'), ['type' => 'allow']);
    $user->flushPermissionCache();
    expect(app(MissingCostService::class)->canCorrect())->toBeTrue();
    $tenant = currentTestTenant();
    $tenant->entitlements()->sync(Permission::where('name', 'reports_gross_profit.access')->pluck('id'));
    $tenant->flushEntitlementCache();
    $this->actingAs(fullAdmin());
    expect(GrossProfitReport::canAccess())->toBeTrue()->and(NetProfitReport::canAccess())->toBeFalse()->and(MissingCostReport::canAccess())->toBeFalse();
    expect(PermissionCatalog::entitledMatrix())->toHaveCount(1);
    expect(PermissionCatalog::entitledMatrix()[0]['modules'][0]['key'])->toBe('reports_gross_profit');
});

it('applies a per-user report revocation without removing the other report grants', function (): void {
    $user = userWithPermissions('reports_gross_profit.access', 'reports_net_profit.access', 'reports_missing_cost.access', 'isms_return_box.access');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    $user->permissionOverrides()->attach(Permission::where('name', 'reports_gross_profit.access')->value('id'), ['type' => 'deny']);
    $user->flushPermissionCache();
    expect(GrossProfitReport::canAccess())->toBeFalse()->and(NetProfitReport::canAccess())->toBeTrue()
        ->and(MissingCostReport::canAccess())->toBeTrue()->and(ReturnBox::canAccess())->toBeTrue();
    $this->get(tenantUrl('/app/reports/gross-profit'))->assertForbidden();
    $this->get(tenantUrl('/app/reports/net-profit'))->assertOk();
});

it('enforces the existing payment method report access grant without a testing bypass', function (): void {
    $this->actingAs(userWithPermissions('dashboard.access'));
    expect(PaymentMethodReport::canAccess())->toBeFalse();
    $this->get(tenantUrl('/app/reports/payment-method-report'))->assertForbidden();
    $user = userWithPermissions('reports_payment_method.access');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    $this->get(tenantUrl('/app/reports/payment-method-report'))->assertOk();
});

it('upgrades the live menu and carries equivalent legacy roles ceilings overrides and caches forward', function (): void {
    // Some deployments have the old cost-correction grant. It was not part
    // of the fresh GRN catalog, so create that legacy permission explicitly.
    Permission::firstOrCreate(['name' => 'isms_grn.edit']);
    $user = userWithPermissions('reports_sales.access', 'reports_sales.export', 'reports_profit_loss.access', 'reports_profit_loss.export', 'isms_grn.edit', 'isms_returns.access', 'isms_returns.view');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    $tenant = currentTestTenant();
    $tenant->entitlements()->sync(Permission::whereIn('name', $user->computeEffectivePermissionNames())->pluck('id'));
    $tenant->flushEntitlementCache();
    // Simulate the database and permission cache from before these modules.
    MenuItem::whereIn('module_key', ['reports_gross_profit', 'reports_net_profit', 'reports_missing_cost', 'isms_return_box'])->forceDelete();
    Permission::where('name', 'like', 'reports_gross_profit.%')->forceDelete();
    Permission::whereIn('name', ['reports_expenses.create', 'reports_profit_loss.create'])->forceDelete();
    expect(GrossProfitReport::canAccess())->toBeFalse();
    profitPermissionsUpgrade()->up();
    profitPermissionsUpgrade()->up();
    foreach (['Gross Profit', 'Net Profit', 'Missing Cost Report', 'Return Box'] as $label) {
        expect(MenuItem::where('name', $label)->exists())->toBeTrue();
    }
    expect(Permission::whereIn('name', ['reports_expenses.create', 'reports_profit_loss.create'])->count())->toBe(2);
    expect(GrossProfitReport::canAccess())->toBeTrue()->and(NetProfitReport::canAccess())->toBeTrue()
        ->and(MissingCostReport::canAccess())->toBeTrue()->and(ReturnBox::canAccess())->toBeTrue()
        ->and(app(MissingCostService::class)->canCorrect())->toBeTrue();
    expect((new NetProfitReport)->canExport())->toBeTrue();
    $this->artisan('menu:sync')->assertSuccessful();
    expect(NetProfitReport::canAccess())->toBeTrue();
    expect(DB::table('tenant_permissions')->where('tenant_id', $tenant->id)
        ->where('permission_id', Permission::where('name', 'reports_gross_profit.access')->value('id'))->count())->toBe(1);
});

it('preserves explicit legacy denies and combined multi-role access without widening incomplete grants', function (): void {
    $combined = userWithPermissions('reports_sales.access');
    $incomeRole = userWithPermissions('reports_profit_loss.access')->roles()->first();
    $combined->roles()->attach($incomeRole->id);
    $denied = userWithPermissions('reports_sales.access', 'reports_profit_loss.access');
    $denied->permissionOverrides()->attach(Permission::where('name', 'reports_sales.access')->value('id'), ['type' => 'deny']);
    $incomplete = userWithPermissions('reports_profit_loss.access');
    $override = userWithPermissions('dashboard.access');
    $override->permissionOverrides()->attach(Permission::where('name', 'reports_sales.access')->value('id'), ['type' => 'allow']);
    profitPermissionsUpgrade()->up();
    expect($combined->hasPermissionTo('reports_net_profit.access'))->toBeTrue()
        ->and($denied->hasPermissionTo('reports_gross_profit.access'))->toBeFalse()
        ->and($denied->hasPermissionTo('reports_net_profit.access'))->toBeFalse()
        ->and($incomplete->hasPermissionTo('reports_net_profit.access'))->toBeFalse()
        ->and($override->hasPermissionTo('reports_missing_cost.access'))->toBeTrue();
    expect($denied->permissionOverrideLists()['revoke'])->toContain('reports_net_profit.access');
});

it('does not widen an unrelated tenant ceiling or overwrite an explicit new permission decision', function (): void {
    $other = Tenant::create(['name' => 'POS only', 'slug' => 'profit-permissions-pos-only', 'status' => Tenant::STATUS_ACTIVE]);
    $other->entitlements()->sync([Permission::where('name', 'pos.access')->value('id')]);
    $user = userWithPermissions('reports_sales.access');
    $user->permissionOverrides()->attach(Permission::where('name', 'reports_gross_profit.access')->value('id'), ['type' => 'deny']);
    profitPermissionsUpgrade()->up();
    expect($user->hasPermissionTo('reports_gross_profit.access'))->toBeFalse()
        ->and($other->entitledPermissionNames())->toBe(['pos.access'])
        ->and(currentTestTenant()->entitledPermissionNames())->toBe([]);
});

it('registers sales accumulation independently and carries existing profit grants and exceptions forward', function (): void {
    $allowed = userWithPermissions('reports_gross_profit.access', 'reports_gross_profit.export');
    $denied = userWithPermissions('reports_gross_profit.access');
    $denied->permissionOverrides()->attach(Permission::where('name', 'reports_gross_profit.access')->value('id'), ['type' => 'deny']);
    $unrelated = Tenant::create(['name' => 'POS only', 'slug' => 'accumulation-pos-only', 'status' => Tenant::STATUS_ACTIVE]);
    $unrelated->entitlements()->sync([Permission::where('name', 'pos.access')->value('id')]);
    $tenant = currentTestTenant();
    $tenant->entitlements()->sync(Permission::whereIn('name', ['reports_gross_profit.access', 'reports_gross_profit.export'])->pluck('id'));
    $tenant->flushEntitlementCache();

    $migration = require database_path('migrations/2026_12_05_000001_register_sales_accumulation_report.php');
    $migration->up();
    $migration->up();
    expect(MenuItem::where('module_key', 'reports_sales_accumulation')->count())->toBe(1)
        ->and($allowed->hasPermissionTo('reports_sales_accumulation.access'))->toBeTrue()
        ->and($allowed->hasPermissionTo('reports_sales_accumulation.export'))->toBeTrue()
        ->and($denied->hasPermissionTo('reports_sales_accumulation.access'))->toBeFalse()
        ->and($unrelated->entitledPermissionNames())->toBe(['pos.access']);
    $this->actingAs($allowed);
    expect(SalesAccumulationReport::canAccess())->toBeTrue();
    $this->actingAs($denied);
    expect(SalesAccumulationReport::canAccess())->toBeFalse();
});
