<?php

use App\Filament\Central\Resources\TenantResource;
use App\Filament\Central\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Central\Resources\TenantResource\Pages\ManageTenantData;
use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\Central\TenantDataPurge;
use App\Models\Customers\Customer;
use App\Services\CurrentContext;
use App\Services\Tenancy\DataPurge\DataPurgeService;
use App\Services\Tenancy\DataPurge\PurgeCatalog;
use App\Services\Tenancy\DataPurge\PurgePlanner;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Master Control → tenant → Data ({@see ManageTenantData}): the screen an
 * operator drives a purge from. The engine itself is covered by
 * tests/Feature/Tenancy/TenantDataPurgeTest.php; this covers the flow the
 * page performs — preview, password + countdown confirmation, history,
 * restore, download — on the central guard with no tenant bound.
 * Helper functions are prefixed `tdpg` and kept local to this file.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
    Storage::fake('local');
});

function tdpgAdmin(): CentralAdmin
{
    return CentralAdmin::create([
        'name' => 'Landlord',
        'email' => 'landlord-'.uniqid().'@vellix.test',
        'password' => bcrypt('password'),
        'is_active' => true,
    ]);
}

/** A tenant with a couple of customers to purge. */
function tdpgTenant(int $customers = 2): Tenant
{
    $tenant = Tenant::create(['name' => 'Mountview', 'slug' => 'mountview-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);

    app(CurrentContext::class)->runForTenant($tenant, function () use ($customers): void {
        (new LookupSeeder)->run();

        for ($i = 1; $i <= $customers; $i++) {
            Customer::create(['business_name' => "Customer {$i}", 'phone' => '07700000'.$i, 'is_active' => true]);
        }
    });

    return $tenant;
}

function tdpgCustomers(Tenant $tenant): int
{
    return DB::table('customers')->where('tenant_id', $tenant->id)->count();
}

function tdpgPurgeCustomers(Tenant $tenant, CentralAdmin $admin): TenantDataPurge
{
    $selections = app(PurgeCatalog::class)->normalize([['key' => 'customers']], $tenant->id);
    $plan = app(PurgePlanner::class)->plan($tenant->id, $selections);

    return app(DataPurgeService::class)->execute($tenant, $selections, $plan->fingerprint, $admin, false, null);
}

it('shows Settings, Entitlements and Data as the tenant\'s tabs, and no longer offers the old reset action', function (): void {
    $this->actingAs(tdpgAdmin(), 'central');
    $tenant = tdpgTenant();

    $page = Livewire::test(ManageTenantData::class, ['record' => $tenant->getKey()])->assertSuccessful();

    expect(collect(TenantResource::getRecordSubNavigation($page->instance()))->map->getLabel()->all())->toBe(['Settings', 'Entitlements', 'Data', 'Database']);

    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])
        ->assertActionDoesNotExist('resetTenantData');
});

it('lists every category with its live row count', function (): void {
    $this->actingAs(tdpgAdmin(), 'central');
    $tenant = tdpgTenant(customers: 3);

    Livewire::test(ManageTenantData::class, ['record' => $tenant->getKey()])
        ->assertSee('Invoices & POS sales')
        ->assertSee('Products, categories & bundles')
        ->assertSee('Master data')
        ->assertSee('3 rows');
});

it('previews a selection, then purges it with the operator password once the countdown is over', function (): void {
    $this->actingAs($admin = tdpgAdmin(), 'central');
    $tenant = tdpgTenant();

    $page = Livewire::test(ManageTenantData::class, ['record' => $tenant->getKey()])
        ->set('selected.customers', true)
        ->call('preview')
        ->assertSet('tab', 'preview')
        ->assertSee('Total: 2 records will be permanently deleted.');

    expect(tdpgCustomers($tenant))->toBe(2);

    $this->travel(5)->seconds();

    $page->callAction('purge', data: ['password' => 'password', 'continue_numbering' => false, 'note' => 'Go-live clean-up'])
        ->assertHasNoActionErrors()
        ->assertSet('tab', 'history')
        ->assertSet('plan', null);

    $purge = TenantDataPurge::query()->where('tenant_id', $tenant->id)->sole();

    expect(tdpgCustomers($tenant))->toBe(0)
        ->and($purge->total_rows)->toBe(2)
        ->and($purge->note)->toBe('Go-live clean-up')
        ->and($purge->central_admin_id)->toBe($admin->id);
});

it('gives the confirmation modals somewhere to open on every tab', function (): void {
    $this->actingAs(tdpgAdmin(), 'central');
    $tenant = tdpgTenant();

    // A HasTable page leaves its action modals to the table, which only renders
    // on History — the preview's purge button would open nothing without the
    // page's own modal container.
    Livewire::test(ManageTenantData::class, ['record' => $tenant->getKey()])
        ->set('selected.customers', true)
        ->call('preview')
        ->assertSeeHtml('wire:partial="action-modals"')
        ->call('showTab', 'history')
        ->assertSeeHtml('wire:partial="action-modals"');
});

