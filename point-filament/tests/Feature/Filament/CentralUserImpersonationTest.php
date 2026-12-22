<?php

use App\Filament\Central\Resources\TenantResource;
use App\Filament\Central\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Central\Resources\TenantResource\RelationManagers\UsersRelationManager;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * Master Control → tenant → Users: an "Impersonate" button on each user opens
 * a support session signed in as that user, through the same single-use
 * hand-off as the tenant row's "Auto-impersonate".
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
});

function impersonationAdmin(): CentralAdmin
{
    return CentralAdmin::create(['name' => 'Support', 'email' => 'support-'.uniqid().'@vellix.test', 'password' => bcrypt('password'), 'is_active' => true]);
}

function impersonationTenant(string $name): Tenant
{
    return Tenant::create(['name' => $name, 'slug' => 'imp-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
}

function impersonationUsers(Tenant $tenant): Testable
{
    return Livewire::test(UsersRelationManager::class, ['ownerRecord' => $tenant, 'pageClass' => EditTenant::class]);
}

/**
 * The hand-off token is the one 48-character random string the action draws;
 * pinned here so the test can follow the link. Every other random string
 * (session ids, CSRF tokens) stays random.
 */
const IMPERSONATION_TOKEN = 'SupportHandoff0000000000000000000000000000000000';

function pinImpersonationToken(): void
{
    Str::createRandomStringsUsing(fn (int $length): string => $length === 48
        ? IMPERSONATION_TOKEN
        : substr(bin2hex(random_bytes($length)), 0, $length));
}

afterEach(fn () => Str::createRandomStringsNormally());

it('signs in as the chosen user, not the administrator', function (): void {
    $admin = impersonationAdmin();
    $this->actingAs($admin, 'central');
    $tenant = impersonationTenant('Support Co');
    $cashier = app(CurrentContext::class)->runForTenant($tenant, fn () => User::factory()->create([
        'name' => 'Till Cashier', 'status' => User::STATUS_ACTIVE, 'last_login_at' => null,
    ]));

    pinImpersonationToken();
    impersonationUsers($tenant)->callTableAction('impersonate', $cashier)
        ->assertHasNoTableActionErrors()
        ->assertNotified('Impersonation link ready');

    $link = $tenant->url('/impersonate/'.IMPERSONATION_TOKEN);
    expect(Cache::get('impersonate:'.IMPERSONATION_TOKEN))->toMatchArray([
        'user_id' => $cashier->id, 'tenant_id' => $tenant->id, 'by_email' => $admin->email,
    ]);
    expect(AuditLogModel::withoutGlobalScopes()->where('tenant_id', $tenant->id)
        ->where('action', 'tenant.impersonation_started')->where('subject_id', $cashier->id)->exists())->toBeTrue();

    // Following the link signs in as the cashier, as support: their own last
    // login is left as it was. The link opens in the tenant's app, a request
    // of its own, on the web guard: no longer in Master Control's context.
    app(CurrentContext::class)->markCentral(false);
    auth()->shouldUse('web');
    $this->get($link)->assertRedirect();
    $this->assertAuthenticatedAs($cashier, 'web');
    expect(session('impersonator.by_email'))->toBe($admin->email)
        ->and($cashier->refresh()->last_login_at)->toBeNull()
        ->and(AuditLogModel::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('action', 'user.login')->exists())->toBeFalse()
        ->and(AuditLogModel::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('action', 'user.impersonated')
            ->where('subject_id', $cashier->id)->exists())->toBeTrue();
});

it('offers impersonation only for active users', function (): void {
    $this->actingAs(impersonationAdmin(), 'central');
    $tenant = impersonationTenant('Status Co');
    [$active, $suspended, $inactive] = app(CurrentContext::class)->runForTenant($tenant, fn () => [
        User::factory()->create(['status' => User::STATUS_ACTIVE]),
        User::factory()->create(['status' => User::STATUS_SUSPENDED]),
        User::factory()->create(['status' => User::STATUS_INACTIVE]),
    ]);

    impersonationUsers($tenant)
        ->assertTableActionVisible('impersonate', $active)
        ->assertTableActionHidden('impersonate', $suspended)
        ->assertTableActionHidden('impersonate', $inactive);
});

it('never hands off a user of another tenant', function (): void {
    $this->actingAs(impersonationAdmin(), 'central');
    $mine = impersonationTenant('Mine');
    $theirs = impersonationTenant('Theirs');
    $outsider = app(CurrentContext::class)->runForTenant($theirs, fn () => User::factory()->create(['status' => User::STATUS_ACTIVE]));

    pinImpersonationToken();
    TenantResource::startImpersonation($mine, $outsider);

    expect(Cache::has('impersonate:'.IMPERSONATION_TOKEN))->toBeFalse();
});
