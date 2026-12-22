<?php

require_once __DIR__.'/../Pos/SyncHelpers.php';

use App\Filament\Resources\EmployeeResource\Pages\CreateEmployee;
use App\Models\Central\Tenant;
use App\Models\People\Employee;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Employee Master: the create form suggests the next code (the biggest in use
 * plus one) and the last name is optional. VISVAM's staff list is loaded by a
 * tenant-data migration.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('suggests the biggest employee code plus one', function (): void {
    expect(Employee::nextEmployeeId())->toBe('1');

    foreach (['3', '78', '11', 'HR-A'] as $code) {
        Employee::create(['employee_id' => $code, 'first_name' => 'Staff '.$code]);
    }
    expect(Employee::nextEmployeeId())->toBe('79');

    // A deleted employee's code stays taken.
    Employee::create(['employee_id' => '120', 'first_name' => 'Left'])->delete();
    expect(Employee::nextEmployeeId())->toBe('121');

    // Another workspace's codes do not count.
    $other = Tenant::forceCreate(['name' => 'Other shop', 'slug' => 'other-shop', 'status' => Tenant::STATUS_ACTIVE]);
    DB::table('employees')->insert(['tenant_id' => $other->id, 'employee_id' => '999', 'first_name' => 'Elsewhere',
        'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    expect(Employee::nextEmployeeId())->toBe('121');
});

it('keeps a prefix and leading zeros in the suggested code', function (): void {
    Employee::create(['employee_id' => 'EMP009', 'first_name' => 'Nine']);
    Employee::create(['employee_id' => 'EMP002', 'first_name' => 'Two']);

    expect(Employee::nextEmployeeId())->toBe('EMP010');
});

it('fills in the next code and creates an employee without a last name', function (): void {
    Employee::create(['employee_id' => '78', 'first_name' => 'C. Thushanthi']);
    $this->actingAs(spCashier(testBranch(), 'hris_employees.access', 'hris_employees.create'));

    Livewire::test(CreateEmployee::class)
        ->assertSchemaStateSet(['employee_id' => '79'])
        ->fillForm(['first_name' => 'A. Newcomer', 'last_name' => null])
        ->call('create')->assertHasNoFormErrors();

    $employee = Employee::where('employee_id', '79')->firstOrFail();
    expect($employee->last_name)->toBeNull()
        ->and($employee->full_name)->toBe('A. Newcomer')
        ->and(Employee::options()[$employee->id])->toBe('A. Newcomer');
});

it('adds VISVAM\'s employees once, leaving codes already in use', function (): void {
    $migration = require database_path('migrations/tenant_data/visvam-traders/2026_12_15_130000_add_visvams_employees.php');

    $visvam = Tenant::forceCreate(['id' => 13, 'name' => 'VISVAM TRADERS', 'slug' => 'visvams-13', 'status' => Tenant::STATUS_ACTIVE]);
    $foreign = Tenant::forceCreate(['id' => 14, 'name' => 'Someone else', 'slug' => 'not-visvams', 'status' => Tenant::STATUS_ACTIVE]);
    DB::table('employees')->insert(['tenant_id' => 13, 'employee_id' => '4', 'first_name' => 'Already', 'last_name' => 'Here',
        'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    $migration->up();
    $migration->up();

    $codes = DB::table('employees')->where('tenant_id', 13)->orderByRaw('CAST(employee_id AS INTEGER)')->pluck('first_name', 'employee_id')->all();
    expect($codes)->toBe([
        '3' => 'R. M. Indrani', '4' => 'Already', '11' => 'K. Kawya', '50' => 'G. Priyadharshini', '64' => 'N. Madhusha',
        '67' => 'G. Anushika', '73' => 'T. Jenifer', '76' => 'R. Logeshwary', '78' => 'C. Thushanthi',
    ])
        ->and(DB::table('employees')->where('tenant_id', 13)->where('employee_id', '3')->value('last_name'))->toBeNull()
        ->and(DB::table('employees')->where('tenant_id', $foreign->id)->count())->toBe(0)
        ->and(app(CurrentContext::class)->runForTenant($visvam, fn () => Employee::nextEmployeeId()))->toBe('79');

    $migration->down();
    expect(DB::table('employees')->where('tenant_id', 13)->pluck('employee_id')->all())->toBe(['4']);
});
