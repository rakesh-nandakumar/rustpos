<?php

use App\Filament\Resources\SupplierPaymentResource;
use App\Filament\Resources\SupplierPaymentResource\Pages\ManageSupplierPayments;
use App\Filament\Resources\SupplierPaymentResource\Widgets\SupplierPaymentOverview;
use App\Models\AuditLog;
use App\Models\Central\Tenant;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\MenuItem;
use App\Models\Permission;
use App\Models\Purchasing\Supplier;
use App\Models\Purchasing\SupplierLedger;
use App\Models\Purchasing\SupplierPayment;
use App\Models\Sales\CashMovement;
use App\Services\CurrentContext;
use App\Services\Storage\TenantStorage;
use App\Services\SupplierPaymentService;
use App\Services\Tenancy\DatabaseTransfer\TransferFiles;
use Carbon\Carbon;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
    $this->supplier = Supplier::create(['name' => 'Reference Supplier', 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE), 'outstanding_balance' => 1000]);
    Carbon::setTestNow(Carbon::parse('2026-11-14 12:00:00'));
});

afterEach(fn () => Carbon::setTestNow());

function supplyPaymentData(array $overrides = []): array
{
    return array_replace([
        'supplier_id' => test()->supplier->id, 'branch_id' => test()->branch->id,
        'payment_method_id' => PaymentMethod::idOf(PaymentMethod::CASH),
        'amount' => '250.25', 'payment_date' => '2026-11-10', 'status' => 'paid', 'settled_date' => '2026-11-10',
        'reference' => 'RECEIPT-42', 'invoice_reference' => 'SUP-INV-123', 'payee' => 'Supplier accounts',
    ], $overrides);
}

function supplyChequeData(array $overrides = []): array
{
    return supplyPaymentData(array_replace([
        'payment_method_id' => PaymentMethod::idOf(PaymentMethod::CHEQUE),
        'status' => 'pending', 'settled_date' => null, 'cheque_number' => '000123',
        'cheque_bank' => 'Example Bank', 'cheque_branch' => 'Colombo', 'cheque_date' => '2026-11-20', 'bank_account' => 'Operating 4321',
    ], $overrides));
}

it('posts paid built-in tenders to the supplier ledger without moving till cash', function (string $code): void {
    $payment = app(SupplierPaymentService::class)->save(new SupplierPayment, supplyPaymentData([
        'payment_method_id' => PaymentMethod::idOf($code),
    ]));
    expect($payment->payment_number)->toBe('SP-202600001')
        ->and($payment->amount)->toBe('250.25')
        ->and($payment->created_by)->toBe(auth()->id())
        ->and($this->supplier->fresh()->outstanding_balance)->toBe('749.75')
        ->and(SupplierLedger::count())->toBe(1)
        ->and(CashMovement::count())->toBe(0)
        ->and(AuditLog::where('action', 'supplier_payment.created')->count())->toBe(1);
})->with([PaymentMethod::CASH, PaymentMethod::CARD, PaymentMethod::BANK_TRANSFER]);

it('records the complete cheque lifecycle and retains an audit snapshot of each change', function (): void {
    $service = app(SupplierPaymentService::class);
    $payment = $service->save(new SupplierPayment, supplyChequeData());
    expect($payment->status)->toBe('pending')->and($payment->cheque_number)->toBe('000123')->and($payment->settled_date)->toBeNull();

    $payment = $service->save($payment, supplyChequeData(['status' => 'bounced', 'status_reason' => 'Insufficient funds']));
    $payment = $service->save($payment, supplyChequeData());
    expect($this->supplier->fresh()->outstanding_balance)->toBe('1000.00');
    Carbon::setTestNow('2026-11-23 12:00:00');
    $payment = $service->save($payment, supplyChequeData(['status' => 'paid', 'settled_date' => '2026-11-21']));
    expect($payment->status)->toBe('paid')->and($payment->settled_date->toDateString())->toBe('2026-11-21')
        ->and($payment->status_reason)->toBeNull()->and($payment->payment_number)->toBe('SP-202600001')
        ->and($this->supplier->fresh()->outstanding_balance)->toBe('749.75');

    $logs = AuditLog::where('action', 'supplier_payment.updated')->orderBy('id')->get();
    expect($logs)->toHaveCount(3)->and($logs[0]->context['before']['status'])->toBe('pending')
        ->and($logs[0]->context['after']['status_reason'])->toBe('Insufficient funds');

    $payment = $service->save($payment, supplyChequeData([
        'status' => 'bounced',
        'settled_date' => null,
        'status_reason' => 'Returned unpaid',
    ]));
    expect($payment->status)->toBe('bounced')
        ->and($this->supplier->fresh()->outstanding_balance)->toBe('1000.00')
        ->and(SupplierLedger::count())->toBe(2);
});

