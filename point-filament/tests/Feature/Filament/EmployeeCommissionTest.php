<?php

require_once __DIR__.'/../Pos/SyncHelpers.php';

use App\Filament\Central\Resources\TenantResource\Pages\ManageTenantEntitlements;
use App\Filament\Pages\Hris\EmployeeInvoices;
use App\Filament\Resources\EmployeeResource\Pages\EditEmployee;
use App\Filament\Resources\EmployeeResource\Pages\ListEmployees;
use App\Filament\Resources\EmployeeResource\Pages\ViewEmployee;
use App\Filament\Resources\EmployeeResource\RelationManagers\InvoicesRelationManager;
use App\Models\Branch;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Models\People\Employee;
use App\Models\Role;
use App\Models\Sales\Invoice;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\Pos\PosCheckoutContext;
use App\Services\Pos\PosCheckoutService;
use App\Services\PosSettings;
use App\Support\EmployeeCommission;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Employee sales commission: Master Control → POS sets a rate, each POS sale
 * keeps it for the employees on it, and Employee Master and HRIS → Employee
 * Invoices show what each one earned.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function commissionEmployee(string $id, string $name): Employee
{
    return Employee::create(['employee_id' => $id, 'first_name' => $name, 'last_name' => 'Seller']);
}

function setEmployeeCommission(bool $enabled, float $rate = 0): void
{
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], ['pos_employee_commission_enabled' => $enabled, 'pos_employee_commission_rate' => $rate]);
    $tenant->unsetRelation('settingsRow');
    app(CurrentContext::class)->tenant()?->unsetRelation('settingsRow');
    Cache::forget(Tenant::settingsCacheKey($tenant->id));
}

/** @param  array<int, Employee>  $employees */
function commissionSale(Branch $branch, User $cashier, array $employees, float $price = 1000, float $qty = 1): Invoice
{
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch, $price, 50);
    $payload = spPayload([spLine($product, $qty, $price)], $price * $qty, [
        'employee_ids' => array_map(fn (Employee $employee): string => $employee->employee_id, $employees),
    ]);

    return app(PosCheckoutService::class)->checkout($payload, new PosCheckoutContext(user: $cashier, branchId: $branch->id, session: $session, uuid: spSaleId()));
}

it('works a share and its commission out the same way everywhere', function (): void {
    // The user's example: 0.01% of a 10,000 sale is 1.00.
    expect(EmployeeCommission::commission(10000, 1, 0.01))->toBe(1.0)
        ->and(EmployeeCommission::commission(10000, 2, 0.01))->toBe(0.5)
        ->and(EmployeeCommission::commission(1234, 3, 0.01))->toBe(0.0411)
        ->and(EmployeeCommission::commission(1000, 1, null))->toBe(0.0)
        ->and(EmployeeCommission::share(1000, 0))->toBe(1000.0);

    expect(TenantSetting::commissionRate('0.01'))->toBe(0.01)
        ->and(TenantSetting::commissionRate(0.123456))->toBe(0.1235)
        ->and(TenantSetting::commissionRate(-1))->toBe(0.0)
        ->and(TenantSetting::commissionRate(150))->toBe(100.0)
        ->and(TenantSetting::commissionRate('abc'))->toBe(0.0)
        ->and(TenantSetting::commissionRate(null))->toBe(0.0);
});

it('adds each sale\'s share times the rate to the balance of the employees on it, at the rate it was made at', function (): void {
    setEmployeeCommission(true, 2);
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $ada = commissionEmployee('EMP-201', 'Ada');
    $grace = commissionEmployee('EMP-202', 'Grace');

    $shared = commissionSale($branch, $cashier, [$ada, $grace], 1000);
    $net = (float) $shared->net_total;
    expect($net)->toBeGreaterThan(0.0);
    expect(DB::table('invoice_employees')->where('invoice_id', $shared->id)->pluck('commission_rate')->map(fn ($rate): float => (float) $rate)->all())->toBe([2.0, 2.0]);

    // 2% of half the sale each.
    $half = round($net / 2 * 0.02, 4);
    expect($ada->fresh()->commission_balance)->toBe($half)->and($grace->fresh()->commission_balance)->toBe($half);

    // A new rate applies to later sales only.
    setEmployeeCommission(true, 5);
    $alone = commissionSale($branch, $cashier, [$ada], 500);
    expect($ada->fresh()->commission_balance)->toBe(round($half + (float) $alone->net_total * 0.05, 4))
        ->and($grace->fresh()->commission_balance)->toBe($half);

    // A voided invoice earns nothing.
    $alone->delete();
    expect($ada->fresh()->commission_balance)->toBe($half);
});

