<?php

use App\Filament\Central\Pages\StorageSettings;
use App\Filament\Central\Resources\CentralAdminResource\Pages\CreateCentralAdmin;
use App\Filament\Central\Resources\CentralAdminResource\Pages\EditCentralAdmin;
use App\Filament\Central\Resources\CentralAdminResource\Pages\ListCentralAdmins;
use App\Filament\Central\Resources\TenantResource;
use App\Filament\Central\Resources\TenantResource\Pages\CreateTenant;
use App\Filament\Central\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Central\Resources\TenantResource\Pages\ListTenants;
use App\Filament\Central\Resources\TenantResource\Pages\ManageTenantEntitlements;
use App\Filament\Central\Resources\TenantResource\RelationManagers\AuditLogsRelationManager;
use App\Filament\Central\Resources\TenantResource\RelationManagers\BranchesRelationManager;
use App\Filament\Central\Resources\TenantResource\RelationManagers\CardMachinesRelationManager;
use App\Filament\Central\Resources\TenantResource\RelationManagers\RolesRelationManager;
use App\Filament\Central\Resources\TenantResource\RelationManagers\TillsRelationManager;
use App\Filament\Central\Resources\TenantResource\RelationManagers\UsersRelationManager;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Central\CentralAdmin;
use App\Models\Central\StorageSetting;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Sales\CardMachine;
use App\Models\Sales\CardMachineMovement;
use App\Models\Sales\Till;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\PermissionCatalog;
use App\Services\Storage\StorageConfig;
use App\Services\Tenancy\DatabaseTransfer\TestServerMigrationService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * Phase 10 (docs/migration-plan.md) — the central/landlord panel, ported from
 * Central\{TenantController,TenantEntitlementController,BranchManagementController,
 * TillManagementController,StorageController,ImpersonationController}.
 *
 * These run on the CENTRAL guard with no tenant bound (asCentral()), which is
 * the context TenantScope passes through for.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
});

function centralAdmin(): CentralAdmin
{
    return CentralAdmin::create([
        'name' => 'Landlord',
        'email' => 'landlord-'.uniqid().'@vellix.test',
        'password' => bcrypt('password'),
    ]);
}

/** A tenant other than the one the global beforeEach bound. */
function otherTenant(string $name = 'Acme Corp'): Tenant
{
    return Tenant::create([
        'name' => $name,
        'slug' => 'acme-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);
}

it('lists tenants for an authenticated central admin', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    Livewire::test(ListTenants::class)->assertCanSeeTableRecords([$tenant]);
});

it('suspends and resumes a tenant', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    expect($tenant->isSuspended())->toBeFalse();

    Livewire::test(ListTenants::class)
        ->callTableAction('suspend', $tenant)
        ->assertHasNoTableActionErrors();

    expect($tenant->refresh()->status)->toBe(Tenant::STATUS_SUSPENDED);

    Livewire::test(ListTenants::class)
        ->callTableAction('resume', $tenant)
        ->assertHasNoTableActionErrors();

    expect($tenant->refresh()->status)->toBe(Tenant::STATUS_ACTIVE);
});

it('hides suspend for an already-suspended tenant and resume for an active one', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $active = otherTenant('Active Co');
    $suspended = otherTenant('Suspended Co');
    $suspended->update(['status' => Tenant::STATUS_SUSPENDED]);

    Livewire::test(ListTenants::class)
        ->assertTableActionHidden('resume', $active)
        ->assertTableActionHidden('suspend', $suspended);
});

it('sets a tenant entitlement ceiling and flushes its cache', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $names = Permission::query()->orderBy('name')->limit(3)->pluck('name')->all();

    TenantResource::updateEntitlements($tenant, $names);

    expect($tenant->entitlements()->count())->toBe(3);
    // entitledPermissionNames() is cached; updateEntitlements must have
    // flushed it, or this would return the pre-sync (empty) set.
    expect($tenant->refresh()->entitledPermissionNames())->toEqualCanonicalizing($names);
});

it('replaces the ceiling wholesale rather than adding to it', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $all = Permission::query()->orderBy('name')->limit(4)->pluck('name')->all();

    TenantResource::updateEntitlements($tenant, $all);
    expect($tenant->refresh()->entitledPermissionNames())->toHaveCount(4);

    TenantResource::updateEntitlements($tenant, [$all[0]]);
    expect($tenant->refresh()->entitledPermissionNames())->toBe([$all[0]]);
});

it('does not replace existing entitlements when a selected permission is unregistered', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $existing = Permission::query()->value('name');

    TenantResource::updateEntitlements($tenant, [$existing]);

    expect(fn () => TenantResource::updateEntitlements($tenant, [$existing, 'missing.permission']))
        ->toThrow(ValidationException::class);

    expect($tenant->refresh()->entitledPermissionNames())->toBe([$existing]);
});

it('provisions a new tenant with an administrator', function (): void {
    $this->actingAs(centralAdmin(), 'central');

    Livewire::test(CreateTenant::class)
        ->fillForm([
            'name' => 'Brand New Co',
            'slug' => 'BrandNew',
            'admin_name' => 'Owner Person',
            'admin_email' => 'owner@brandnew.test',
            'is_ta_enabled' => true,
            'ta_percentage' => 12.5,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $tenant = Tenant::where('name', 'Brand New Co')->firstOrFail();

    // Slug is lower-cased on save, matching the controller's Str::lower().
    expect($tenant->slug)->toBe('brandnew');
    expect($tenant->status)->toBe(Tenant::STATUS_ACTIVE);
    expect($tenant->is_ta_enabled)->toBeTrue()
        ->and($tenant->ta_percentage)->toBe('12.50');

    // The provisioner created the owner inside the new tenant's scope.
    $owner = app(CurrentContext::class)->runForTenant(
        $tenant,
        fn () => User::where('email', 'owner@brandnew.test')->first(),
    );
    expect($owner)->not->toBeNull();
});

it('rejects a duplicate tenant slug', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $existing = otherTenant();

    Livewire::test(CreateTenant::class)
        ->fillForm([
            'name' => 'Clashing Co',
            'slug' => $existing->slug,
            'admin_name' => 'Someone',
            'admin_email' => 'someone@clash.test',
        ])
        ->call('create')
        ->assertHasFormErrors(['slug']);
});

it('keeps day-to-day preferences and feature switches off Master Control Settings', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    // Features moved to the Entitlements tab; preferences to the business's
    // own Business Settings (tests/Feature/Filament/BusinessSettingsTest.php).
    $page = Livewire::test(EditTenant::class, ['record' => $tenant->getKey()]);

    foreach ([
        'settings.pos.default_layout', 'settings.pos.checkout_keypad', 'settings.pos.loyalty_enabled',
        'settings.pos.default_product_attributes', 'settings.sales_order.auto_invoice', 'settings.ai.recommendations_enabled',
        'settings.theme.preset', 'settings.branding.app_name', 'settings.invoice.business_name',
    ] as $field) {
        $page->assertFormFieldDoesNotExist($field);
    }

    $page->assertFormFieldExists('settings.invoice.tin')
        ->assertFormFieldExists('settings.locale.currency')
        ->assertFormFieldExists('settings.inventory.tracking_mode');
});

it('saves the TIN from Business identity, shown whether or not the tenant is VAT-registered', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])
        ->fillForm(['settings' => ['invoice' => ['vat_enabled' => false]]])
        // Unlike the VAT number, it is never hidden behind the VAT switch.
        ->assertFormFieldIsVisible('settings.invoice.tin')
        ->fillForm(['settings' => ['invoice' => ['tin' => '409876543']]])
        ->call('saveSection', 'invoice');

    expect($tenant->refresh()->settingsRow->invoice_tin)->toBe('409876543');
});