it('reconciles supplier balance when a paid payment amount changes or its record is deleted', function (): void {
    $service = app(SupplierPaymentService::class);
    $payment = $service->save(new SupplierPayment, supplyPaymentData());

    $payment = $service->save($payment, supplyPaymentData(['amount' => '100.00']));
    expect($this->supplier->fresh()->outstanding_balance)->toBe('900.00')
        ->and(SupplierLedger::count())->toBe(3);

    $service->delete($payment);
    expect($this->supplier->fresh()->outstanding_balance)->toBe('1000.00')
        ->and(SupplierLedger::count())->toBe(4);
});

it('defaults cheque maturity from the supplier period and supports custom periods', function (): void {
    $this->supplier->update(['cheque_maturity_period' => 'one_month']);

    $payment = app(SupplierPaymentService::class)->save(
        new SupplierPayment,
        supplyChequeData(['cheque_date' => null]),
    );

    expect($payment->cheque_date->toDateString())->toBe('2026-12-10');

    $this->supplier->update([
        'cheque_maturity_period' => 'custom',
        'cheque_maturity_custom_value' => 2,
        'cheque_maturity_custom_unit' => 'weeks',
    ]);

    $customPayment = app(SupplierPaymentService::class)->save(
        new SupplierPayment,
        supplyChequeData(['cheque_number' => '000124', 'cheque_date' => null]),
    );

    expect($customPayment->cheque_date->toDateString())->toBe('2026-11-24');
});

it('prefills the cheque form with the supplier maturity date', function (): void {
    $this->supplier->update(['cheque_maturity_period' => 'one_week']);

    Livewire::test(ManageSupplierPayments::class)
        ->mountAction('create')
        ->set('mountedActions.0.data.supplier_id', $this->supplier->id)
        ->set('mountedActions.0.data.payment_date', '2026-11-10')
        ->set('mountedActions.0.data.payment_method_id', PaymentMethod::idOf(PaymentMethod::CHEQUE))
        ->assertSet('mountedActions.0.data.cheque_date', '2026-11-17');
});

it('calculates monthly cheque maturity periods without overflowing month ends', function (): void {
    $supplier = new Supplier([
        'cheque_maturity_period' => 'custom',
        'cheque_maturity_custom_value' => 1,
        'cheque_maturity_custom_unit' => 'months',
    ]);

    expect($supplier->chequeMaturityDateFor('2026-01-31'))->toBe('2026-02-28');
});

it('rejects invalid payment amounts dates statuses and references', function (array $overrides, string $field): void {
    try {
        app(SupplierPaymentService::class)->save(new SupplierPayment, supplyPaymentData($overrides));
        $this->fail('Invalid payment was accepted.');
    } catch (ValidationException $error) {
        expect($error->errors())->toHaveKey($field)->and(SupplierPayment::count())->toBe(0);
    }
})->with([
    'zero' => [['amount' => '0'], 'amount'],
    'negative' => [['amount' => '-20'], 'amount'],
    'precision' => [['amount' => '1.001'], 'amount'],
    'overflow' => [['amount' => '10000000000'], 'amount'],
    'future issue' => [['payment_date' => '2026-11-15'], 'payment_date'],
    'missing settlement' => [['settled_date' => null], 'settled_date'],
    'settled before payment' => [['settled_date' => '2026-11-09'], 'settled_date'],
    'future settlement' => [['settled_date' => '2026-11-15'], 'settled_date'],
    'non cheque bounce' => [['status' => 'bounced', 'status_reason' => 'Failed'], 'status'],
    'missing cancellation reason' => [['status' => 'cancelled', 'settled_date' => null], 'status_reason'],
    'unknown status' => [['status' => 'approved'], 'status'],
]);