it('earns nothing while commission is off or no rate is set, and nothing on older sales', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $ada = commissionEmployee('EMP-301', 'Ada');

    setEmployeeCommission(true, 0);
    commissionSale($branch, $cashier, [$ada]);
    expect($ada->fresh()->commission_balance)->toBe(0.0);

    // Off: no employee is attached at all, and the rate reads as none.
    setEmployeeCommission(false, 3);
    expect(app(PosSettings::class)->employeeCommissionRate())->toBe(0.0);
    $off = commissionSale($branch, $cashier, [$ada]);
    expect($off->employees()->count())->toBe(0);

    // A sale tagged before commission existed has no rate.
    setEmployeeCommission(true, 3);
    $old = commissionSale($branch, $cashier, [$ada]);
    DB::table('invoice_employees')->where('invoice_id', $old->id)->update(['commission_rate' => null]);
    expect($ada->fresh()->commission_balance)->toBe(0.0);
});

it('switches commission on from Master Control Entitlements, leaving the rate to the business', function (): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
    $tenant = Tenant::create(['name' => 'Acme Corp', 'slug' => 'acme-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    $tenant->settingsRow()->update(['pos_employee_commission_rate' => 0.01]);

    Livewire::test(ManageTenantEntitlements::class, ['record' => $tenant->getKey()])
        ->assertSee('Employee commission')
        ->fillForm(['features' => ['employee_commission' => true]])
        ->call('saveFeatures')
        ->assertHasNoErrors();

    $settings = $tenant->refresh()->settingsRow;
    // The rate is set in HRIS → Employee Master (the test below), never here.
    expect((bool) $settings->pos_employee_commission_enabled)->toBeTrue()
        ->and($settings->posSection()['employee_commission_rate'])->toBe(0.01);
});

it('lets the workspace turn commission on or off and set its rate from the top of Employee Master', function (): void {
    setEmployeeCommission(true, 0.05);
    $this->actingAs(fullAdmin());

    Livewire::test(ListEmployees::class)
        ->assertActionVisible('commission_settings')
        ->assertSee('Commission: 0.05%')
        ->mountAction('commission_settings')
        ->assertActionDataSet(['given' => true, 'rate' => 0.05])
        ->setActionData(['given' => true, 'rate' => '0.25'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $settings = currentTestTenant()->settingsRow()->first();
    expect((bool) $settings->pos_employee_commission_given)->toBeTrue()
        ->and((float) $settings->pos_employee_commission_rate)->toBe(0.25);
    app(CurrentContext::class)->tenant()?->unsetRelation('settingsRow');
    expect(app(PosSettings::class)->employeeCommissionRate())->toBe(0.25);

    // Off: the rate is kept, but no sale earns commission.
    Livewire::test(EmployeeInvoices::class)
        ->assertActionVisible('commission_settings')
        ->callAction('commission_settings', ['given' => false, 'rate' => '0.25'])
        ->assertHasNoActionErrors();

    app(CurrentContext::class)->tenant()?->unsetRelation('settingsRow');
    expect((float) currentTestTenant()->settingsRow()->first()->pos_employee_commission_rate)->toBe(0.25)
        ->and(app(PosSettings::class)->employeeCommissionGiven())->toBeFalse()
        ->and(app(PosSettings::class)->employeeCommissionRate())->toBe(0.0);

    // Given, a rate is required and must be a percent.
    Livewire::test(ListEmployees::class)
        ->callAction('commission_settings', ['given' => true, 'rate' => '101'])
        ->assertHasActionErrors(['rate']);
});

it('hides commission settings while Master Control has employee commission off', function (): void {
    setEmployeeCommission(false);
    $this->actingAs(fullAdmin());

    Livewire::test(ListEmployees::class)->assertActionHidden('commission_settings');
});

it('defaults a new workspace to giving 0.05% commission', function (): void {
    expect(TenantSetting::POS_DEFAULTS['employee_commission_given'])->toBeTrue()
        ->and(TenantSetting::POS_DEFAULTS['employee_commission_rate'])->toBe(0.05);

    $tenant = Tenant::create(['name' => 'Fresh Co', 'slug' => 'fresh-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    $pos = $tenant->refresh()->settingsRow->refresh()->posSection();
    expect($pos['employee_commission_given'])->toBeTrue()->and($pos['employee_commission_rate'])->toBe(0.05);
});

it('shows each employee\'s commission balance and the invoices they were on in Employee Master', function (): void {
    setEmployeeCommission(true, 1);
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $ada = commissionEmployee('EMP-401', 'Ada');
    $grace = commissionEmployee('EMP-402', 'Grace');
    $shared = commissionSale($branch, $cashier, [$ada, $grace], 1000);
    $graceOnly = commissionSale($branch, $cashier, [$grace], 400);

    $this->actingAs(fullAdmin());
    $balance = EmployeeInvoices::money($ada->fresh()->commission_balance);

    Livewire::test(ListEmployees::class)->assertSee('Commission')->assertSee($balance);
    Livewire::test(ViewEmployee::class, ['record' => $ada->id])
        ->assertSee('Sales commission balance')->assertSee($balance)->assertSee('Earned at 1.00% of each sale');

    Livewire::test(InvoicesRelationManager::class, ['ownerRecord' => $ada, 'pageClass' => ViewEmployee::class])
        ->assertCanSeeTableRecords([$shared])
        ->assertCanNotSeeTableRecords([$graceOnly])
        ->assertSee($shared->invoice_number)
        ->assertSee('1.00%');

    expect(InvoicesRelationManager::canViewForRecord($ada, ViewEmployee::class))->toBeTrue()
        ->and(InvoicesRelationManager::canViewForRecord($ada, EditEmployee::class))->toBeFalse();
});

it('lists every employee\'s invoices with their commission under HRIS, for whoever may see it', function (): void {
    setEmployeeCommission(true, 1);
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $ada = commissionEmployee('EMP-501', 'Ada');
    $grace = commissionEmployee('EMP-502', 'Grace');
    $shared = commissionSale($branch, $cashier, [$ada, $grace], 1000);
    $adaOnly = commissionSale($branch, $cashier, [$ada], 600);
    $voided = commissionSale($branch, $cashier, [$grace], 800);
    $voided->delete();

    // Without the permission the page is closed.
    $this->get(EmployeeInvoices::getUrl())->assertForbidden();

    $viewer = spCashier($branch, 'hris_employee_invoices.access');
    $this->actingAs($viewer);
    $page = Livewire::test(EmployeeInvoices::class)
        ->assertOk()
        ->assertSee($shared->invoice_number)
        ->assertSee($adaOnly->invoice_number)
        ->assertDontSee($voided->invoice_number);

    $expected = round((float) $shared->net_total * 0.01 + (float) $adaOnly->net_total * 0.01, 4);
    expect($page->instance()->summary())->toMatchArray(['Invoices' => '2', 'Employees' => '2'])
        ->and((float) str_replace([',', app(CurrentContext::class)->currencySymbol()], '', $page->instance()->summary()['Commission earned']))->toBe($expected);

    $page->filterTable('employee', $grace->id)
        ->assertSee($shared->invoice_number)
        ->assertDontSee($adaOnly->invoice_number);
});

it('registers Employee Invoices and grants it where Employee Master was', function (): void {
    expect(DB::table('permissions')->where('name', 'hris_employee_invoices.access')->exists())->toBeTrue()
        ->and(DB::table('permissions')->where('name', 'hris_employee_invoices.export')->exists())->toBeTrue();

    $role = Role::create(['name' => 'HR clerk '.uniqid(), 'is_system' => false, 'is_active' => true]);
    $hr = DB::table('permissions')->where('name', 'hris_employees.access')->value('id');
    DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => $hr]);

    (require database_path('migrations/2026_11_27_140001_register_employee_invoices_permissions.php'))->up();

    $granted = DB::table('role_permissions')->where('role_id', $role->id)
        ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
        ->pluck('permissions.name')->all();
    expect($granted)->toContain('hris_employee_invoices.access')->not->toContain('hris_employee_invoices.export');
});