it('saves tenant settings through the flat-column mapping', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])
        ->fillForm([
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'settings' => [
                'invoice' => ['tin' => '409876543', 'vat_enabled' => true, 'tax_registration_no' => 'VAT-1'],
                'locale' => ['timezone' => 'Asia/Colombo'],
                'inventory' => ['cost_tracking_mode' => 'required'],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $settings = $tenant->refresh()->settingsRow;

    expect($settings->invoice_tin)->toBe('409876543')
        ->and((bool) $settings->invoice_vat_enabled)->toBeTrue()
        ->and($settings->invoice_tax_registration_no)->toBe('VAT-1')
        ->and($settings->locale_timezone)->toBe('Asia/Colombo')
        ->and($settings->cost_tracking_mode)->toBe('required');
});

it('never overwrites what the business changed itself when Master Control saves', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $page = Livewire::test(EditTenant::class, ['record' => $tenant->getKey()]);

    // Meanwhile the business renames itself and changes a till preference.
    $tenant->settingsRow()->update(['invoice_business_name' => 'Renamed Ltd', 'pos_checkout_keypad' => false, 'pos_loyalty_enabled' => false]);

    $page->fillForm(['name' => $tenant->name, 'slug' => $tenant->slug, 'settings' => ['invoice' => ['tin' => '1']]])
        ->call('save')
        ->assertHasNoFormErrors();
    $page->call('saveSection', 'invoice');
    $page->call('saveSection', 'locale');
    $page->call('saveSection', 'inventory');

    $settings = $tenant->refresh()->settingsRow;
    expect($settings->invoice_business_name)->toBe('Renamed Ltd')
        ->and($settings->pos_checkout_keypad)->toBeFalse()
        ->and($settings->pos_loyalty_enabled)->toBeFalse()
        ->and($settings->invoice_tin)->toBe('1');
});

// ── Branch management (the deferral from Decisions Log #5/#15) ────────────

/**
 * Mount a relation manager against its owner tenant. Note the relation manager
 * is driven through its TABLE actions (callTableAction), including the header
 * create action — a standalone-mounted relation manager renders as a nested
 * Livewire component whose rows are not in its own response HTML, so the
 * html-scraping assertions (assertCanSeeTableRecords) do not apply; assert on
 * the table's query or the resulting rows instead.
 */
function relationManager(string $class, Tenant $tenant): Testable
{
    return Livewire::test($class, [
        'ownerRecord' => $tenant,
        'pageClass' => EditTenant::class,
    ]);
}

it('creates a branch for a tenant from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    relationManager(BranchesRelationManager::class, $tenant)
        ->callTableAction('create', data: ['name' => 'Colombo Main', 'address' => '14 Galle Road', 'city' => 'Colombo', 'is_active' => true]);

    $branch = Branch::withoutGlobalScopes()->where('name', 'Colombo Main')->firstOrFail();
    // The relationship stamps the owning tenant — the whole point of the rebuild,
    // and what the dead `$tenant->run()` was supposed to achieve.
    expect($branch->tenant_id)->toBe($tenant->id);
});

it('rejects a branch name already used within the same tenant', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $tenant->branches()->create(['name' => 'Duplicate', 'is_active' => true]);

    relationManager(BranchesRelationManager::class, $tenant)
        ->callTableAction('create', data: ['name' => 'Duplicate', 'is_active' => true])
        ->assertHasTableActionErrors(['name']);
});

it('allows the same branch name in two different tenants', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenantA = otherTenant('Tenant A');
    $tenantB = otherTenant('Tenant B');

    $tenantA->branches()->create(['name' => 'Main', 'is_active' => true]);

    // The uniqueness rule is per-tenant: `warehouses` holds every tenant's rows,
    // so a global unique name would stop two customers both having a "Main".
    relationManager(BranchesRelationManager::class, $tenantB)
        ->callTableAction('create', data: ['name' => 'Main', 'address' => '1 Main Street', 'is_active' => true])
        ->assertHasNoTableActionErrors();

    expect($tenantB->branches()->where('name', 'Main')->exists())->toBeTrue();
});

it('scopes the branch list to the tenant being managed', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenantA = otherTenant('Tenant A');
    $tenantB = otherTenant('Tenant B');

    $branchA = $tenantA->branches()->create(['name' => 'A Branch', 'is_active' => true]);
    $branchB = $tenantB->branches()->create(['name' => 'B Branch', 'is_active' => true]);

    $ids = relationManager(BranchesRelationManager::class, $tenantA)
        ->instance()
        ->getTable()
        ->getQuery()
        ->pluck('id')
        ->all();

    expect($ids)->toContain($branchA->id);
    expect($ids)->not->toContain($branchB->id);
});

it('deletes a branch that still has tills assigned, leaving their history intact', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $branch = $tenant->branches()->create(['name' => 'Has Tills', 'is_active' => true]);
    $till = $tenant->tills()->create([
        'identifier' => 'T-1', 'name' => 'Till One',
        'branch_id' => $branch->id, 'is_active' => true,
    ]);

    relationManager(BranchesRelationManager::class, $tenant)
        ->callTableAction('delete', $branch);

    // A branch in use is deletable now — it's a soft delete, so existing
    // tills (and any other document already pointing at it) keep resolving
    // it via ->withTrashed(); the branch just stops being offered for
    // anything new.
    expect($branch->refresh()->trashed())->toBeTrue();
    expect($till->refresh()->branch)->not->toBeNull();
});

it('restores a soft-deleted branch', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $branch = $tenant->branches()->create(['name' => 'Comes Back', 'is_active' => true]);
    $branch->delete();

    relationManager(BranchesRelationManager::class, $tenant)
        ->callTableAction('restore', $branch);

    expect($branch->refresh()->trashed())->toBeFalse();
});

it('deletes a branch that has no tills', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $branch = $tenant->branches()->create(['name' => 'No Tills', 'is_active' => true]);

    relationManager(BranchesRelationManager::class, $tenant)
        ->callTableAction('delete', $branch);

    // The source's destroy() calls $branch->delete(), and Branch soft-deletes.
    expect($branch->refresh()->trashed())->toBeTrue();
});

it('creates a "<branch name> Main Till" for a branch by default from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    relationManager(BranchesRelationManager::class, $tenant)
        ->callTableAction('create', data: [
            'name' => 'Kandy Road',
            'address' => '1 Kandy Road',
            'is_active' => true,
        ]);

    $branch = Branch::withoutGlobalScopes()->where('name', 'Kandy Road')->firstOrFail();

    // The auto-provisioned till lives in the same tenant and branch, is active
    // on day one, and carries a system-issued identifier (not a hand-typed one).
    $till = Till::withoutGlobalScopes()->where('name', 'Kandy Road Main Till')->firstOrFail();
    expect($till->tenant_id)->toBe($tenant->id);
    expect($till->branch_id)->toBe($branch->id);
    expect($till->is_active)->toBeTrue();
    expect($till->identifier)->toMatch('/^TILL-\d{5}$/');
});

it('skips the main till when the branch create toggle is switched off', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    relationManager(BranchesRelationManager::class, $tenant)
        ->callTableAction('create', data: [
            'name' => 'Galle Face',
            'address' => '2 Galle Face',
            'is_active' => true,
            'create_main_till' => false,
        ]);

    $branch = Branch::withoutGlobalScopes()->where('name', 'Galle Face')->firstOrFail();
    expect($branch->tills()->exists())->toBeFalse();
});

it('shows every till of the managed tenant in the landlord till grid', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    // Two branches, one till each. The landlord panel must see both — there is
    // no branch context on the central domain, so branch scoping must not
    // collapse the grid to a single (wrongly resolved) branch or to nothing.
    foreach (['Nugegoda', 'Negombo'] as $branchName) {
        $branch = $tenant->branches()->create(['name' => $branchName, 'is_active' => true]);
        $tenant->tills()->create([
            'identifier' => 'T-'.uniqid(),
            'name' => "$branchName Counter",
            'branch_id' => $branch->id,
            'is_active' => true,
        ]);
    }

    $ids = relationManager(TillsRelationManager::class, $tenant)
        ->instance()
        ->getTable()
        ->getQuery()
        ->pluck('id')
        ->all();

    expect($ids)->toHaveCount(2);
});

it('creates a till for a tenant from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $branch = $tenant->branches()->create(['name' => 'Till Branch', 'is_active' => true]);

    relationManager(TillsRelationManager::class, $tenant)
        ->callTableAction('create', data: [
            'name' => 'Central Till',
            'branch_id' => $branch->id,
            'is_active' => true,
        ]);

    $till = Till::withoutGlobalScopes()->where('name', 'Central Till')->firstOrFail();
    expect($till->tenant_id)->toBe($tenant->id);
    expect($till->branch_id)->toBe($branch->id);
    // Not user-typed — TILL-{seq:5} from DocumentNumberService, generated
    // inside the tenant's own context even though central has none bound.
    expect($till->identifier)->toMatch('/^TILL-\d{5}$/');
});

it('offers only the managed tenant\'s branches in the till branch picker', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenantA = otherTenant('Tenant A');
    $tenantB = otherTenant('Tenant B');

    $branchA = $tenantA->branches()->create(['name' => 'A Branch', 'is_active' => true]);
    $branchB = $tenantB->branches()->create(['name' => 'B Branch', 'is_active' => true]);

    // A landlord screen must never leak another tenant's rows into a picker.
    relationManager(TillsRelationManager::class, $tenantA)
        ->callTableAction('create', data: [
            'name' => 'Leaky Till',
            'branch_id' => $branchB->id,
            'is_active' => true,
        ])
        ->assertHasTableActionErrors(['branch_id']);

    expect(Till::withoutGlobalScopes()->where('name', 'Leaky Till')->exists())->toBeFalse();
});

