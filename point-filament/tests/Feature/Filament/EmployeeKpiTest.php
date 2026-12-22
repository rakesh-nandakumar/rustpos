<?php

require_once __DIR__.'/../Pos/SyncHelpers.php';

use App\Exceptions\CheckoutRejected;
use App\Filament\Pages\Reports\EmployeeKpiReport;
use App\Filament\Resources\EmployeeResource\Pages\CreateEmployee;
use App\Models\Central\Tenant;
use App\Models\People\Employee;
use App\Models\Sales\QueuedSale;
use App\Services\CurrentContext;
use App\Services\Pos\PosCheckoutContext;
use App\Services\Pos\PosCheckoutService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function kpiEmployee(string $id, string $name): Employee
{
    return Employee::create(['employee_id' => $id, 'first_name' => $name, 'last_name' => 'Tester']);
}

function setEmployeeCommissionEnabled(bool $enabled = true): void
{
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], ['pos_employee_commission_enabled' => $enabled]);
    $tenant->unsetRelation('settingsRow');
    app(CurrentContext::class)->tenant()?->unsetRelation('settingsRow');
    Cache::forget(Tenant::settingsCacheKey($tenant->id));
}

it('creates employee master records with a separate employee ID', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch, 'hris_employees.access', 'hris_employees.create'));

    Livewire::test(CreateEmployee::class)
        ->fillForm([
            'employee_id' => 'HR-001',
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'marital_status' => 'single',
            'nic' => '901234567V',
            'nationality' => 'Sri Lankan',
            'religion' => 'Buddhist',
            'blood_group' => 'O+',
            'is_active' => true,
        ])->call('create')->assertHasNoFormErrors();

    $employee = Employee::where('employee_id', 'HR-001')->firstOrFail();
    expect($employee->id)->not->toBe($employee->employee_id)
        ->and($employee->full_name)->toBe('Ada Lovelace')
        ->and($employee->blood_group)->toBe('O+');
});

it('validates selected employee IDs and splits one sale point equally', function (): void {
    setEmployeeCommissionEnabled();
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $first = kpiEmployee('EMP-101', 'Ada');
    $second = kpiEmployee('EMP-102', 'Grace');
    $product = spStockedProduct($branch);
    $payload = spPayload([spLine($product)], 100, ['employee_ids' => [$first->employee_id, $second->employee_id]]);
    $context = new PosCheckoutContext(user: $cashier, branchId: $branch->id, session: $session, uuid: spSaleId());

    $invoice = app(PosCheckoutService::class)->checkout($payload, $context);
    expect($invoice->employees()->count())->toBe(2)
        ->and($first->kpi_points)->toBe(0.5)
        ->and($second->kpi_points)->toBe(0.5)
        ->and((int) $invoice->employees()->first()->pivot->contributor_count)->toBe(2);

    app(PosCheckoutService::class)->checkout($payload, $context);
    expect($invoice->employees()->count())->toBe(2);

    $unknown = spPayload([spLine($product)], 100, ['employee_ids' => ['UNKNOWN']]);
    expect(fn () => app(PosCheckoutService::class)->checkout($unknown, new PosCheckoutContext(user: $cashier, branchId: $branch->id, session: $session)))
        ->toThrow(CheckoutRejected::class);
});

it('posts sales with an empty or missing employee selection', function (): void {
    setEmployeeCommissionEnabled();
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $product = spStockedProduct($branch);

    $empty = spPayload([spLine($product)], 100, ['employee_ids' => []]);
    $invoice = app(PosCheckoutService::class)->checkout(
        $empty,
        new PosCheckoutContext(user: $cashier, branchId: $branch->id, session: $session, uuid: spSaleId()),
    );
    expect($invoice->employees()->count())->toBe(0);

    $missing = spPayload([spLine($product)], 100);
    unset($missing['employee_ids']);
    $invoice = app(PosCheckoutService::class)->checkout(
        $missing,
        new PosCheckoutContext(user: $cashier, branchId: $branch->id, session: $session, uuid: spSaleId()),
    );
    expect($invoice->employees()->count())->toBe(0);
});

