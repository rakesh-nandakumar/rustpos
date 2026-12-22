<?php

use App\Filament\Central\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Central\Resources\TenantResource\Pages\ListTenants;
use App\Filament\Resources\TAInvoiceResource;
use App\Filament\Resources\TAInvoiceResource\Pages\ListTAInvoices;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\CurrentContext;
use App\Support\TillCash;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Archived-invoice (TA) quarantine: every account in the tenant is treated as a
 * TA user and the archived invoices pages are hidden, without rewriting any
 * user's own `is_ta_user` flag. Tenants can start it; only master control can
 * lift it.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

/** The bound tenant with TA switched on (same instance the context holds). */
function taTenant(): Tenant
{
    $tenant = currentTestTenant();
    $tenant->update(['is_ta_enabled' => true]);

    return $tenant;
}

it('treats every account as a TA user while quarantined, and restores the previous state on release', function (): void {
    $tenant = taTenant();
    $flagged = User::factory()->create(['is_ta_user' => true]);
    $normal = User::factory()->create(['is_ta_user' => false]);
    $context = app(CurrentContext::class);

    expect($context->isTaUser($flagged))->toBeTrue()
        ->and($context->isTaUser($normal))->toBeFalse();

    $tenant->quarantineTa();

    expect($context->isTaUser($flagged))->toBeTrue()
        ->and($context->isTaUser($normal))->toBeTrue()
        ->and(TillCash::normalOnly($normal))->toBeTrue();

    // The stored flags were never rewritten.
    expect($flagged->fresh()->is_ta_user)->toBeTrue()
        ->and($normal->fresh()->is_ta_user)->toBeFalse();

    $tenant->releaseTaQuarantine();

    expect($context->isTaUser($flagged))->toBeTrue()
        ->and($context->isTaUser($normal))->toBeFalse()
        ->and($tenant->fresh()->ta_quarantined_at)->toBeNull();
});

it('hides the archived invoices pages while quarantined', function (): void {
    $tenant = taTenant();
    $this->actingAs(fullAdmin());

    expect(TAInvoiceResource::canViewAny())->toBeTrue();

    $tenant->quarantineTa();

    expect(TAInvoiceResource::canViewAny())->toBeFalse();
    Livewire::test(ListTAInvoices::class)->assertForbidden();

    $tenant->releaseTaQuarantine();

    expect(TAInvoiceResource::canViewAny())->toBeTrue();
});

it('lets a tenant administrator quarantine from the archived invoices page after confirming', function (): void {
    taTenant();
    $this->actingAs(fullAdmin());

    Livewire::test(ListTAInvoices::class)
        ->assertActionVisible('quarantine')
        ->callAction('quarantine')
        ->assertHasNoActionErrors();

    expect(currentTestTenant()->fresh()->isTaQuarantined())->toBeTrue()
        ->and(currentTestTenant()->fresh()->ta_quarantined_at)->not->toBeNull()
        ->and(AuditLogModel::query()->where('action', 'tenant.ta_quarantined')->exists())->toBeTrue();
});

it('offers no quarantine button to non-administrators, when TA is off, or once quarantined', function (): void {
    $tenant = currentTestTenant();

    // TA switched off for the tenant.
    $this->actingAs(fullAdmin());
    Livewire::test(ListTAInvoices::class)->assertActionHidden('quarantine');

    $tenant->update(['is_ta_enabled' => true]);

    // A user with archived access but not a full administrator.
    $this->actingAs(userWithPermissions('isms_ta_invoices.access', 'isms_ta_invoices.view', 'isms_ta_invoices.view_all'));
    Livewire::test(ListTAInvoices::class)->assertActionHidden('quarantine');

    // A full administrator, but already quarantined: nothing left to start.
    $this->actingAs(fullAdmin());
    $tenant->quarantineTa();
    expect(\App\Filament\Support\TaQuarantineActions::forTenant()->isVisible())->toBeFalse();
});

it('lets master control quarantine and release a tenant, auditing both', function (): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
    $this->actingAs(CentralAdmin::create([
        'name' => 'Landlord',
        'email' => 'landlord-'.uniqid().'@vellix.test',
        'password' => bcrypt('password'),
    ]), 'central');

    $tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);

    Livewire::test(ListTenants::class)
        ->assertTableActionVisible('quarantineTa', $tenant)
        ->assertTableActionHidden('releaseTaQuarantine', $tenant)
        ->callTableAction('quarantineTa', $tenant)
        ->assertHasNoTableActionErrors();

    expect($tenant->refresh()->isTaQuarantined())->toBeTrue();

    Livewire::test(EditTenant::class, ['record' => $tenant->getKey()])
        ->assertActionHidden('quarantineTa')
        ->assertActionVisible('releaseTaQuarantine');

    Livewire::test(ListTenants::class)
        ->callTableAction('releaseTaQuarantine', $tenant)
        ->assertHasNoTableActionErrors();

    expect($tenant->refresh()->isTaQuarantined())->toBeFalse();

    $actions = AuditLogModel::query()->withoutGlobalScopes()->where('tenant_id', $tenant->id)->pluck('action');
    expect($actions)->toContain('tenant.ta_quarantined')->toContain('tenant.ta_quarantine_released');
});