it('refuses a wrong password', function (): void {
    $this->actingAs(tdpgAdmin(), 'central');
    $tenant = tdpgTenant();

    $page = Livewire::test(ManageTenantData::class, ['record' => $tenant->getKey()])
        ->set('selected.customers', true)
        ->call('preview');

    $this->travel(5)->seconds();

    $page->callAction('purge', data: ['password' => 'not-my-password'])
        ->assertHasActionErrors(['password']);

    expect(tdpgCustomers($tenant))->toBe(2);
});

it('refuses a confirmation sent before the countdown is over', function (): void {
    $this->actingAs(tdpgAdmin(), 'central');
    $tenant = tdpgTenant();

    Livewire::test(ManageTenantData::class, ['record' => $tenant->getKey()])
        ->set('selected.customers', true)
        ->call('preview')
        ->callAction('purge', data: ['password' => 'password'])
        ->assertNotified('This confirmation can no longer be used')
        ->assertSet('tab', 'select');

    expect(tdpgCustomers($tenant))->toBe(2)
        ->and(TenantDataPurge::count())->toBe(0);
});

it('applies the filters picked on the page', function (): void {
    $this->actingAs(tdpgAdmin(), 'central');
    $tenant = tdpgTenant();
    DB::table('customers')->where('tenant_id', $tenant->id)->where('business_name', 'Customer 1')->update(['created_at' => '2025-03-10 09:00:00']);

    $page = Livewire::test(ManageTenantData::class, ['record' => $tenant->getKey()])
        ->set('selected.customers', true)
        ->set('filters.customers.date.from', '2025-03-01')
        ->set('filters.customers.date.to', '2025-03-31')
        ->call('preview')
        ->assertSee('Total: 1 records will be permanently deleted.');

    $this->travel(5)->seconds();
    $page->callAction('purge', data: ['password' => 'password'])->assertHasNoActionErrors();

    expect(DB::table('customers')->where('tenant_id', $tenant->id)->pluck('business_name')->all())->toBe(['Customer 2']);
});

it('says so when a selection matches nothing', function (): void {
    $this->actingAs(tdpgAdmin(), 'central');
    $tenant = tdpgTenant();

    Livewire::test(ManageTenantData::class, ['record' => $tenant->getKey()])
        ->set('selected.sales_orders', true)
        ->call('preview')
        ->assertSet('tab', 'select')
        ->assertSet('previewError', 'Nothing matches this selection, so there is no data to delete.');
});

it('lists purges in History and restores one after its dry run', function (): void {
    $this->actingAs($admin = tdpgAdmin(), 'central');
    $tenant = tdpgTenant();
    $purge = tdpgPurgeCustomers($tenant, $admin);

    $page = Livewire::test(ManageTenantData::class, ['record' => $tenant->getKey()])
        ->call('showTab', 'history')
        ->assertCanSeeTableRecords([$purge])
        ->mountTableAction('restore', $purge)
        ->assertSet('restoreReport.total_restored', 2);

    $this->travel(5)->seconds();

    $page->setTableActionData(['password' => 'password'])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect(tdpgCustomers($tenant))->toBe(2)
        ->and($purge->refresh()->status)->toBe(TenantDataPurge::STATUS_RESTORED)
        ->and($purge->restored_by)->toBe($admin->id);
});

it('downloads a backup for its own tenant only, and audits the download', function (): void {
    $this->actingAs($admin = tdpgAdmin(), 'central');
    $tenant = tdpgTenant();
    $purge = tdpgPurgeCustomers($tenant, $admin);
    $other = tdpgTenant();

    $this->get(route('filament.central.tenants.data-backup.download', ['tenant' => $tenant, 'purge' => $purge]))
        ->assertOk()
        ->assertDownload("purge-{$tenant->slug}-{$purge->uuid}.ndjson.gz");

    expect(DB::table('audit_logs')->where('action', 'tenant.data_backup_downloaded')->where('tenant_id', $tenant->id)->exists())->toBeTrue();

    $this->get(route('filament.central.tenants.data-backup.download', ['tenant' => $other, 'purge' => $purge]))
        ->assertNotFound();
});

it('keeps backups away from anyone who is not a signed-in central admin', function (): void {
    $admin = tdpgAdmin();
    $tenant = tdpgTenant();
    $purge = tdpgPurgeCustomers($tenant, $admin);

    $this->get(route('filament.central.tenants.data-backup.download', ['tenant' => $tenant, 'purge' => $purge]))
        ->assertRedirect();
});