it('renders the tenant edit page with its relation managers', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])->assertSuccessful();
});

it('scopes the audit log relation manager to the tenant being managed', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenantA = otherTenant('Tenant A');
    $tenantB = otherTenant('Tenant B');

    $logA = $tenantA->auditLogs()->create(['action' => 'test.a', 'context' => [], 'created_at' => now()]);
    $tenantB->auditLogs()->create(['action' => 'test.b', 'context' => [], 'created_at' => now()]);

    $ids = relationManager(AuditLogsRelationManager::class, $tenantA)
        ->instance()
        ->getTable()
        ->getQuery()
        ->pluck('id')
        ->all();

    expect($ids)->toBe([$logA->id]);
});

it('shows landlord-triggered actions in the tenant\'s audit log relation manager', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    // Central-side actions (suspend, entitlements, credential resets, ...) are
    // written into the affected tenant's own trail via TenantResource::audit(),
    // so a central admin reviewing this tab should see them alongside anything
    // the tenant's own users did.
    TenantResource::audit($tenant, 'tenant.suspended');

    $actions = relationManager(AuditLogsRelationManager::class, $tenant)
        ->instance()
        ->getTable()
        ->getQuery()
        ->pluck('action')
        ->all();

    expect($actions)->toContain('tenant.suspended');
});

// ── Storage settings ──────────────────────────────────────────────────────
//
// The multi-source registry (Master Control → Storage as a list of
// destinations tenants were individually assigned to) is gone — every tenant
// now shares one platform-wide Cloudflare R2 bucket, configured from the
// StorageSettings singleton page (falls back to CLOUDFLARE_R2_* in .env).

it('opens the storage settings page for a central admin', function (): void {
    $this->actingAs(centralAdmin(), 'central');

    Livewire::test(StorageSettings::class)->assertOk();
});

it('rejects a storage endpoint pointing at a private or loopback host', function (): void {
    // The SSRF guard: this endpoint is used server-side for every upload and
    // usage scan, so an internal host here is attacker-chosen destination
    // control, not just path control.
    expect(StorageConfig::resolvesToDisallowedHost('localhost'))->toBeTrue();
    expect(StorageConfig::resolvesToDisallowedHost('127.0.0.1'))->toBeTrue();
    expect(StorageConfig::resolvesToDisallowedHost('169.254.169.254'))->toBeTrue();
    expect(StorageConfig::resolvesToDisallowedHost('10.0.0.5'))->toBeTrue();
    expect(StorageConfig::resolvesToDisallowedHost('192.168.1.1'))->toBeTrue();
    expect(StorageConfig::resolvesToDisallowedHost('storage.example.com.local'))->toBeTrue();

    // A public address is allowed.
    expect(StorageConfig::resolvesToDisallowedHost('203.0.113.10'))->toBeFalse();
});

it('saves the platform R2 credentials, falling back to .env for anything left blank', function (): void {
    $this->actingAs(centralAdmin(), 'central');

    config()->set('filesystems.disks.r2', [
        'driver' => 's3', 'key' => 'env-key', 'secret' => 'env-secret',
        'region' => 'auto', 'bucket' => 'env-bucket', 'endpoint' => 'https://account.r2.cloudflarestorage.com',
        'url' => 'https://pub-env.r2.dev',
    ]);

    Livewire::test(StorageSettings::class)
        ->fillForm(['bucket' => 'db-bucket', 'key' => 'db-key', 'secret' => 'db-secret'])
        ->call('save');

    $config = app(StorageConfig::class)->resolve();

    expect($config['bucket'])->toBe('db-bucket')
        ->and($config['key'])->toBe('db-key')
        // Left blank in the form — inherited from .env.
        ->and($config['endpoint'])->toBe('https://account.r2.cloudflarestorage.com')
        ->and($config['url'])->toBe('https://pub-env.r2.dev');
});

it('carries a stored secret forward when the settings form leaves it blank', function (): void {
    $this->actingAs(centralAdmin(), 'central');

    Livewire::test(StorageSettings::class)
        ->fillForm(['bucket' => 'b', 'key' => 'k', 'secret' => 'super-secret'])
        ->call('save');

    Livewire::test(StorageSettings::class)
        ->fillForm(['bucket' => 'b2', 'key' => 'k', 'secret' => null])
        ->call('save');

    expect(StorageSetting::current()->decodedConfig()['secret'])->toBe('super-secret');
});

it('never sends a stored secret back to the browser when reopening the settings page', function (): void {
    $this->actingAs(centralAdmin(), 'central');

    Livewire::test(StorageSettings::class)
        ->fillForm(['bucket' => 'b', 'key' => 'k', 'secret' => 'do-not-leak'])
        ->call('save');

    $state = Livewire::test(StorageSettings::class)->get('data');

    expect($state['secret'])->toBeNull();
});

// ── Central admins (Phase 12, docs/migration-plan.md) ──────────────────────
//
// The source never had a UI for this (docs/MASTER_CONTROL.md: CLI-only via
// `central:make-admin`) — see CentralAdminResource's docblock. No RBAC layer
// applies (matching this whole panel), so these tests only cover the one
// guard that IS new here: an admin can't lock master control by deactivating
// or deleting their own account.

it('lists central admins', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $other = centralAdmin();

    Livewire::test(ListCentralAdmins::class)->assertCanSeeTableRecords([$other]);
});

it('creates a central admin with a hashed password', function (): void {
    $this->actingAs(centralAdmin(), 'central');

    Livewire::test(CreateCentralAdmin::class)
        ->fillForm([
            'name' => 'New Operator',
            'email' => 'new-operator@vellix.test',
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $admin = CentralAdmin::where('email', 'new-operator@vellix.test')->firstOrFail();
    expect($admin->password)->not->toBe('Str0ng-Passw0rd!');
    expect(Hash::check('Str0ng-Passw0rd!', $admin->password))->toBeTrue();
});

it('rejects a weak password when creating a central admin (regression: dropped Password::min(12) rule)', function (): void {
    $this->actingAs(centralAdmin(), 'central');

    Livewire::test(CreateCentralAdmin::class)
        ->fillForm([
            'name' => 'Weak Password Operator',
            'email' => 'weak-operator@vellix.test',
            'password' => 'short1',
            'password_confirmation' => 'short1',
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['password']);

    expect(CentralAdmin::where('email', 'weak-operator@vellix.test')->exists())->toBeFalse();
});

it('rejects a duplicate central admin email', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $existing = centralAdmin();

    Livewire::test(CreateCentralAdmin::class)
        ->fillForm([
            'name' => 'Clash',
            'email' => $existing->email,
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
        ])
        ->call('create')
        ->assertHasFormErrors(['email']);
});

it('keeps a central admin\'s password unchanged when the edit form leaves it blank', function (): void {
    $this->actingAs(centralAdmin(), 'central');

    $admin = centralAdmin();
    $originalHash = $admin->password;

    Livewire::test(EditCentralAdmin::class, ['record' => $admin->getKey()])
        ->fillForm(['name' => 'Renamed', 'email' => $admin->email, 'is_active' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($admin->refresh()->password)->toBe($originalHash);
    expect($admin->name)->toBe('Renamed');
});

it('prevents a central admin from deleting their own account', function (): void {
    $self = centralAdmin();
    $this->actingAs($self, 'central');

    Livewire::test(ListCentralAdmins::class)
        ->callTableAction('delete', $self);

    expect(CentralAdmin::find($self->id))->not->toBeNull();
});

it('allows a central admin to delete a different admin', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $other = centralAdmin();

    Livewire::test(ListCentralAdmins::class)
        ->callTableAction('delete', $other);

    expect(CentralAdmin::find($other->id))->toBeNull();
});

// ── Tenant users (Phase 12, docs/migration-plan.md) ─────────────────────────
//
// Landlord management of a tenant's staff: the same per-row surface as the
// tenant-side UserResource (view / edit / suspend / reactivate / deactivate /
// unlock / reset password / set PIN / delete). Creating accounts stays
// tenant-side — see UsersRelationManager's docblock for why. Every mutation
// runs inside CurrentContext::runForTenant() and lands in the tenant's audit
// trail flagged with via: master_control.

it('lists a tenant\'s users, scoped to that tenant only', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenantA = otherTenant('Tenant A');
    $tenantB = otherTenant('Tenant B');

    $userA = app(CurrentContext::class)->runForTenant($tenantA, fn () => User::factory()->create(['name' => 'Alpha User']));
    app(CurrentContext::class)->runForTenant($tenantB, fn () => User::factory()->create(['name' => 'Beta User']));

    $ids = relationManager(UsersRelationManager::class, $tenantA)
        ->instance()
        ->getTable()
        ->getQuery()
        ->pluck('id')
        ->all();

    expect($ids)->toContain($userA->id);
    expect($ids)->toHaveCount(1);
});

it('shows and edits TA users in master control even when TA is disabled for their tenant', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    relationManager(UsersRelationManager::class, $tenant)
        ->callTableAction('create', data: [
            'name' => 'Tenant TA',
            'email' => 'tenant-ta@example.test',
            'status' => User::STATUS_ACTIVE,
        ])
        ->assertHasNoTableActionErrors();
    $user = $tenant->users()->where('email', 'tenant-ta@example.test')->firstOrFail();
    expect($user->is_ta_user)->toBeFalse();

    $component = relationManager(UsersRelationManager::class, $tenant);
    $column = $component->instance()->getTable()->getColumn('is_ta_user');
    expect($column->isToggledHiddenByDefault())->toBeFalse();

    $component->callTableAction('edit', $user, data: [
        'name' => $user->name,
        'email' => $user->email,
        'status' => User::STATUS_ACTIVE,
        'is_ta_user' => true,
    ])->assertHasNoTableActionErrors();
    expect($user->refresh()->is_ta_user)->toBeTrue();

    relationManager(UsersRelationManager::class, $tenant)
        ->callTableAction('create', data: [
            'name' => 'Master TA', 'email' => 'master-ta@example.test',
            'status' => User::STATUS_ACTIVE, 'is_ta_user' => true,
        ])
        ->assertHasNoTableActionErrors();
    expect($tenant->users()->where('email', 'master-ta@example.test')->firstOrFail()->is_ta_user)->toBeTrue();
});

it('requires a valid TA percentage when enabling TA in master control', function ($percentage, string $rule): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    Livewire::test(EditTenant::class, ['record' => $tenant->id])
        ->fillForm(['is_ta_enabled' => true, 'ta_percentage' => $percentage])
        ->call('save')
        ->assertHasFormErrors(['ta_percentage' => $rule]);
    expect($tenant->refresh()->is_ta_enabled)->toBeFalse();
})->with([[null, 'required'], [-1, 'min'], [100.01, 'max'], ['abc', 'numeric'], [1.234, 'decimal']]);

