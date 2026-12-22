<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Filament\Pages\Pos;
use App\Models\AuditLog;
use App\Models\Central\Tenant;
use App\Models\People\Employee;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Invoice;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Changing who made a sale after its invoice was created, from the terminal's
 * Sale Complete screen: Pos::saleEmployees() and Pos::updateSaleEmployees().
 */
beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    eseSettings(['pos_employee_commission_enabled' => true, 'pos_employee_commission_rate' => 2]);
    $this->branch = testBranch();
    $this->actingAs(spCashier($this->branch, 'pos.access', 'pos.checkout'));
    $this->shift = spOpenShift($this->branch);
    $this->product = spStockedProduct($this->branch, price: 100, qty: 50);
    $this->ada = Employee::create(['employee_id' => '73', 'first_name' => 'Ada', 'last_name' => 'Seller']);
    $this->grace = Employee::create(['employee_id' => '64', 'first_name' => 'Grace', 'last_name' => 'Seller']);
});

/** @param  array<string, mixed>  $settings */
function eseSettings(array $settings): void
{
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], $settings);
    $tenant->unsetRelation('settingsRow');
    app(CurrentContext::class)->tenant()?->unsetRelation('settingsRow');
    Cache::forget(Tenant::settingsCacheKey($tenant->id));
}

/** @param  list<string>  $employeeIds */
function eseSale($test, array $employeeIds): Invoice
{
    $result = spPos()->completeCheckout(spPayload([spLine($test->product, 1, 100)], cash: 100, extra: ['employee_ids' => $employeeIds]));
    expect($result['ok'] ?? false)->toBeTrue();

    return Invoice::findOrFail($result['invoice_id']);
}

/** @return array<int, array{int, float}>  employee id => [on the sale, rate] */
function esePivot(Invoice $invoice): array
{
    return DB::table('invoice_employees')->where('invoice_id', $invoice->id)->orderBy('employee_id')->get()
        ->mapWithKeys(fn ($row): array => [(int) $row->employee_id => [(int) $row->contributor_count, (float) $row->commission_rate]])
        ->all();
}

it('lists employees by naturally ascending employee code for sale selection', function (): void {
    Employee::create(['employee_id' => '11', 'first_name' => 'Eleven']);
    Employee::create(['employee_id' => '3', 'first_name' => 'Three']);

    expect(Livewire\Livewire::test(Pos::class)->viewData('employees'))
        ->toBe([
            ['id' => '3', 'name' => 'Three'],
            ['id' => '11', 'name' => 'Eleven'],
            ['id' => '64', 'name' => 'Grace Seller'],
            ['id' => '73', 'name' => 'Ada Seller'],
        ]);
});

it('moves a completed sale to another employee, at the rate it was made at', function (): void {
    $invoice = eseSale($this, ['73']);
    $stockAndCash = [(float) $invoice->paid_amount, CashMovement::where('pos_session_id', $this->shift->id)->count()];

    expect(spPos()->saleEmployees($invoice->id))->toMatchArray([
        'ok' => true, 'invoice_number' => $invoice->invoice_number, 'employees' => [['id' => '73', 'name' => 'Ada Seller']],
    ]);

    // The rate changed since: the sale keeps its own.
    eseSettings(['pos_employee_commission_rate' => 5]);
    $result = spPos()->updateSaleEmployees($invoice->id, ['64']);

    expect($result['ok'])->toBeTrue()
        ->and($result['employees'])->toBe([['id' => '64', 'name' => 'Grace Seller']])
        ->and($result['receipt']['html'])->toContain('Grace Seller')->not->toContain('Ada Seller')
        ->and(esePivot($invoice))->toBe([$this->grace->id => [1, 2.0]])
        ->and($this->ada->fresh()->commission_balance)->toBe(0.0)
        ->and($this->grace->fresh()->commission_balance)->toBeGreaterThan(0.0);

    $invoice->refresh();
    expect([(float) $invoice->paid_amount, CashMovement::where('pos_session_id', $this->shift->id)->count()])->toBe($stockAndCash);

    $log = AuditLog::where('action', 'invoice.employees_corrected')->get();
    expect($log)->toHaveCount(1);
});

it('shares the sale again when an employee is added, and leaves it under General with none', function (): void {
    $invoice = eseSale($this, ['73']);

    expect(spPos()->updateSaleEmployees($invoice->id, ['73', '64'])['ok'])->toBeTrue()
        ->and(esePivot($invoice))->toBe([$this->ada->id => [2, 2.0], $this->grace->id => [2, 2.0]]);

    $none = spPos()->updateSaleEmployees($invoice->id, []);
    expect($none['ok'])->toBeTrue()
        ->and($none['employees'])->toBe([])
        ->and(esePivot($invoice))->toBe([]);

    // Nobody was on it, so there is no kept rate: today's applies.
    expect(spPos()->updateSaleEmployees($invoice->id, ['64'])['ok'])->toBeTrue()
        ->and(esePivot($invoice))->toBe([$this->grace->id => [1, 2.0]]);
});

it('refuses unknown and inactive employees, and changes nothing', function (): void {
    $invoice = eseSale($this, ['73']);
    $this->grace->update(['is_active' => false]);

    foreach ([['NOPE'], ['64'], ['73', '73']] as $ids) {
        expect(spPos()->updateSaleEmployees($invoice->id, $ids)['ok'])->toBeFalse();
    }

    // One already on the sale may stay, even after leaving.
    $this->ada->update(['is_active' => false]);
    expect(spPos()->updateSaleEmployees($invoice->id, ['73'])['ok'])->toBeTrue()
        ->and(esePivot($invoice))->toBe([$this->ada->id => [1, 2.0]])
        ->and(AuditLog::where('action', 'invoice.employees_corrected')->count())->toBe(0);
});

it('keeps to the same window, shift and permission as a payment correction', function (): void {
    $invoice = eseSale($this, ['73']);

    eseSettings(['pos_allow_amend' => false]);
    expect(spPos()->updateSaleEmployees($invoice->id, ['64']))->toBe(['ok' => false, 'errors' => ['This sale can no longer be corrected here.']]);
    eseSettings(['pos_allow_amend' => true]);

    eseSettings(['pos_employee_commission_enabled' => false]);
    expect(spPos()->saleEmployees($invoice->id)['ok'])->toBeFalse()
        ->and(spPos()->updateSaleEmployees($invoice->id, ['64'])['ok'])->toBeFalse();
    eseSettings(['pos_employee_commission_enabled' => true]);

    // Another shift's sale.
    $this->shift = spOpenShift($this->branch);
    expect(spPos()->updateSaleEmployees($invoice->id, ['64'])['ok'])->toBeFalse()
        ->and(esePivot($invoice))->toBe([$this->ada->id => [1, 2.0]]);

    $this->actingAs(spCashier($this->branch, 'pos.access'));
    expect(fn () => spPos()->updateSaleEmployees($invoice->id, ['64']))->toThrow(HttpException::class);
});

it('brings the employees back with a sale that is taken back', function (): void {
    $invoice = eseSale($this, ['73']);

    $result = spPos()->amendSale($invoice->id);
    expect($result['ok'])->toBeTrue()
        ->and($result['payload']['header']['employee_ids'])->toBe(['73']);
});