it('requires cheque details and prevents premature clearance', function (array $overrides, string $field): void {
    try {
        app(SupplierPaymentService::class)->save(new SupplierPayment, supplyChequeData($overrides));
        $this->fail('Invalid cheque was accepted.');
    } catch (ValidationException $error) {
        expect($error->errors())->toHaveKey($field);
    }
})->with([
    'number' => [['cheque_number' => null], 'cheque_number'],
    'bank' => [['cheque_bank' => null], 'cheque_bank'],
    'maturity' => [['cheque_date' => null], 'cheque_date'],
    'early clearance' => [['status' => 'paid', 'settled_date' => '2026-11-14'], 'settled_date'],
    'bounce reason' => [['status' => 'bounced'], 'status_reason'],
]);

it('prevents duplicate cheques across branches while allowing different paying accounts', function (): void {
    $service = app(SupplierPaymentService::class);
    $payment = $service->save(new SupplierPayment, supplyChequeData());
    $service->save($payment, supplyChequeData(['notes' => 'Updated without duplication']));
    $other = testBranch(['name' => 'Second branch']);
    app(CurrentContext::class)->clearBranchCache();
    try {
        $service->save(new SupplierPayment, supplyChequeData(['branch_id' => $other->id, 'cheque_bank' => ' EXAMPLE BANK ']));
        $this->fail('Duplicate cheque was accepted.');
    } catch (ValidationException $error) {
        expect($error->errors())->toHaveKey('cheque_number');
    }
    $second = $service->save(new SupplierPayment, supplyChequeData(['bank_account' => 'Operating 5678']));
    expect($second->payment_number)->toBe('SP-202600002');
});

it('honours enabled methods and preserves historical records when a method is disabled', function (): void {
    $service = app(SupplierPaymentService::class);
    $payment = $service->save(new SupplierPayment, supplyPaymentData());
    PaymentMethod::find($payment->payment_method_id)->update(['is_active' => false]);
    $service->save($payment, supplyPaymentData(['notes' => 'Historic correction']));
    expect($payment->fresh()->notes)->toBe('Historic correction');
    expect(fn () => $service->save(new SupplierPayment, supplyPaymentData()))->toThrow(ValidationException::class);
    expect(fn () => $service->save(new SupplierPayment, supplyPaymentData(['payment_method_id' => PaymentMethod::idOf(PaymentMethod::CREDIT)])))->toThrow(ValidationException::class);
    expect(fn () => $service->save(new SupplierPayment, supplyPaymentData(['payment_method_id' => PaymentMethod::idOf(PaymentMethod::BANK_TRANSFER), 'reference' => null])))->toThrow(ValidationException::class);
});