it('configures TA per tenant from master control and clears the percentage when disabled', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $other = otherTenant('Unchanged');

    Livewire::test(EditTenant::class, ['record' => $tenant->id])
        ->assertFormFieldHidden('ta_percentage')
        ->fillForm(['is_ta_enabled' => true, 'ta_percentage' => 7.25])
        ->assertFormFieldVisible('ta_percentage')
        ->call('save')
        ->assertHasNoFormErrors();
    expect($tenant->refresh()->is_ta_enabled)->toBeTrue()
        ->and($tenant->ta_percentage)->toBe('7.25')
        ->and($other->refresh()->is_ta_enabled)->toBeFalse();

    Livewire::test(ListTenants::class)
        ->assertTableColumnExists('is_ta_enabled')
        ->assertTableColumnExists('ta_percentage');
    Livewire::test(EditTenant::class, ['record' => $tenant->id])
        ->fillForm(['is_ta_enabled' => false])
        ->assertFormFieldHidden('ta_percentage')
        ->call('save')
        ->assertHasNoFormErrors();
    expect($tenant->refresh()->is_ta_enabled)->toBeFalse()
        ->and($tenant->ta_percentage)->toBeNull();
});

it('requires a TA percentage when creating a TA enabled tenant', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    Livewire::test(CreateTenant::class)
        ->fillForm([
            'name' => 'Missing percentage', 'slug' => 'missing-ta-percentage',
            'admin_name' => 'Owner', 'admin_email' => 'owner@missing-ta.test',
            'is_ta_enabled' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['ta_percentage' => 'required']);
});

it('resets a tenant user\'s password from the landlord panel and audits it into the tenant\'s log', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $user = app(CurrentContext::class)->runForTenant($tenant, fn () => User::factory()->create());
    $originalHash = $user->password;

    relationManager(UsersRelationManager::class, $tenant)
        ->callTableAction('resetPassword', $user)
        ->assertHasNoTableActionErrors();

    $user->refresh();
    expect($user->password)->not->toBe($originalHash);
    expect($user->must_change_password)->toBeTrue();

    $audited = app(CurrentContext::class)->runForTenant(
        $tenant,
        fn () => AuditLogModel::where('action', 'user.password_reset_by_admin')->where('subject_id', $user->id)->exists(),
    );
    expect($audited)->toBeTrue();
});

it('unlocks and suspends a tenant user from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $user = app(CurrentContext::class)->runForTenant($tenant, fn () => User::factory()->create([
        'status' => User::STATUS_ACTIVE,
        'locked_until' => now()->addHour(),
        'failed_login_count' => 20,
    ]));

    $rm = relationManager(UsersRelationManager::class, $tenant);
    $rm->callTableAction('unlock', $user)->assertHasNoTableActionErrors();
    expect($user->refresh()->isLocked())->toBeFalse();

    $rm->callTableAction('suspend', $user)->assertHasNoTableActionErrors();
    expect($user->refresh()->status)->toBe(User::STATUS_SUSPENDED);
});

it('deactivates a tenant user from the landlord panel, mirroring the tenant-side action', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $user = app(CurrentContext::class)->runForTenant($tenant, fn () => User::factory()->create([
        'status' => User::STATUS_ACTIVE,
    ]));

    relationManager(UsersRelationManager::class, $tenant)
        ->callTableAction('deactivate', $user)
        ->assertHasNoTableActionErrors();

    expect($user->refresh()->status)->toBe(User::STATUS_INACTIVE);

    $audited = app(CurrentContext::class)->runForTenant(
        $tenant,
        fn () => AuditLogModel::where('action', 'user.deactivated')->where('subject_id', $user->id)
            ->where('context->via', 'master_control')->exists(),
    );
    expect($audited)->toBeTrue();
});

it('sets and clears a tenant user\'s PIN from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $user = app(CurrentContext::class)->runForTenant($tenant, fn () => User::factory()->create());

    $rm = relationManager(UsersRelationManager::class, $tenant);

    $rm->callTableAction('setPin', $user, data: ['pin' => '1234'])->assertHasNoTableActionErrors();
    expect($user->refresh()->pin_hash)->not->toBeNull();
    expect(Hash::check('1234', $user->pin_hash))->toBeTrue();

    $rm->callTableAction('setPin', $user, data: ['pin' => null])->assertHasNoTableActionErrors();
    expect($user->refresh()->pin_hash)->toBeNull();
});

it('edits a tenant user\'s profile, roles and till access from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $user = app(CurrentContext::class)->runForTenant($tenant, fn () => User::factory()->create(['name' => 'Before Name']));
    $branch = $tenant->branches()->create(['name' => 'Main Branch', 'is_active' => true]);
    $till = $tenant->tills()->create([
        'name' => 'Till One',
        'identifier' => 'T-01',
        'branch_id' => $branch->id,
        'is_active' => true,
    ]);
    $cashierRole = app(CurrentContext::class)->runForTenant($tenant, fn () => Role::create([
        'name' => 'Cashier',
        'is_active' => true,
        'is_system' => false,
        'is_full_admin' => false,
    ]));

    relationManager(UsersRelationManager::class, $tenant)
        ->callTableAction('edit', $user, data: [
            'name' => 'After Name',
            'email' => $user->email,
            'phone' => '0771234567',
            'status' => User::STATUS_ACTIVE,
            'role_ids' => [$cashierRole->id],
            'permissions' => [],
            'warehouses' => [$branch->id],
            'tills' => [$till->id],
        ])
        ->assertHasNoTableActionErrors();

    $user->refresh();
    expect($user->name)->toBe('After Name');
    expect($user->phone)->toBe('0771234567');
    expect($user->role_id)->toBe($cashierRole->id);
    expect($user->roles()->pluck('roles.id')->all())->toBe([$cashierRole->id]);
    expect($user->warehouses()->pluck('warehouses.id')->all())->toBe([$branch->id]);
    expect($user->tills()->pluck('tills.id')->all())->toBe([$till->id]);

    $audit = app(CurrentContext::class)->runForTenant(
        $tenant,
        fn () => AuditLogModel::where('action', 'user.updated')
            ->where('subject_id', $user->id)
            ->where('context->via', 'master_control')
            ->first(),
    );
    expect($audit)->not->toBeNull();
    expect($audit->context['changes']['name']['from'])->toBe('Before Name');
    expect($audit->context['changes']['name']['to'])->toBe('After Name');
});