it('shows employee performance in the report and employee master', function (): void {
    setEmployeeCommissionEnabled();
    $branch = testBranch();
    $cashier = spCashier($branch, 'pos.access', 'pos.checkout', 'reports_employee_kpi.access', 'hris_employees.access', 'hris_employees.view');
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $first = kpiEmployee('EMP-201', 'Ada');
    $second = kpiEmployee('EMP-202', 'Grace');
    $third = kpiEmployee('EMP-203', 'Linus');
    $product = spStockedProduct($branch, qty: 10);

    foreach ([[$first->employee_id, $second->employee_id], [$first->employee_id]] as $ids) {
        app(PosCheckoutService::class)->checkout(
            spPayload([spLine($product)], 100, ['employee_ids' => $ids]),
            new PosCheckoutContext(user: $cashier, branchId: $branch->id, session: $session, uuid: spSaleId()),
        );
    }

    $report = Livewire::test(EmployeeKpiReport::class)->instance();
    $rows = collect($report->rows())->keyBy('employee_id');
    expect($rows['EMP-201']['points'])->toBe(1.5)
        ->and($rows['EMP-202']['points'])->toBe(0.5)
        ->and($rows['EMP-203']['points'])->toBe(0.0)
        ->and($report->summary()['Points awarded'])->toBe('2.00')
        ->and($report->summary()['Top performers'])->toContain('Ada')
        ->and($report->summary()['Worst performers'])->toContain('Linus');

    $this->get(tenantUrl('/app/hris/employees/'.$first->id))->assertOk()->assertSee('1.50');
    $this->get(tenantUrl('/app/reports/employee-kpi'))->assertOk()->assertSee('Top performers');

    $oldWindow = Livewire::test(EmployeeKpiReport::class)
        ->set('tableFilters.date.range', 'custom')
        ->set('tableFilters.date.from', now()->subYear()->toDateString())
        ->set('tableFilters.date.to', now()->subYear()->addDay()->toDateString())
        ->instance();
    expect($oldWindow->summary()['Points awarded'])->toBe('0.00');
});

it('does not award employee points while commission is switched off', function (): void {
    $branch = testBranch();
    $cashier = spCashier($branch);
    $this->actingAs($cashier);
    $session = spOpenShift($branch);
    $employee = kpiEmployee('EMP-301', 'Ada');
    $product = spStockedProduct($branch);

    $invoice = app(PosCheckoutService::class)->checkout(
        spPayload([spLine($product)], 100, ['employee_ids' => [$employee->employee_id]]),
        new PosCheckoutContext(user: $cashier, branchId: $branch->id, session: $session, uuid: spSaleId()),
    );

    expect($invoice->employees()->count())->toBe(0)
        ->and($employee->kpi_points)->toBe(0.0);

    setEmployeeCommissionEnabled();
    $invoice = app(PosCheckoutService::class)->checkout(
        spPayload([spLine($product)], 100, ['employee_ids' => [$employee->employee_id]]),
        new PosCheckoutContext(user: $cashier, branchId: $branch->id, session: $session, uuid: spSaleId()),
    );

    expect($invoice->employees()->count())->toBe(1)
        ->and($employee->kpi_points)->toBe(1.0);

    setEmployeeCommissionEnabled(false);
    $invoice = app(PosCheckoutService::class)->checkout(
        spPayload([spLine($product)], 100, ['employee_ids' => [$employee->employee_id]]),
        new PosCheckoutContext(user: $cashier, branchId: $branch->id, session: $session, uuid: spSaleId()),
    );

    expect($invoice->employees()->count())->toBe(0)
        ->and($employee->kpi_points)->toBe(1.0);
});

it('posts a queued sale without employee IDs', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);
    $line = spLine(spStockedProduct($branch));
    $body = spEnvelope($session, [$line], 100);
    unset($body['payload']['employee_ids']);

    $this->postJson(tenantUrl('pos/sales'), $body)->assertOk()->assertJsonPath('status', 'posted');
    $sale = QueuedSale::firstOrFail();
    expect($sale->status)->toBe(QueuedSale::POSTED)
        ->and($sale->invoice->employees()->count())->toBe(0);
});
