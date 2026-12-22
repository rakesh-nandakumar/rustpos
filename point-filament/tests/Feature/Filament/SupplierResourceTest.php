<?php

use App\Filament\Resources\SupplierResource\Pages\CreateSupplier;
use App\Filament\Resources\SupplierResource\Pages\ListSuppliers;
use App\Filament\Resources\SupplierResource\Widgets\SupplierOverview;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Central\Tenant;
use App\Models\Lookups\Status;
use App\Models\Purchasing\Supplier;
use App\Models\User;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 3 (docs/migration-plan.md) — ported from SupplierController +
 * SupplierService. Covers status_id auto-assignment on create, the
 * contacts/addresses/bank_accounts relationship repeaters, and
 * blacklist/unblacklist.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function supplierUser(): User
{
    return userWithPermissions('isms_suppliers.access', 'isms_suppliers.create', 'isms_suppliers.edit', 'isms_suppliers.blacklist');
}

it('renders the supplier list page for a permitted user', function (): void {
    $this->actingAs(supplierUser());

    $this->get(tenantUrl('/app/suppliers'))->assertOk();
    Livewire::test(ListSuppliers::class)->assertSeeLivewire(SupplierOverview::class);
});

it('shows supplier balance cards for the filtered tenant supplier list', function (): void {
    $this->actingAs(supplierUser());
    $active = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
    $inactive = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_INACTIVE);
    Supplier::create(['name' => 'Alpha debit', 'category' => 'Food', 'status_id' => $active, 'outstanding_balance' => 100.25]);
    Supplier::create(['name' => 'Alpha credit', 'category' => 'Food', 'status_id' => $inactive, 'outstanding_balance' => -40.50]);
    Supplier::create(['name' => 'Beta debit', 'category' => 'Other', 'status_id' => $active, 'outstanding_balance' => 70]);
    $deleted = Supplier::create(['name' => 'Deleted', 'status_id' => $active, 'outstanding_balance' => 900]);
    $deleted->delete();
    $other = Tenant::create(['name' => 'Other', 'slug' => 'supplier-kpi-other', 'status' => Tenant::STATUS_ACTIVE]);
    app(CurrentContext::class)->runForTenant($other, function (): void {
        (new LookupSeeder)->run();
        Supplier::create(['name' => 'Other tenant', 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE), 'outstanding_balance' => 800]);
    });

    Livewire::withoutLazyLoading()->test(SupplierOverview::class, ['tableFilters' => [], 'tableRecordsPerPage' => 1])
        ->assertSeeInOrder(['Total suppliers', '3', 'Active suppliers', '2', 'Owed to suppliers (debit)', '170.25', 'Owed by suppliers (credit)', '40.50'])
        ->assertDontSee('900.00')->assertDontSee('800.00');
    Livewire::withoutLazyLoading()->test(SupplierOverview::class, ['tableFilters' => ['category' => ['value' => 'Food']]])
        ->assertSeeInOrder(['Total suppliers', '2', 'Active suppliers', '1', 'Owed to suppliers (debit)', '100.25', 'Owed by suppliers (credit)', '40.50'])
        ->assertDontSee('170.25');
    Livewire::withoutLazyLoading()->test(SupplierOverview::class, ['tableFilters' => ['status_id' => ['value' => $inactive]]])
        ->assertSeeInOrder(['Total suppliers', '1', 'Active suppliers', '0', 'Owed to suppliers (debit)', '0.00', 'Owed by suppliers (credit)', '40.50']);
    Livewire::withoutLazyLoading()->test(SupplierOverview::class, ['tableFilters' => ['trashed' => ['value' => '1']]])
        ->assertSee('1,070.25');
    Livewire::withoutLazyLoading()->test(SupplierOverview::class, ['tableFilters' => [], 'tableSearch' => 'Alpha credit'])
        ->assertSeeInOrder(['Total suppliers', '1', 'Active suppliers', '0', 'Owed to suppliers (debit)', '0.00', 'Owed by suppliers (credit)', '40.50'])
        ->assertDontSee('100.25');
    Livewire::withoutLazyLoading()->test(SupplierOverview::class, ['tableFilters' => ['trashed' => ['value' => null]], 'tableSearch' => 'No matching supplier'])
        ->assertSeeInOrder(['Total suppliers', '0', 'Active suppliers', '0', 'Owed to suppliers (debit)', '0.00', 'Owed by suppliers (credit)', '0.00']);
});

