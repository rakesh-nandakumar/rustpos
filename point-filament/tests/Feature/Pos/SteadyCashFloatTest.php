<?php

use App\Filament\Central\Resources\TenantResource\Pages\ManageTenantEntitlements;
use App\Filament\Pages\Pos;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Models\Sales\PosSession;
use App\Models\Sales\Till;
use App\Models\User;
use App\Services\ApprovalPasswords;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use App\Support\TillCash;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

const STEADY_FLOAT_MIGRATION = 'migrations/tenant_data/visvam-traders/2026_12_16_100000_turn_on_visvams_steady_cash_float.php';

/**
 * Master Control → POS → "Steady cash float" (PosSettings::steadyCashFloat()):
 * a till opens on the amount it was last opened with, offered as a suggestion
 * the cashier may change with a reason, and the Open Till dialog is never sent
 * the closing balance.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function steadyCashier(Branch $branch, string ...$extra): User
{
    $user = userWithPermissions('pos.access', 'pos.checkout', 'pos_cash_movements.create', ...$extra);
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

/** A till opened with 500 and closed with 9,000 in the drawer. */
function steadyClosedTill(Branch $branch, float $opening = 500, float $closing = 9000): Till
{
    $till = Till::create(['identifier' => 'SF-'.uniqid(), 'name' => 'Float Till', 'branch_id' => $branch->id, 'is_active' => true]);
    session(['pos_till_id' => $till->id]);

    $session = app(PosSessionService::class)->open(branchId: $branch->id, tillId: $till->id, openingBalance: $opening);
    app(PosSessionService::class)->close($session, $closing, 'day\'s takings');

    return $till;
}

it('is off by default: the till still opens on its closing balance', function (): void {
    $branch = testBranch();
    $this->actingAs(steadyCashier($branch, TillCash::PERMISSION));
    steadyClosedTill($branch);

    $page = Livewire::test(Pos::class);

    expect($page->viewData('steadyCashFloat'))->toBeFalse()
        ->and($page->viewData('previousClosingBalance'))->toBe(9000.0)
        ->and($page->instance()->startSession(500.0)['ok'])->toBeFalse();
});

it('suggests the previous opening balance and never the closing one', function (): void {
    setTenantSettings(['pos_steady_cash_float' => true]);
    $branch = testBranch();
    $this->actingAs(steadyCashier($branch, TillCash::PERMISSION));
    $till = steadyClosedTill($branch);

    $page = Livewire::test(Pos::class);
    $assigned = $page->instance()->assignTill($till->id);

    expect($page->viewData('steadyCashFloat'))->toBeTrue()
        ->and($page->viewData('previousClosingBalance'))->toBe(500.0)
        ->and($assigned['previous_closing_balance'])->toBe(500.0)
        ->and($assigned['steady_cash_float'])->toBeTrue()
        ->and($page->instance()->latestPreviousClosingBalance($till->id))->toBe(500.0)
        ->and($page->html())->not->toContain('9000');

    $opened = $page->instance()->startSession(500.0);
    expect($opened['ok'])->toBeTrue()
        ->and(PosSession::findOrFail($opened['session']['id'])->opening_note)->toBeNull();

    // Closing hands the dialog the next suggestion, not the count.
    $closed = $page->instance()->closeSession(7500.0, 'day\'s takings');
    expect($closed['ok'])->toBeTrue()
        ->and($closed['previous_closing_balance'])->toBe(500.0)
        ->and($closed['previous_closing_hidden'])->toBeFalse()
        ->and($closed['steady_cash_float'])->toBeTrue();
});

it('closes on a confirmation alone, with no count and no report', function (): void {
    setTenantSettings(['pos_steady_cash_float' => true]);
    $branch = testBranch();
    $this->actingAs(steadyCashier($branch, TillCash::PERMISSION));
    steadyClosedTill($branch);
    $pos = Livewire::test(Pos::class)->instance();
    $session = PosSession::findOrFail($pos->startSession(500.0)['session']['id']);

    // A page loaded before the switch may still send a count: it is ignored,
    // not refused as a variance.
    $closed = $pos->closeSession(42.0);
    $session->refresh();

    expect($closed['ok'])->toBeTrue()
        ->and($closed['receipt'])->toBeNull()
        ->and($session->isOpen())->toBeFalse()
        ->and((float) $session->closing_balance)->toBe(500.0)
        ->and((float) $session->variance)->toBe(0.0)
        ->and($session->close_note)->toBeNull();
});

it('still counts the drawer and hands over the report when it is off', function (): void {
    $branch = testBranch();
    $this->actingAs(steadyCashier($branch, TillCash::PERMISSION));
    steadyClosedTill($branch);
    $pos = Livewire::test(Pos::class)->instance();
    $pos->startSession(9000.0);

    expect($pos->closeSession(42.0)['ok'])->toBeFalse();

    $closed = $pos->closeSession(null);
    expect($closed['ok'])->toBeTrue()->and($closed['receipt']['html'])->not->toBeEmpty();
});