it('validates custom text numeric dropdown and file fields and stores evidence through tenant storage', function (): void {
    $method = PaymentMethod::create(['name' => 'Wallet', 'code' => 'wallet', 'is_active' => true, 'fields' => [
        ['key' => 'transaction_id', 'label' => 'Wallet ID', 'type' => 'text', 'required' => true],
        ['key' => 'fee', 'label' => 'Fee', 'type' => 'number', 'required' => true],
        ['key' => 'provider', 'label' => 'Provider', 'type' => 'dropdown', 'options' => ['One', 'Two'], 'required' => true],
        ['key' => 'advice', 'label' => 'Advice', 'type' => 'file', 'required' => true],
    ]]);
    $base = supplyPaymentData(['payment_method_id' => $method->id]);
    $service = app(SupplierPaymentService::class);
    expect(fn () => $service->save(new SupplierPayment, $base))->toThrow(ValidationException::class);
    $fields = ['transaction_id' => 'WALLET-1', 'fee' => '2.50', 'provider' => 'One'];
    expect(fn () => $service->save(new SupplierPayment, $base + ['custom_fields' => array_replace($fields, ['fee' => 'no'])]))->toThrow(ValidationException::class);
    expect(fn () => $service->save(new SupplierPayment, $base + ['custom_fields' => array_replace($fields, ['provider' => 'Invalid'])]))->toThrow(ValidationException::class);
    expect(fn () => $service->save(new SupplierPayment, $base + ['custom_fields' => $fields + ['advice' => 'tenants/another-user/private.pdf']]))->toThrow(ValidationException::class);

    $storage = Mockery::mock(TenantStorage::class);
    $storage->shouldReceive('putFile')->twice()->with('supplier-payments', Mockery::type(UploadedFile::class))->andReturn('tenants/1/supplier-payments/advice.pdf', 'tenants/1/supplier-payments/receipt.pdf');
    app()->instance(TenantStorage::class, $storage);
    $payment = $service->save(new SupplierPayment, $base + [
        'custom_fields' => $fields, 'custom_uploads' => ['advice' => UploadedFile::fake()->create('advice.pdf', 4, 'application/pdf')],
        'attachment_upload' => UploadedFile::fake()->create('receipt.pdf', 4, 'application/pdf'),
    ]);
    expect($payment->custom_fields['advice'])->toEndWith('/advice.pdf')->and($payment->attachment_path)->toEndWith('/receipt.pdf');
    $payment = $service->save($payment, $base + ['custom_fields' => $fields, 'remove_attachment' => true]);
    expect($payment->attachment_path)->toBeNull()->and($payment->custom_fields['advice'])->toEndWith('/advice.pdf');
});

it('refuses an attachment path supplied directly and rejects unsafe file uploads', function (): void {
    $payment = app(SupplierPaymentService::class)->save(new SupplierPayment, supplyPaymentData(['attachment_path' => 'someone-elses-file.pdf']));
    expect($payment->attachment_path)->toBeNull();
    expect(fn () => app(SupplierPaymentService::class)->save($payment, supplyPaymentData([
        'attachment_upload' => UploadedFile::fake()->create('payload.exe', 1, 'application/octet-stream'),
    ])))->toThrow(ValidationException::class);
});

it('soft deletes records retains evidence and audit and never reuses document numbers', function (): void {
    $service = app(SupplierPaymentService::class);
    $payment = $service->save(new SupplierPayment, supplyChequeData());
    $service->delete($payment);
    expect(SupplierPayment::find($payment->id))->toBeNull()
        ->and(SupplierPayment::withTrashed()->find($payment->id)->deleted_by)->toBe(auth()->id())
        ->and(AuditLog::where('action', 'supplier_payment.deleted')->count())->toBe(1);
    $next = $service->save(new SupplierPayment, supplyChequeData());
    expect($next->payment_number)->toBe('SP-202600002');
});

it('enforces action permissions at both the page and the service', function (): void {
    $service = app(SupplierPaymentService::class);
    $payment = $service->save(new SupplierPayment, supplyPaymentData());
    $reader = userWithPermissions('isms_supplier_payments.access', 'isms_supplier_payments.view');
    $reader->warehouses()->attach($this->branch->id);
    $this->actingAs($reader);
    app(CurrentContext::class)->clearBranchCache();
    expect(SupplierPaymentResource::canCreate())->toBeFalse()->and(SupplierPaymentResource::canExport())->toBeFalse();
    $view = Livewire::test(ManageSupplierPayments::class)->assertOk()->assertCanSeeTableRecords([$payment])
        ->assertActionHidden('create')->assertTableActionHidden('edit', $payment)->assertTableActionHidden('delete', $payment)
        ->mountTableAction('view', $payment)->assertSet('mountedActions.0.name', 'view');
    expect($view->instance()->mountedActionSchema0->toHtml())->toContain('SUP-INV-123');
    expect(fn () => $service->save(new SupplierPayment, supplyPaymentData()))->toThrow(HttpException::class);
    expect(fn () => $service->save($payment, supplyPaymentData()))->toThrow(HttpException::class);
    expect(fn () => $service->delete($payment))->toThrow(HttpException::class);
    $this->actingAs(userWithPermissions('isms_supplier_payments.create'));
    expect(fn () => $service->save(new SupplierPayment, supplyPaymentData()))->toThrow(HttpException::class);
    Livewire::test(ManageSupplierPayments::class)->assertForbidden();
});