it('caps the permission override matrix at the tenant entitlement ceiling from the landlord panel (regression: Auth::user()->tenant_id is null for a CentralAdmin)', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $user = app(CurrentContext::class)->runForTenant($tenant, fn () => User::factory()->create());

    $names = PermissionCatalog::allPermissionNames();
    $entitled = $names[0];
    $notEntitled = collect($names)->first(fn ($n) => $n !== $entitled);

    TenantResource::updateEntitlements($tenant, [$entitled]);

    // Before the fix, PermissionCatalog::entitledMatrix() read Auth::user()->tenant_id,
    // which is null for a CentralAdmin, so it always fell back to "no ceiling
    // configured" and showed the entire, unfiltered catalog.
    $rm = relationManager(UsersRelationManager::class, $tenant);
    $rm->mountTableAction('edit', $user);

    $groups = $rm->instance()
        ->getSchema('mountedActionSchema0')
        ->getComponent('permission_overrides')
        ->getViewData()['groups'];

    $shown = collect($groups)
        ->flatMap(fn (array $section): array => $section['modules'])
        ->flatMap(fn (array $module): array => array_map(
            fn (string $action): string => "{$module['key']}.{$action}",
            $module['actions'],
        ))
        ->all();

    expect($shown)->toContain($entitled)
        ->and($shown)->not->toContain($notEntitled);
});

it('makes the central relation manager\'s role select live, so the picker reshades when roles change (regression: missing ->live())', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $user = app(CurrentContext::class)->runForTenant($tenant, fn () => User::factory()->create());

    $rm = relationManager(UsersRelationManager::class, $tenant);
    $rm->mountTableAction('edit', $user);

    // The tenant-panel UserResource form made this same field ->live() so the
    // picker's "inherited" shading reacts immediately to a role change; this
    // relation manager edits the exact same PermissionOverridePicker and was
    // left non-live.
    $roleIdsField = $rm->instance()->getSchema('mountedActionSchema0')->getComponent('role_ids');

    expect($roleIdsField->isLive())->toBeTrue();
});

it('deletes a tenant user from the landlord panel, soft-deleting and auditing first', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $user = app(CurrentContext::class)->runForTenant($tenant, fn () => User::factory()->create());

    relationManager(UsersRelationManager::class, $tenant)
        ->callTableAction('delete', $user)
        ->assertHasNoTableActionErrors();

    expect($user->fresh()->trashed())->toBeTrue();

    $audited = app(CurrentContext::class)->runForTenant(
        $tenant,
        fn () => AuditLogModel::where('action', 'user.deleted')->where('subject_id', $user->id)
            ->where('context->via', 'master_control')->exists(),
    );
    expect($audited)->toBeTrue();
});

it('creates a user for a tenant from the landlord panel with an auto-generated password', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $role = app(CurrentContext::class)->runForTenant($tenant, fn () => Role::create([
        'name' => 'Cashier',
        'is_active' => true,
        'is_system' => false,
        'is_full_admin' => false,
    ]));

    relationManager(UsersRelationManager::class, $tenant)
        ->callTableAction('create', data: [
            'name' => 'New Cashier',
            'email' => 'cashier@tenant.test',
            'phone' => '0771234567',
            'status' => User::STATUS_ACTIVE,
            'role_ids' => [$role->id],
        ])
        ->assertHasNoTableActionErrors();

    $user = app(CurrentContext::class)->runForTenant($tenant, fn () => User::where('email', 'cashier@tenant.test')->first());

    expect($user)->not->toBeNull();
    expect($user->tenant_id)->toBe($tenant->id);
    expect($user->status)->toBe(User::STATUS_ACTIVE);
    expect($user->must_change_password)->toBeTrue();
    expect($user->role_id)->toBe($role->id);
    expect($user->roles()->pluck('roles.id')->all())->toBe([$role->id]);

    $audited = app(CurrentContext::class)->runForTenant(
        $tenant,
        fn () => AuditLogModel::where('action', 'user.created')->where('subject_id', $user->id)
            ->where('context->via', 'master_control')->exists(),
    );
    expect($audited)->toBeTrue();
});

it('creates a tenant user with branch access, tills and permission overrides from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $branch = $tenant->branches()->create(['name' => 'Main Branch', 'is_active' => true]);
    $till = $tenant->tills()->create([
        'name' => 'Till One',
        'identifier' => 'T-01',
        'branch_id' => $branch->id,
        'is_active' => true,
    ]);
    $role = app(CurrentContext::class)->runForTenant($tenant, fn () => Role::create([
        'name' => 'Supervisor',
        'is_active' => true,
        'is_system' => false,
        'is_full_admin' => false,
    ]));

    $permission = Permission::query()->orderBy('name')->first();

    relationManager(UsersRelationManager::class, $tenant)
        ->callTableAction('create', data: [
            'name' => 'Branch Supervisor',
            'email' => 'supervisor@tenant.test',
            'status' => User::STATUS_ACTIVE,
            'role_ids' => [$role->id],
            'permission_overrides' => ['grant' => [$permission->name], 'revoke' => []],
            'warehouses' => [$branch->id],
            'tills' => [$till->id],
        ])
        ->assertHasNoTableActionErrors();

    $user = app(CurrentContext::class)->runForTenant($tenant, fn () => User::where('email', 'supervisor@tenant.test')->first());

    expect($user)->not->toBeNull();
    expect($user->warehouses()->pluck('warehouses.id')->all())->toBe([$branch->id]);
    expect($user->tills()->pluck('tills.id')->all())->toBe([$till->id]);
    expect($user->permissionOverrideLists()['grant'])->toContain($permission->name);
});

it('rejects a duplicate email when creating a tenant user from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    app(CurrentContext::class)->runForTenant($tenant, fn () => User::factory()->create(['email' => 'taken@tenant.test']));

    relationManager(UsersRelationManager::class, $tenant)
        ->callTableAction('create', data: [
            'name' => 'Duplicate',
            'email' => 'taken@tenant.test',
            'status' => User::STATUS_ACTIVE,
        ])
        ->assertHasTableActionErrors(['email']);
});

// ── Tenant roles (Phase 12, docs/migration-plan.md) ─────────────────────────
//
// Full role management for a tenant from the landlord panel — the same surface
// as the tenant-side RoleResource (create / edit / duplicate / toggle-active /
// delete), scoped to the tenant being managed. Same invariants hold: UI-created
// roles are never system/full-admin, a full-admin role is always active, and a
// role can't be deleted while it is_system or still has members.

it('lists a tenant\'s roles, scoped to that tenant only', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenantA = otherTenant('Tenant A');
    $tenantB = otherTenant('Tenant B');

    $roleA = app(CurrentContext::class)->runForTenant($tenantA, fn () => Role::create([
        'name' => 'A Role',
        'is_active' => true,
        'is_system' => false,
        'is_full_admin' => false,
    ]));
    app(CurrentContext::class)->runForTenant($tenantB, fn () => Role::create([
        'name' => 'B Role',
        'is_active' => true,
        'is_system' => false,
        'is_full_admin' => false,
    ]));

    $ids = relationManager(RolesRelationManager::class, $tenantA)
        ->instance()
        ->getTable()
        ->getQuery()
        ->pluck('id')
        ->all();

    expect($ids)->toContain($roleA->id);
    expect($ids)->toHaveCount(1);
});

it('creates a role for a tenant from the landlord panel, never system or full-admin', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $permissionNames = Permission::query()->orderBy('name')->limit(2)->pluck('name')->all();

    relationManager(RolesRelationManager::class, $tenant)
        ->callTableAction('create', data: [
            'name' => 'Shift Manager',
            'description' => 'Runs the floor',
            'is_active' => true,
            'permissions' => $permissionNames,
        ])
        ->assertHasNoTableActionErrors();

    $role = app(CurrentContext::class)->runForTenant($tenant, fn () => Role::where('name', 'Shift Manager')->first());

    expect($role)->not->toBeNull();
    expect($role->tenant_id)->toBe($tenant->id);
    expect($role->is_system)->toBeFalse();
    expect($role->is_full_admin)->toBeFalse();
    expect($role->permissions()->pluck('permissions.name')->all())->toEqualCanonicalizing($permissionNames);

    $audited = app(CurrentContext::class)->runForTenant(
        $tenant,
        fn () => AuditLogModel::where('action', 'role.created')->where('subject_id', $role->id)
            ->where('context->via', 'master_control')->exists(),
    );
    expect($audited)->toBeTrue();
});