it('asks for a reason when the suggested amount is changed, and keeps it', function (): void {
    setTenantSettings(['pos_steady_cash_float' => true]);
    $branch = testBranch();
    $this->actingAs(steadyCashier($branch));
    $till = steadyClosedTill($branch);
    $pos = Livewire::test(Pos::class)->instance();

    $refused = $pos->startSession(800.0);
    expect($refused['ok'])->toBeFalse()
        ->and($refused['errors'][0])->toContain('500.00')
        ->and($refused['errors'][0])->not->toContain('9,000');

    expect($pos->startSession(800.0, null, 'other')['ok'])->toBeFalse();

    $opened = $pos->startSession(800.0, null, 'owner_deposit');
    $session = PosSession::findOrFail($opened['session']['id']);
    $audit = AuditLog::where('action', 'pos_session.opened')->latest('id')->first();

    expect($opened['ok'])->toBeTrue()
        ->and((float) $session->opening_balance)->toBe(800.0)
        ->and($session->opening_note)->toBe('Owner Deposit / Float Top-Up')
        ->and(json_encode($audit->getAttributes()))->toContain('suggested_opening_balance');

    // The float they now start with is what the next day suggests.
    app(PosSessionService::class)->close($session, 4000.0, 'day\'s takings');
    expect($pos->latestPreviousClosingBalance($till->id))->toBe(800.0);
});

it('asks for the amount on a till that has never been closed', function (): void {
    setTenantSettings(['pos_steady_cash_float' => true]);
    $branch = testBranch();
    $this->actingAs(steadyCashier($branch));
    $till = Till::create(['identifier' => 'SF-'.uniqid(), 'name' => 'New Till', 'branch_id' => $branch->id, 'is_active' => true]);
    session(['pos_till_id' => $till->id]);
    $page = Livewire::test(Pos::class);

    expect($page->viewData('previousClosingBalance'))->toBeNull()
        ->and($page->instance()->startSession(1000.0)['ok'])->toBeTrue();
});

it('lets a TA cashier open on the float, with no archived cash carried into it', function (): void {
    setTenantSettings(['pos_steady_cash_float' => true]);
    currentTestTenant()->update(['is_ta_enabled' => true]);
    $branch = testBranch();
    $user = steadyCashier($branch);
    $user->update(['is_ta_user' => true]);
    $this->actingAs($user);
    steadyClosedTill($branch);
    $page = Livewire::test(Pos::class);

    expect($page->viewData('previousClosingBalance'))->toBe(500.0);

    $refused = $page->instance()->startSession(450.0);
    expect($refused['ok'])->toBeFalse()->and($refused['errors'][0])->not->toContain('9,000');

    $opened = $page->instance()->startSession(500.0);
    $session = PosSession::findOrFail($opened['session']['id']);

    expect($opened['ok'])->toBeTrue()
        ->and((float) $session->opening_balance)->toBe(500.0)
        ->and($session->normal_cash_carry_forward)->toBeFalse()
        ->and($opened['session']['opening_balance'])->toBe(500.0)
        ->and($opened['session']['expected_cash'])->toBe(500.0);
});

it('shows the suggestion without the Till management password, which opening still asks for', function (): void {
    setTenantSettings(['pos_steady_cash_float' => true, 'pos_approval_passwords_enabled' => true]);
    $branch = testBranch();
    $till = steadyClosedTill($branch);
    $this->actingAs(fullAdmin());
    app(ApprovalPasswords::class)->create([
        'user_id' => userWithPermissions()->id, 'category' => ApprovalPasswords::TILL_MANAGEMENT, 'password' => '4321',
    ]);
    $this->actingAs(steadyCashier($branch));
    $page = Livewire::test(Pos::class);

    // The close dialog's figures stay behind it.
    expect($page->viewData('tillCashBehindPassword'))->toBeTrue()
        ->and($page->viewData('previousClosingHidden'))->toBeFalse()
        ->and($page->viewData('previousClosingBalance'))->toBe(500.0)
        ->and($page->instance()->startSession(500.0, null, null, $till->id)['ok'])->toBeFalse()
        ->and($page->instance()->startSession(500.0, null, null, $till->id, false, '4321')['ok'])->toBeTrue();
});

it('is switched from Master Control', function (): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
    $this->actingAs(CentralAdmin::create([
        'name' => 'Landlord', 'email' => 'landlord-'.uniqid().'@vellix.test', 'password' => bcrypt('password'),
    ]), 'central');
    $tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);

    expect(TenantSetting::POS_DEFAULTS['steady_cash_float'])->toBeFalse();

    Livewire::test(ManageTenantEntitlements::class, ['record' => $tenant->getKey()])
        ->assertFormFieldExists('features.steady_cash_float')
        ->fillForm(['features' => ['steady_cash_float' => true]])
        ->call('saveFeatures');

    expect($tenant->refresh()->settingsRow->pos_steady_cash_float)->toBeTrue();
});

it('turns it on for VISVAM only', function (): void {
    $make = fn (int $id, string $name): Tenant => Tenant::forceCreate([
        'id' => $id, 'name' => $name, 'slug' => 'steady-'.$id, 'status' => Tenant::STATUS_ACTIVE,
    ]);
    $main = $make(13, 'VISVAM TRADERS');
    $notVisvam = $make(14, 'Someone Else');
    $other = $make(15, 'Crystal');
    $migration = require database_path(STEADY_FLOAT_MIGRATION);
    $on = fn (Tenant $tenant): bool => (bool) TenantSetting::where('tenant_id', $tenant->id)->value('pos_steady_cash_float');

    $migration->up();
    expect($on($main))->toBeTrue()->and($on($notVisvam))->toBeFalse()->and($on($other))->toBeFalse();

    $migration->down();
    expect($on($main))->toBeFalse();
});