it('isolates payments suppliers and methods by workspace and restricts branches', function (): void {
    $service = app(SupplierPaymentService::class);
    $payment = $service->save(new SupplierPayment, supplyPaymentData());
    $otherBranch = testBranch(['name' => 'Restricted']);
    app(CurrentContext::class)->clearBranchCache();
    $otherPayment = $service->save(new SupplierPayment, supplyPaymentData(['branch_id' => $otherBranch->id]));
    $user = userWithPermissions('isms_supplier_payments.access', 'isms_supplier_payments.view', 'isms_supplier_payments.create', 'isms_supplier_payments.edit', 'isms_supplier_payments.delete');
    $user->warehouses()->attach($this->branch->id);
    $this->actingAs($user);
    app(CurrentContext::class)->clearBranchCache();
    expect(SupplierPayment::find($otherPayment->id))->toBeNull();
    expect(fn () => $service->save(new SupplierPayment, supplyPaymentData(['branch_id' => $otherBranch->id])))->toThrow(HttpException::class);
    expect(fn () => $service->delete($otherPayment))->toThrow(HttpException::class);

    $otherTenant = Tenant::create(['name' => 'Other', 'slug' => 'other-payment', 'status' => Tenant::STATUS_ACTIVE]);
    $otherMethod = app(CurrentContext::class)->runForTenant($otherTenant, fn () => PaymentMethod::create(['code' => 'cash', 'name' => 'Other cash', 'is_active' => true]));
    expect(fn () => $service->save(new SupplierPayment, supplyPaymentData(['payment_method_id' => $otherMethod->id])))->toThrow(ValidationException::class);
    app(CurrentContext::class)->setTenant($otherTenant);
    expect(SupplierPayment::find($payment->id))->toBeNull();
    expect(fn () => $service->save($payment, supplyPaymentData()))->toThrow(HttpException::class);
});

it('creates views edits searches filters and deletes from the actual Filament screen', function (): void {
    Livewire::test(ManageSupplierPayments::class)->assertOk()
        ->callAction('create', data: supplyPaymentData())->assertHasNoActionErrors();
    $payment = SupplierPayment::sole();
    $view = Livewire::test(ManageSupplierPayments::class)->mountTableAction('view', $payment)->assertSet('mountedActions.0.name', 'view');
    expect($view->instance()->mountedActionSchema0->toHtml())->toContain('SUP-INV-123', 'Reference Supplier');
    Livewire::test(ManageSupplierPayments::class)
        ->callTableAction('edit', $payment, data: supplyPaymentData(['amount' => '375.50', 'notes' => 'Corrected receipt']))->assertHasNoActionErrors();
    expect($payment->fresh()->amount)->toBe('375.50');
    $cheque = app(SupplierPaymentService::class)->save(new SupplierPayment, supplyChequeData(['cheque_date' => '2026-11-12']));
    Livewire::test(ManageSupplierPayments::class)->searchTable('SUP-INV-123')->assertCanSeeTableRecords([$payment, $cheque]);
    Livewire::test(ManageSupplierPayments::class)->filterTable('status', 'paid')->assertCanSeeTableRecords([$payment])->assertCanNotSeeTableRecords([$cheque]);
    Livewire::test(ManageSupplierPayments::class)->resetTableFilters()->filterTable('due_cheques')->assertCanSeeTableRecords([$cheque])->assertCanNotSeeTableRecords([$payment]);
    Livewire::test(ManageSupplierPayments::class)->resetTableFilters()->callTableAction('delete', $payment)->assertHasNoActionErrors();
    expect($payment->fresh()->trashed())->toBeTrue();
});