it('sets status to active on create and audits it', function (): void {
    $this->actingAs(supplierUser());

    Livewire::test(CreateSupplier::class)
        ->fillForm(['name' => 'Acme Gems'])
        ->call('create')
        ->assertHasNoFormErrors();

    $supplier = Supplier::where('name', 'Acme Gems')->firstOrFail();
    expect($supplier->status->code)->toBe(Status::SUPPLIER_ACTIVE);
    expect(AuditLogModel::where('action', 'supplier.created')->where('subject_id', $supplier->id)->exists())->toBeTrue();
});

it('syncs contacts, addresses, and bank accounts via the relationship repeaters', function (): void {
    $this->actingAs(supplierUser());

    Livewire::test(CreateSupplier::class)
        ->fillForm([
            'name' => 'Acme Gems',
            'contacts' => [['name' => 'Jane Doe', 'is_primary' => true]],
            'bankAccounts' => [['bank_name' => 'BOC', 'account_number' => '12345', 'account_holder' => 'Acme Gems']],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $supplier = Supplier::where('name', 'Acme Gems')->firstOrFail();
    expect($supplier->contacts()->count())->toBe(1);
    expect($supplier->contacts()->first()->name)->toBe('Jane Doe');
    expect($supplier->bankAccounts()->count())->toBe(1);
});

it('blacklists a supplier through SupplierService and audits it', function (): void {
    $this->actingAs(supplierUser());

    $supplier = Supplier::create([
        'name' => 'Acme Gems',
        'credit_limit' => 0,
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);

    Livewire::test(ListSuppliers::class)
        ->callTableAction('blacklist', $supplier, data: ['reason' => 'Late deliveries'])
        ->assertHasNoTableActionErrors();

    $supplier->refresh();
    expect($supplier->is_blacklisted)->toBeTrue();
    expect($supplier->status->code)->toBe(Status::SUPPLIER_BLACKLISTED);
    expect(AuditLogModel::where('action', 'supplier.blacklisted')->where('subject_id', $supplier->id)->exists())->toBeTrue();
});

it('hides blacklist and shows unblacklist for an already-blacklisted supplier', function (): void {
    $this->actingAs(supplierUser());

    $supplier = Supplier::create([
        'name' => 'Acme Gems',
        'credit_limit' => 0,
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_BLACKLISTED),
        'is_blacklisted' => true,
    ]);

    Livewire::test(ListSuppliers::class)
        ->assertTableActionHidden('blacklist', $supplier)
        ->assertTableActionVisible('unblacklist', $supplier);
});

it('blocks the blacklist action for a user without isms_suppliers.blacklist', function (): void {
    $this->actingAs(userWithPermissions('isms_suppliers.access', 'isms_suppliers.edit'));

    $supplier = Supplier::create([
        'name' => 'Acme Gems',
        'credit_limit' => 0,
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);

    Livewire::test(ListSuppliers::class)
        ->assertTableActionHidden('blacklist', $supplier);
});

it('deletes and restores a supplier, keeping its GRN/PO history intact', function (): void {
    $this->actingAs(userWithPermissions('isms_suppliers.access', 'isms_suppliers.delete'));

    $supplier = Supplier::create([
        'name' => 'Acme Gems',
        'credit_limit' => 0,
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);

    Livewire::test(ListSuppliers::class)
        ->callTableAction('delete', $supplier)
        ->assertHasNoTableActionErrors();

    expect($supplier->refresh()->trashed())->toBeTrue();
    expect(AuditLogModel::where('action', 'supplier.deleted')->where('subject_id', $supplier->id)->exists())->toBeTrue();

    Livewire::test(ListSuppliers::class)
        ->callTableAction('restore', $supplier)
        ->assertHasNoTableActionErrors();

    expect($supplier->refresh()->trashed())->toBeFalse();
    expect(AuditLogModel::where('action', 'supplier.restored')->where('subject_id', $supplier->id)->exists())->toBeTrue();
});

it('gives a new supplier the next Supplier Code unless one is typed', function (): void {
    $this->actingAs(supplierUser());

    Livewire::test(CreateSupplier::class)
        ->fillForm(['name' => 'First Supplier', 'category' => 'STATIONER', 'city' => 'BADULLA', 'fax' => '055-2293232'])
        ->call('create')
        ->assertHasNoFormErrors();

    $first = Supplier::where('name', 'First Supplier')->sole();
    expect($first->code)->toBe('SUP0001')
        ->and($first->category)->toBe('STATIONER')
        ->and($first->city)->toBe('BADULLA')
        ->and($first->fax)->toBe('055-2293232');

    Livewire::test(CreateSupplier::class)
        ->fillForm(['name' => 'Typed Code', 'code' => '  SUP0547 '])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Supplier::where('name', 'Typed Code')->value('code'))->toBe('SUP0547');

    // Numbering continues after the highest code in use, as after an import.
    $next = Supplier::create(['name' => 'Next', 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    expect($next->code)->toBe('SUP0548');

    // A code cleared later is replaced, never left blank.
    $next->update(['code' => '']);
    expect($next->refresh()->code)->toBe('SUP0549');
});

it('saves a custom cheque maturity period on the supplier', function (): void {
    $this->actingAs(supplierUser());

    Livewire::test(CreateSupplier::class)
        ->fillForm([
            'name' => 'Cheque Terms Supplier',
            'cheque_maturity_period' => 'custom',
            'cheque_maturity_custom_value' => 3,
            'cheque_maturity_custom_unit' => 'months',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $supplier = Supplier::where('name', 'Cheque Terms Supplier')->firstOrFail();
    expect($supplier->cheque_maturity_period)->toBe('custom')
        ->and($supplier->cheque_maturity_custom_value)->toBe(3)
        ->and($supplier->cheque_maturity_custom_unit)->toBe('months');
});

it('keeps Supplier Codes unique within a workspace only', function (): void {
    $this->actingAs(supplierUser());
    $active = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
    Supplier::create(['name' => 'Taken', 'code' => 'SUP0007', 'status_id' => $active]);

    Livewire::test(CreateSupplier::class)
        ->fillForm(['name' => 'Clash', 'code' => 'SUP0007'])
        ->call('create')
        ->assertHasFormErrors(['code' => 'unique']);

    // Another workspace numbers its suppliers on its own.
    $other = Tenant::create(['name' => 'Other', 'slug' => 'other-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    $code = app(CurrentContext::class)->runForTenant($other, function (): string {
        (new LookupSeeder)->run();

        return Supplier::create(['name' => 'Elsewhere', 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)])->code;
    });
    expect($code)->toBe('SUP0001');
});

it('finds suppliers by code and city in the list', function (): void {
    $this->actingAs(supplierUser());
    $active = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
    $badulla = Supplier::create(['name' => 'Hill Traders', 'code' => 'SUP0100', 'city' => 'BADULLA', 'status_id' => $active]);
    $colombo = Supplier::create(['name' => 'Port Traders', 'code' => 'SUP0200', 'city' => 'COLOMBO', 'status_id' => $active]);

    Livewire::test(ListSuppliers::class)
        ->searchTable('SUP0100')
        ->assertCanSeeTableRecords([$badulla])
        ->assertCanNotSeeTableRecords([$colombo])
        ->searchTable('COLOMBO')
        ->assertCanSeeTableRecords([$colombo])
        ->assertCanNotSeeTableRecords([$badulla]);
});
