<?php

use App\Filament\Central\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Central\Resources\TenantResource\RelationManagers\TillsRelationManager;
use App\Filament\Pages\Reports\CashMovementsReport;
use App\Filament\Resources\TillResource;
use App\Filament\Resources\TillResource\Pages\EditTill;
use App\Filament\Resources\TillResource\Pages\ListTills;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Branch;
use App\Models\Central\CentralAdmin;
use App\Models\Lookups\CashMovementReason;
use App\Models\Sales\CashMovement;
use App\Models\Sales\Till;
use App\Services\CashMovementService;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 5 (docs/migration-plan.md) — ported from Isms\TillController and
 * Isms\CashMovementController. Till CRUD is gated by `pos.access` in the source
 * (there is no tills.* module), and the cash-movement ledger is read-only.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('renders the till list page for a user with pos.access', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('pos.access');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/tills'))->assertOk();
});

it('blocks the till list for a user without pos.access', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_products.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(tenantUrl('/app/tills'))->assertForbidden();
});

it('does not expose till creation on the tenant panel — master control owns it', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('pos.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    expect(TillResource::canCreate())->toBeFalse();
    expect(TillResource::getPages())->not->toHaveKey('create');

    // The tenant list still renders (view/edit only).
    $this->get(tenantUrl('/app/tills'))->assertOk();
});

it('creates a till from master control with an auto-generated identifier and records the audit entry', function (): void {
    $branch = testBranch();
    $tenant = app(CurrentContext::class)->tenant();
    $centralAdmin = CentralAdmin::create([
        'name' => 'Landlord '.uniqid(),
        'email' => 'landlord-'.uniqid().'@vellix.test',
        'password' => bcrypt('password'),
    ]);
    $context = app(CurrentContext::class);
    $context->forgetTenant();
    $context->markCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
    $this->actingAs($centralAdmin, 'central');

    Livewire::test(TillsRelationManager::class, [
        'ownerRecord' => $tenant,
        'pageClass' => EditTenant::class,
    ])->callTableAction('create', data: [
        'name' => 'Counter One',
        'branch_id' => $branch->id,
        'is_active' => true,
    ])->assertHasNoTableActionErrors();

    $till = Till::where('name', 'Counter One')->firstOrFail();
    expect($till->identifier)->toMatch('/^TILL-\d{5}$/');

    $log = AuditLogModel::where('action', 'till.created')->where('subject_id', $till->id)->firstOrFail();
    expect($log->context['identifier'])->toBe($till->identifier);
});

it('records a from/to diff of the changed fields when a till is updated', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('pos.access');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    $till = Till::create(['identifier' => 'T-09', 'name' => 'Old Name', 'branch_id' => $branch->id, 'is_active' => true]);
    $user->tills()->attach($till->id);

    Livewire::test(EditTill::class, ['record' => $till->getKey()])
        ->fillForm(['name' => 'New Name'])
        ->call('save')
        ->assertHasNoFormErrors();

    $log = AuditLogModel::where('action', 'till.updated')->where('subject_id', $till->id)->firstOrFail();
    expect($log->context['changed'])->toBe(['name']);
    expect($log->context['changes']['name'])->toBe(['from' => 'Old Name', 'to' => 'New Name']);
});

it('does not let the identifier be edited from the till edit form', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('pos.access');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    $till = Till::create(['identifier' => 'T-LOCK', 'name' => 'Locked', 'branch_id' => $branch->id, 'is_active' => true]);
    $user->tills()->attach($till->id);

    Livewire::test(EditTill::class, ['record' => $till->getKey()])
        ->fillForm(['identifier' => 'HACKED'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($till->refresh()->identifier)->toBe('T-LOCK');
});

it('deletes a till, recording the audit entry before the row goes', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('pos.access');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    $till = Till::create(['identifier' => 'T-DEL', 'name' => 'Doomed', 'branch_id' => $branch->id, 'is_active' => true]);
    $user->tills()->attach($till->id);

    Livewire::test(ListTills::class)
        ->callTableAction('delete', $till)
        ->assertHasNoTableActionErrors();

    expect(Till::find($till->id))->toBeNull();

    $log = AuditLogModel::where('action', 'till.deleted')->where('subject_id', $till->id)->firstOrFail();
    expect($log->context['description'])->toBe('Deleted till "Doomed".');
});

it('renders the cash movement ledger for a permitted user', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('pos_cash_movements.access');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    $this->get(CashMovementsReport::getUrl())->assertOk();
});

it('shows only cash movements from branches the user can access', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('pos_cash_movements.access', 'pos.access');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    $till = Till::create(['identifier' => 'T-VIS', 'name' => 'Visible', 'branch_id' => $branch->id, 'is_active' => true]);
    $session = app(PosSessionService::class)->open(branchId: $branch->id, tillId: $till->id, openingBalance: 100);
    $reason = CashMovementReason::where('is_active', true)->firstOrFail();
    app(CashMovementService::class)->withdraw($session, 25, $reason->id, 'visible one');

    // A movement on a branch the user has no access row for.
    $otherBranch = Branch::create(['name' => 'Hidden Branch', 'is_active' => true]);
    $otherTill = Till::create(['identifier' => 'T-HID', 'name' => 'Hidden', 'branch_id' => $otherBranch->id, 'is_active' => true]);
    $otherSession = app(PosSessionService::class)->open(branchId: $otherBranch->id, tillId: $otherTill->id, openingBalance: 100);
    $hidden = app(CashMovementService::class)->withdraw($otherSession, 40, $reason->id, 'hidden one');

    $visible = CashMovement::where('note', 'visible one')->firstOrFail();

    Livewire::test(CashMovementsReport::class)
        ->assertCanSeeTableRecords([$visible])
        ->assertCanNotSeeTableRecords([$hidden]);
});

it('shows cash movements from every branch the user can access', function (): void {
    $firstBranch = testBranch(['name' => 'First Branch']);
    $secondBranch = testBranch(['name' => 'Second Branch']);
    $user = userWithPermissions('pos_cash_movements.access', 'pos.access');
    $user->warehouses()->attach([$firstBranch->id, $secondBranch->id]);
    app(CurrentContext::class)->setBranch($firstBranch->id);
    $this->actingAs($user);

    $firstTill = Till::create(['identifier' => 'T-FIRST', 'name' => 'First', 'branch_id' => $firstBranch->id, 'is_active' => true]);
    $secondTill = Till::create(['identifier' => 'T-SECOND', 'name' => 'Second', 'branch_id' => $secondBranch->id, 'is_active' => true]);
    $firstSession = app(PosSessionService::class)->open(branchId: $firstBranch->id, tillId: $firstTill->id, openingBalance: 100);
    $secondSession = app(PosSessionService::class)->open(branchId: $secondBranch->id, tillId: $secondTill->id, openingBalance: 100);
    $reason = CashMovementReason::where('is_active', true)->firstOrFail();

    $first = app(CashMovementService::class)->withdraw($firstSession, 25, $reason->id, 'first accessible');
    $second = app(CashMovementService::class)->withdraw($secondSession, 40, $reason->id, 'second accessible');

    Livewire::test(CashMovementsReport::class)
        ->assertCanSeeTableRecords([$first, $second]);
});

it('offers no create, edit or delete surface on the cash movement ledger', function (): void {
    $this->actingAs(userWithPermissions('pos_cash_movements.access'));

    Livewire::test(CashMovementsReport::class)
        ->assertTableActionDoesNotExist('create')
        ->assertTableActionDoesNotExist('edit')
        ->assertTableActionDoesNotExist('delete')
        ->assertTableBulkActionDoesNotExist('delete');
});