it('rejects a role name already used within the same tenant', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    app(CurrentContext::class)->runForTenant($tenant, fn () => Role::create([
        'name' => 'Taken Role',
        'is_active' => true,
        'is_system' => false,
        'is_full_admin' => false,
    ]));

    relationManager(RolesRelationManager::class, $tenant)
        ->callTableAction('create', data: [
            'name' => 'Taken Role',
            'is_active' => true,
        ])
        ->assertHasTableActionErrors(['name']);
});

it('edits a tenant role\'s name and permissions from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $role = app(CurrentContext::class)->runForTenant($tenant, fn () => Role::create([
        'name' => 'Clerk',
        'is_active' => true,
        'is_system' => false,
        'is_full_admin' => false,
    ]));
    $permissionNames = Permission::query()->orderBy('name')->limit(2)->pluck('name')->all();

    relationManager(RolesRelationManager::class, $tenant)
        ->callTableAction('edit', $role, data: [
            'name' => 'Senior Clerk',
            'is_active' => true,
            'permissions' => $permissionNames,
        ])
        ->assertHasNoTableActionErrors();

    $role->refresh();

    expect($role->name)->toBe('Senior Clerk');
    expect($role->permissions()->pluck('permissions.name')->all())->toEqualCanonicalizing($permissionNames);

    $audited = app(CurrentContext::class)->runForTenant(
        $tenant,
        fn () => AuditLogModel::where('action', 'role.updated')->where('subject_id', $role->id)
            ->where('context->via', 'master_control')->exists(),
    );
    expect($audited)->toBeTrue();
});

it('duplicates a tenant role from the landlord panel as a non-elevated copy', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $role = app(CurrentContext::class)->runForTenant($tenant, fn () => Role::create([
        'name' => 'Manager',
        'is_active' => true,
        'is_system' => false,
        'is_full_admin' => false,
    ]));

    relationManager(RolesRelationManager::class, $tenant)
        ->callTableAction('duplicate', $role)
        ->assertHasNoTableActionErrors();

    $copy = app(CurrentContext::class)->runForTenant($tenant, fn () => Role::where('name', 'Copy of Manager')->first());

    expect($copy)->not->toBeNull();
    expect($copy->tenant_id)->toBe($tenant->id);
    expect($copy->is_system)->toBeFalse();
    expect($copy->is_full_admin)->toBeFalse();
});

it('activates and deactivates a tenant role from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $role = app(CurrentContext::class)->runForTenant($tenant, fn () => Role::create([
        'name' => 'Night Guard',
        'is_active' => true,
        'is_system' => false,
        'is_full_admin' => false,
    ]));

    relationManager(RolesRelationManager::class, $tenant)
        ->callTableAction('toggleActive', $role)
        ->assertHasNoTableActionErrors();

    expect($role->refresh()->is_active)->toBeFalse();

    relationManager(RolesRelationManager::class, $tenant)
        ->callTableAction('toggleActive', $role)
        ->assertHasNoTableActionErrors();

    expect($role->refresh()->is_active)->toBeTrue();
});

it('deletes a tenant role with no members from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $role = app(CurrentContext::class)->runForTenant($tenant, fn () => Role::create([
        'name' => 'Expired Role',
        'is_active' => true,
        'is_system' => false,
        'is_full_admin' => false,
    ]));

    relationManager(RolesRelationManager::class, $tenant)
        ->callTableAction('delete', $role)
        ->assertHasNoTableActionErrors();

    expect($role->fresh()->trashed())->toBeTrue();
});

it('refuses to delete a tenant role that still has members from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $role = app(CurrentContext::class)->runForTenant($tenant, fn () => Role::create([
        'name' => 'Floor Staff',
        'is_active' => true,
        'is_system' => false,
        'is_full_admin' => false,
    ]));
    $user = app(CurrentContext::class)->runForTenant($tenant, fn () => User::factory()->create());
    $user->roles()->attach($role->id);

    relationManager(RolesRelationManager::class, $tenant)
        ->callTableAction('delete', $role)
        ->assertHasNoTableActionErrors();

    expect($role->fresh()->trashed())->toBeFalse();
});

it('refuses to delete a system tenant role from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $role = app(CurrentContext::class)->runForTenant($tenant, fn () => Role::create([
        'name' => 'System Admin',
        'is_active' => true,
        'is_system' => true,
        'is_full_admin' => true,
    ]));

    relationManager(RolesRelationManager::class, $tenant)
        ->callTableAction('delete', $role)
        ->assertHasNoTableActionErrors();

    expect($role->fresh()->trashed())->toBeFalse();
});

it('caps the role permission matrix at the tenant entitlement ceiling from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $names = PermissionCatalog::allPermissionNames();
    $entitled = $names[0];
    $notEntitled = collect($names)->first(fn ($n) => $n !== $entitled);

    TenantResource::updateEntitlements($tenant, [$entitled]);

    $rm = relationManager(RolesRelationManager::class, $tenant);
    $rm->mountTableAction('create');

    $groups = $rm->instance()
        ->getSchema('mountedActionSchema0')
        ->getComponent('permissions')
        ->getViewData()['groups'];

    $shown = collect($groups)
        ->flatMap(fn (array $section): array => $section['modules'])
        ->flatMap(fn (array $module): array => array_map(
            fn (string $action): string => "{$module['key']}.{$action}",
            $module['actions'],
        ))
        ->all();

    expect($shown)->toContain($entitled)
        ->and($shown)->not->toContain($notEntitled);
});

// ── UI review pass ──────────────────────────────────────────────────────────
//
// Regression coverage for the central-panel UI review: simplified tenant
// create form + single action, slimmed-down row actions, edit-page header
// actions (Back / Entitlements / Reset password), the responsive edit layout,
// the cloud storage create fix, inactive-branch till picker, the status
// filter, the central-admin create redirect and the impersonation split.

it('creates a tenant through Tenant Details and TA settings with one action', function (): void {
    $this->actingAs(centralAdmin(), 'central');

    $component = Livewire::test(CreateTenant::class);

    $sections = $component->instance()->getSchema('form')->getComponents();

    expect($sections)->toHaveCount(2);
    expect($sections[0]->getHeading())->toBe('Tenant Details');
    expect($sections[1]->getHeading())->toBe('TA');

    // The four fields sit in that one section.
    $fieldNames = collect($sections[0]->getChildComponents())
        ->map(fn ($component) => $component->getName())
        ->all();

    expect($fieldNames)->toContain('name', 'slug', 'admin_name', 'admin_email');

    // The single submit action carries the provisioning label.
    $component->assertSee('Create & Provision')
        ->assertDontSee('Create and create another');
});

it('exposes only suspend/resume, auto-impersonate and manual credentials as tenant row actions', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    Livewire::test(ListTenants::class)
        ->assertTableActionExists('suspend')
        ->assertTableActionExists('resume')
        ->assertTableActionExists('impersonate')
        ->assertTableActionHasLabel('impersonate', 'Auto-impersonate')
        ->assertTableActionExists('viewCredentials')
        ->assertTableActionHasLabel('viewCredentials', 'Manual — View credentials')
        // Moved into the Edit page — no longer on every row.
        ->assertTableActionDoesNotExist('entitlements')
        ->assertTableActionDoesNotExist('resetAdminPassword');
});

it('offers Back to Tenants, Impersonate and Reset admin password on the edit page header, with Entitlements as its own tab', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])
        ->assertActionExists('backToTenants')
        ->assertActionHasLabel('backToTenants', 'Back to Tenants')
        ->assertActionExists('impersonate')
        ->assertActionExists('resetAdminPassword')
        ->assertActionDoesNotExist('entitlements')
        ->assertSee(TenantResource::getUrl('entitlements', ['record' => $tenant]), escape: false);
});

it('saves the entitlement ceiling from the Entitlements tab', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $names = ['isms_departments.access'];

    Livewire::test(ManageTenantEntitlements::class, ['record' => $tenant->getKey()])
        ->fillForm(['permissions' => $names])
        ->call('saveModules')
        ->assertHasNoErrors();

    expect($tenant->refresh()->entitledPermissionNames())->toEqualCanonicalizing($names);
});