it('upgrades menu and matching existing grants idempotently without granting unrelated roles', function (): void {
    $user = userWithPermissions('isms_suppliers.access', 'isms_suppliers.view');
    currentTestTenant()->entitlements()->sync(Permission::whereIn('name', ['isms_suppliers.access', 'isms_suppliers.view'])->pluck('id'));
    $unrelated = userWithPermissions('pos.access');
    $migration = require database_path('migrations/2026_11_14_000002_register_supplier_payment_menu.php');
    $migration->up();
    $migration->up();
    $user->flushPermissionCache();
    expect($user->hasPermissionTo('isms_supplier_payments.access'))->toBeTrue()
        ->and($user->hasPermissionTo('isms_supplier_payments.view'))->toBeTrue()
        ->and($user->hasPermissionTo('isms_supplier_payments.create'))->toBeFalse()
        ->and($user->hasPermissionTo('isms_supplier_payments.export'))->toBeFalse()
        ->and($unrelated->hasPermissionTo('isms_supplier_payments.access'))->toBeFalse()
        ->and(MenuItem::where('module_key', 'isms_supplier_payments')->count())->toBe(1);
});

it('creates cheques and custom tenders through the live form schema', function (): void {
    Livewire::test(ManageSupplierPayments::class)->callAction('create', data: supplyChequeData())->assertHasNoActionErrors();
    $cheque = SupplierPayment::sole();
    expect($cheque->cheque_date->toDateString())->toBe('2026-11-20');
    $view = Livewire::test(ManageSupplierPayments::class)->mountTableAction('view', $cheque);
    expect($view->instance()->mountedActionSchema0->toHtml())->toContain('000123', 'Example Bank');

    $method = PaymentMethod::create(['code' => 'mobile_wallet', 'name' => 'Mobile wallet', 'is_active' => true, 'fields' => [
        ['key' => 'provider', 'label' => 'Wallet provider', 'type' => 'dropdown', 'required' => true, 'options' => ['Provider A', 'Provider B']],
    ]]);
    Livewire::test(ManageSupplierPayments::class)->callAction('create', data: supplyPaymentData([
        'payment_method_id' => $method->id, 'custom_fields' => ['provider' => 'Provider A'],
    ]))->assertHasNoActionErrors();
    expect(SupplierPayment::where('payment_method_id', $method->id)->sole()->custom_fields)->toBe(['provider' => 'Provider A']);
});

it('separates settled and pending totals and applies table filters to the summary cards', function (): void {
    $service = app(SupplierPaymentService::class);
    $service->save(new SupplierPayment, supplyPaymentData(['amount' => '123.45']));
    $service->save(new SupplierPayment, supplyChequeData(['amount' => '456.78', 'cheque_date' => '2026-11-12']));
    $service->save(new SupplierPayment, supplyPaymentData(['status' => 'cancelled', 'settled_date' => null, 'status_reason' => 'Stopped', 'amount' => '999.99']));
    Livewire::withoutLazyLoading()->test(SupplierPaymentOverview::class, ['tableFilters' => []])
        ->assertSee('123.45')->assertSee('456.78')->assertDontSee('999.99');
    Livewire::withoutLazyLoading()->test(SupplierPaymentOverview::class, ['tableFilters' => ['status' => ['value' => 'paid']]])
        ->assertSee('123.45')->assertDontSee('456.78');
});