it('allows clearing every entitlement from the Entitlements tab', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $permission = Permission::query()->value('name');
    TenantResource::updateEntitlements($tenant, [$permission]);

    Livewire::test(ManageTenantEntitlements::class, ['record' => $tenant->getKey()])
        ->set('data.permissions', false)
        ->call('saveModules')
        ->assertHasNoErrors();

    expect($tenant->refresh()->entitledPermissionNames())->toBe([]);
});

it('shows every feature as it is stored, defaults included', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $tenant->settingsRow()->update(['pos_loyalty_enabled' => false, 'pos_steady_cash_float' => true, 'ai_recommendations_enabled' => false]);

    Livewire::test(ManageTenantEntitlements::class, ['record' => $tenant->getKey()])
        ->assertFormSet([
            'features.loyalty' => false,
            'features.steady_cash_float' => true,
            'features.ai_recommendations' => false,
            // Never set: the defaults the tills already use.
            'features.vouchers' => TenantSetting::POS_DEFAULTS['vouchers_enabled'],
            'features.employee_commission' => TenantSetting::POS_DEFAULTS['employee_commission_enabled'],
            'features.walkin_only' => false,
        ]);
});

it('saves features into their own settings columns, auditing what changed, without touching the ceiling', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    TenantResource::updateEntitlements($tenant, ['isms_departments.access']);
    $tenant->settingsRow()->update(['pos_checkout_keypad' => false, 'ai_default_lead_time_days' => 11]);

    Livewire::test(ManageTenantEntitlements::class, ['record' => $tenant->getKey()])
        ->fillForm(['features' => [
            'loyalty' => false,
            'vouchers' => false,
            'customer_display' => true,
            'unlisted_items' => true,
            'credit_sales' => true,
            'negative_stock' => true,
            'approval_passwords' => true,
            'ai_recommendations' => false,
            'steady_cash_float' => true,
        ]])
        // The ceiling has its own button; a stray tick here is not saved.
        ->set('data.permissions', ['isms_products.access'])
        ->call('saveFeatures')
        ->assertHasNoErrors();

    $settings = $tenant->refresh()->settingsRow;
    expect($settings->pos_loyalty_enabled)->toBeFalse()
        ->and($settings->pos_vouchers_enabled)->toBeFalse()
        ->and($settings->pos_customer_display_enabled)->toBeTrue()
        ->and($settings->pos_unlisted_items_enabled)->toBeTrue()
        ->and($settings->pos_credit_sales_enabled)->toBeTrue()
        ->and($settings->pos_allow_negative_stock)->toBeTrue()
        ->and($settings->pos_approval_passwords_enabled)->toBeTrue()
        ->and($settings->ai_recommendations_enabled)->toBeFalse()
        ->and($settings->pos_steady_cash_float)->toBeTrue()
        // Preferences the business set are left alone.
        ->and($settings->pos_checkout_keypad)->toBeFalse()
        ->and($settings->ai_default_lead_time_days)->toBe(11);

    expect($tenant->entitledPermissionNames())->toBe(['isms_departments.access']);

    $log = AuditLogModel::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('action', 'tenant.features_updated')->firstOrFail();
    expect($log->context['changes']['loyalty'])->toBe(['from' => true, 'to' => false])
        ->and($log->context['changes'])->not->toHaveKey('walkin_only');
});

it('greys out the customer number pad until the display and loyalty are both on', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    Livewire::test(ManageTenantEntitlements::class, ['record' => $tenant->getKey()])
        ->fillForm(['features' => ['customer_display' => false, 'loyalty' => true]])
        ->assertFormFieldIsDisabled('features.customer_display_numpad')
        ->fillForm(['features' => ['customer_display' => true]])
        ->assertFormFieldIsEnabled('features.customer_display_numpad')
        ->fillForm(['features' => ['loyalty' => false]])
        ->assertFormFieldIsDisabled('features.customer_display_numpad');
});

it('saves storage settings with an endpoint set (regression: endpoint rule closure crash)', function (): void {
    $this->actingAs(centralAdmin(), 'central');

    Livewire::test(StorageSettings::class)
        ->fillForm([
            'bucket' => 'bucket-'.uniqid(),
            'region' => 'auto',
            'endpoint' => 'https://account.r2.cloudflarestorage.com',
            'key' => 'AKIA123',
            'secret' => 'a-strong-secret',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(StorageSetting::current()->decodedConfig()['key'])->toBe('AKIA123');
});

it('does not offer inactive branches in the till branch picker', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $active = $tenant->branches()->create(['name' => 'Active Branch', 'is_active' => true]);
    $inactive = $tenant->branches()->create(['name' => 'Inactive Branch', 'is_active' => false]);

    $rm = relationManager(TillsRelationManager::class, $tenant);
    $rm->mountTableAction('create');

    $select = $rm->instance()
        ->getSchema('mountedActionSchema0')
        ->getComponent('branch_id');

    $options = $select->getOptions();

    expect($options)->toHaveKey($active->id);
    expect($options)->not->toHaveKey($inactive->id);
});

it('filters tenants by status through the labelled status filter', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $active = otherTenant('Active Co');
    $suspended = otherTenant('Suspended Co');
    $suspended->update(['status' => Tenant::STATUS_SUSPENDED]);

    $component = Livewire::test(ListTenants::class);

    // The filter is a labelled status select, not a name filter.
    $filter = collect($component->instance()->getTable()->getFilters())
        ->first(fn ($filter) => $filter->getName() === 'status');

    expect($filter)->not->toBeNull();
    expect($filter->getLabel())->toBe('Status');

    $component->set('tableFilters.status.value', Tenant::STATUS_SUSPENDED);

    $ids = $component->instance()->getFilteredTableQuery()->pluck('id')->all();

    expect($ids)->toContain($suspended->id);
    expect($ids)->not->toContain($active->id);
});

it('searches tenants by name or subdomain through the search filter', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $acme = otherTenant('Acme Trading');
    $zebra = Tenant::create([
        'name' => 'Zebra Co',
        'slug' => 'zebra-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);

    $component = Livewire::test(ListTenants::class);

    $filter = collect($component->instance()->getTable()->getFilters())
        ->first(fn ($filter) => $filter->getName() === 'search');

    expect($filter)->not->toBeNull();

    // Matches the subdomain, not just the company name.
    $component->set('tableFilters.search.value', $acme->slug);

    $ids = $component->instance()->getFilteredTableQuery()->pluck('id')->all();

    expect($ids)->toContain($acme->id);
    expect($ids)->not->toContain($zebra->id);

    // Also matches the name.
    $component->set('tableFilters.search.value', 'Acme');

    $ids = $component->instance()->getFilteredTableQuery()->pluck('id')->all();

    expect($ids)->toContain($acme->id);
    expect($ids)->not->toContain($zebra->id);
});

it('redirects central admin creation back to the admin list', function (): void {
    $this->actingAs(centralAdmin(), 'central');

    Livewire::test(CreateCentralAdmin::class)
        ->fillForm([
            'name' => 'List-Bound Admin',
            'email' => 'list-bound-'.uniqid().'@vellix.test',
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(ListCentralAdmins::getUrl());
});

it('exposes the manual credentials action and rotates the owner password', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    $owner = app(CurrentContext::class)->runForTenant(
        $tenant,
        fn () => User::factory()->create(['status' => User::STATUS_ACTIVE, 'must_change_password' => false]),
    );
    $role = app(CurrentContext::class)->runForTenant(
        $tenant,
        fn () => Role::firstOrCreate(
            ['name' => 'Central Owner'],
            ['is_full_admin' => true, 'is_active' => true, 'is_system' => false],
        ),
    );
    $owner->roles()->syncWithoutDetaching([$role->id]);
    $originalHash = $owner->password;

    Livewire::test(ListTenants::class)
        ->callTableAction('viewCredentials', $tenant)
        ->assertHasNoTableActionErrors();

    $owner->refresh();
    expect($owner->password)->not->toBe($originalHash);
    expect($owner->must_change_password)->toBeTrue();

    $audited = app(CurrentContext::class)->runForTenant(
        $tenant,
        fn () => AuditLogModel::where('action', 'tenant.owner_credentials_generated')->where('subject_id', $tenant->id)->exists(),
    );
    expect($audited)->toBeTrue();
});

it('offers Migrate to test server on the live instance only', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    // The default test_instance connection names a database other than the app's own: live.
    Livewire::test(ListTenants::class)->assertTableActionVisible('migrateToTestServer', $tenant);

    // On the test server, the test connection IS the app's own database.
    config(['database.connections.test_instance' => config('database.connections.'.config('database.default'))]);
    Livewire::test(ListTenants::class)->assertTableActionHidden('migrateToTestServer', $tenant);

    config(['database.connections.test_instance.database' => '']);
    Livewire::test(ListTenants::class)->assertTableActionHidden('migrateToTestServer', $tenant);
});

it('refuses Migrate to test server until the confirmation countdown has run', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    Livewire::test(ListTenants::class)
        ->mountTableAction('migrateToTestServer', $tenant)
        ->setTableActionData(['confirm_wipe' => true])
        ->callMountedTableAction()
        ->assertNotified('Confirmed too quickly');

    // After the countdown the confirmation is accepted and the migration runs
    // (and is refused here only because the test suite's database is SQLite).
    $page = Livewire::test(ListTenants::class)->mountTableAction('migrateToTestServer', $tenant);
    $this->travel(TestServerMigrationService::CONFIRM_SECONDS + 1)->seconds();
    $page->setTableActionData(['confirm_wipe' => true])
        ->callMountedTableAction()
        ->assertNotified('Migration to the test server failed');
});

// ── Card machines in the landlord panel (the card-terminal twin of the till grid) ──

/** A card machine of $tenant, with a ledger: the amounts in, then the amounts out. */
function tenantCardMachine(Tenant $tenant, string $name, ?Branch $branch = null, array $in = [], array $out = []): CardMachine
{
    $machine = $tenant->cardMachines()->create([
        'identifier' => 'CM-'.uniqid(),
        'name' => $name,
        'branch_id' => $branch?->id,
        'provider' => 'Commercial Bank',
        'terminal_id' => 'TID-'.$name,
        'merchant_id' => 'MID-'.$name,
        'is_active' => true,
    ]);

    foreach ([CardMachineMovement::IN => $in, CardMachineMovement::OUT => $out] as $type => $amounts) {
        foreach ($amounts as $amount) {
            CardMachineMovement::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'card_machine_id' => $machine->id,
                'type' => $type,
                'source' => $type === CardMachineMovement::IN ? CardMachineMovement::SOURCE_SALE : CardMachineMovement::SOURCE_SETTLEMENT,
                'amount' => $amount,
                'created_at' => now(),
            ]);
        }
    }

    return $machine;
}

it('lists the card machines of the managed tenant, with their expected balance', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant('Tenant A');
    $other = otherTenant('Tenant B');
    $branch = $tenant->branches()->create(['name' => 'Nugegoda', 'is_active' => true]);

    $front = tenantCardMachine($tenant, 'Front', $branch, in: [1000, 500], out: [300]);
    $back = tenantCardMachine($tenant, 'Back', $branch);
    $foreign = tenantCardMachine($other, 'Foreign');

    $rm = relationManager(CardMachinesRelationManager::class, $tenant)->assertSuccessful();

    $rows = $rm->instance()->getTable()->getQuery()->get()->keyBy('id');

    expect($rows->keys()->all())->toEqualCanonicalizing([$front->id, $back->id]);
    expect((float) $rows[$front->id]->expected_balance)->toBe(1200.0);
    expect((float) $rows[$back->id]->expected_balance)->toBe(0.0);
    expect($rows->has($foreign->id))->toBeFalse();

    $rm->assertCanSeeTableRecords([$front, $back])->assertCanNotSeeTableRecords([$foreign]);
});

it('shows the card machine set-up and balance columns to the landlord', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    relationManager(CardMachinesRelationManager::class, $tenant)
        ->assertTableColumnExists('identifier')
        ->assertTableColumnExists('terminal_id')
        ->assertTableColumnExists('merchant_id')
        ->assertTableColumnExists('expected_balance')
        ->assertTableColumnExists('last_settled_at')
        ->assertTableColumnExists('is_ta_machine')
        ->assertTableColumnExists('is_active');
});

it('creates a card machine for a tenant from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $branch = $tenant->branches()->create(['name' => 'Card Branch', 'is_active' => true]);

    relationManager(CardMachinesRelationManager::class, $tenant)
        ->callTableAction('create', data: [
            'name' => 'Front counter',
            'branch_id' => $branch->id,
            'provider' => 'Sampath',
            'terminal_id' => '70012345',
            'merchant_id' => '900123',
            'is_active' => true,
            'is_ta_machine' => true,
        ])
        ->assertHasNoTableActionErrors();

    $machine = CardMachine::withoutGlobalScopes()->where('name', 'Front counter')->firstOrFail();
    expect($machine->tenant_id)->toBe($tenant->id);
    expect($machine->branch_id)->toBe($branch->id);
    expect($machine->provider)->toBe('Sampath');
    expect($machine->terminal_id)->toBe('70012345');
    expect($machine->merchant_id)->toBe('900123');
    expect($machine->is_ta_machine)->toBeTrue();
    // Not user-typed — CM-{seq:4} from DocumentNumberService, generated inside
    // the tenant's own context even though central has none bound.
    expect($machine->identifier)->toMatch('/^CM-\d{4}$/');

    // The tenant's own audit trail records who set it up.
    $audit = app(CurrentContext::class)->runForTenant(
        $tenant,
        fn () => AuditLogModel::where('action', 'card_machine.created')->where('subject_id', $machine->id)->first(),
    );
    expect($audit)->not->toBeNull();
    expect($audit->context['central_admin'] ?? null)->not->toBeNull();
});

it('needs a branch and a name to create a card machine', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();

    relationManager(CardMachinesRelationManager::class, $tenant)
        ->callTableAction('create', data: ['name' => '', 'branch_id' => null, 'is_active' => true])
        ->assertHasTableActionErrors(['name' => 'required', 'branch_id' => 'required']);
});

it('offers only the managed tenant\'s branches in the card machine branch picker', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenantA = otherTenant('Tenant A');
    $tenantB = otherTenant('Tenant B');

    $tenantA->branches()->create(['name' => 'A Branch', 'is_active' => true]);
    $branchB = $tenantB->branches()->create(['name' => 'B Branch', 'is_active' => true]);

    relationManager(CardMachinesRelationManager::class, $tenantA)
        ->callTableAction('create', data: [
            'name' => 'Leaky Machine',
            'branch_id' => $branchB->id,
            'is_active' => true,
        ])
        ->assertHasTableActionErrors(['branch_id']);

    expect(CardMachine::withoutGlobalScopes()->where('name', 'Leaky Machine')->exists())->toBeFalse();
});

it('edits a card machine\'s set-up from the landlord panel', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $branch = $tenant->branches()->create(['name' => 'Edit Branch', 'is_active' => true]);
    $machine = tenantCardMachine($tenant, 'Old name', $branch);

    relationManager(CardMachinesRelationManager::class, $tenant)
        ->callTableAction('edit', $machine, data: [
            'name' => 'New name',
            'branch_id' => $branch->id,
            'provider' => 'HNB',
            'terminal_id' => '555',
            'merchant_id' => '666',
            'is_active' => false,
            'is_ta_machine' => false,
        ])
        ->assertHasNoTableActionErrors();

    $machine = CardMachine::withoutGlobalScopes()->findOrFail($machine->id);
    expect($machine->name)->toBe('New name');
    expect($machine->provider)->toBe('HNB');
    expect($machine->terminal_id)->toBe('555');
    expect($machine->is_active)->toBeFalse();
});

it('will not delete a card machine that still has an expected balance', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $machine = tenantCardMachine($tenant, 'Holding money', in: [250]);

    relationManager(CardMachinesRelationManager::class, $tenant)
        ->callTableAction('delete', $machine)
        ->assertNotified('This card machine still has an expected balance.');

    expect(CardMachine::withoutGlobalScopes()->whereKey($machine->id)->exists())->toBeTrue();
});

it('deletes a card machine whose balance is nil', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $machine = tenantCardMachine($tenant, 'Settled', in: [250], out: [250]);

    relationManager(CardMachinesRelationManager::class, $tenant)
        ->callTableAction('delete', $machine);

    // Soft-deleted, like a till: the row and its ledger stay for the record.
    expect(CardMachine::withoutGlobalScopes()->whereKey($machine->id)->whereNull('deleted_at')->exists())->toBeFalse();
    expect(CardMachine::withoutGlobalScopes()->whereKey($machine->id)->exists())->toBeTrue();
});

it('counts a branch\'s card machines in the landlord branch grid', function (): void {
    $this->actingAs(centralAdmin(), 'central');
    $tenant = otherTenant();
    $branch = $tenant->branches()->create(['name' => 'Counted', 'is_active' => true]);
    tenantCardMachine($tenant, 'One', $branch);
    tenantCardMachine($tenant, 'Two', $branch);

    relationManager(BranchesRelationManager::class, $tenant)
        ->assertTableColumnStateSet('card_machines_count', 2, $branch);
});