it('shows daily countdown cards for pending cheques maturing within ten days', function (): void {
    $service = app(SupplierPaymentService::class);
    $service->save(new SupplierPayment, supplyChequeData([
        'cheque_number' => 'MAT-10',
        'cheque_date' => '2026-11-24',
    ]));
    $service->save(new SupplierPayment, supplyChequeData([
        'cheque_number' => 'MAT-11',
        'cheque_date' => '2026-11-25',
    ]));
    $service->save(new SupplierPayment, supplyChequeData([
        'cheque_number' => 'MAT-6',
        'cheque_date' => '2026-11-20',
    ]));
    $service->save(new SupplierPayment, supplyChequeData([
        'cheque_number' => 'MAT-3',
        'cheque_date' => '2026-11-17',
    ]));
    $service->save(new SupplierPayment, supplyChequeData([
        'cheque_number' => 'MAT-OVERDUE',
        'cheque_date' => '2026-11-13',
    ]));

    Livewire::withoutLazyLoading()->test(SupplierPaymentOverview::class, ['tableFilters' => []])
        ->assertSee('Cheque Maturity Alerts')
        ->assertSee('4 cheques maturing soon or overdue')
        ->assertSee('MAT-10')
        ->assertSee('10D LEFT')
        ->assertSee('6D LEFT')
        ->assertSee('3D LEFT')
        ->assertSee('MAT-OVERDUE')
        ->assertSee('1D OVERDUE')
        ->assertSee('spm-alert-card--success')
        ->assertSee('spm-alert-card--warning')
        ->assertSee('spm-alert-card--danger')
        ->assertDontSee('MAT-11');

    Carbon::setTestNow('2026-11-15 12:00:00');

    Livewire::withoutLazyLoading()->test(SupplierPaymentOverview::class, ['tableFilters' => []])
        ->assertSee('MAT-10')
        ->assertSee('9D LEFT');
});

it('respects the workspace entitlement ceiling even for a full administrator', function (): void {
    currentTestTenant()->entitlements()->sync([Permission::where('name', 'pos.access')->value('id')]);
    currentTestTenant()->flushEntitlementCache();
    expect(SupplierPaymentResource::canViewAny())->toBeFalse();
    expect(fn () => app(SupplierPaymentService::class)->save(new SupplierPayment, supplyPaymentData()))->toThrow(HttpException::class);
    Livewire::test(ManageSupplierPayments::class)->assertForbidden();
});

it('preserves user-only grants denials and existing payment overrides when upgrading', function (): void {
    $user = userWithPermissions('isms_suppliers.access', 'isms_suppliers.view');
    $user->permissionOverrides()->attach(Permission::where('name', 'isms_suppliers.access')->value('id'), ['type' => 'deny', 'granted_at' => now()]);
    $user->permissionOverrides()->attach(Permission::where('name', 'isms_suppliers.create')->value('id'), ['type' => 'allow', 'granted_at' => now()]);
    $user->permissionOverrides()->attach(Permission::where('name', 'isms_supplier_payments.view')->value('id'), ['type' => 'deny', 'granted_at' => now()]);
    $user->flushPermissionCache();
    $user->cachedPermissionNames();
    $migration = require database_path('migrations/2026_11_14_000002_register_supplier_payment_menu.php');
    $migration->up();
    $migration->up();
    expect($user->hasPermissionTo('isms_supplier_payments.access'))->toBeFalse()
        ->and($user->hasPermissionTo('isms_supplier_payments.create'))->toBeTrue()
        ->and($user->hasPermissionTo('isms_supplier_payments.view'))->toBeFalse();
});

it('keeps payment evidence paths portable during workspace backup and restore', function (): void {
    $row = ['attachment_path' => 'tenants/123/supplier-payments/receipt.pdf',
        'custom_fields' => json_encode(['advice' => 'tenants/123/supplier-payments/advice.pdf', 'reference' => 'WALLET-1', 'fee' => 2.5])];
    $exported = TransferFiles::rewrite($row);
    expect($exported['attachment_path'])->toBe('business-files/supplier-payments/receipt.pdf')
        ->and(json_decode($exported['custom_fields'], true)['advice'])->toBe('business-files/supplier-payments/advice.pdf');
    $restored = TransferFiles::rewrite($exported, 456);
    expect($restored['attachment_path'])->toBe('tenants/456/supplier-payments/receipt.pdf')
        ->and(json_decode($restored['custom_fields'], true))->toBe([
            'advice' => 'tenants/456/supplier-payments/advice.pdf', 'reference' => 'WALLET-1', 'fee' => 2.5,
        ]);
});
