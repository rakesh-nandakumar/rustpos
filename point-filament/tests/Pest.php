<?php

use App\Filament\Pages\Pos;
use App\Models\Branch;
use App\Models\Central\Tenant;
use App\Models\People\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Sales\PosSession;
use App\Models\Sales\Till;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;


/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(fn () => testTenant())
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Tenant context
|--------------------------------------------------------------------------
|
| Every Feature test runs against a bound tenant by default — mirroring what
| IdentifyTenant does for a real request. This is required, not a
| convenience: TenantScope throws for an ambiguous (no tenant, not central)
| context in console/test execution (docs/migration-plan.md §1 hardening),
| so any test touching a BelongsToTenant model needs a tenant bound first.
| Call testTenant() explicitly if a test needs the Tenant model itself, or
| withoutTenant()/asCentral() for tests that intentionally exercise the
| central/landlord or cross-tenant paths.
*/

function testTenant(): Tenant
{
    $tenant = Tenant::create([
        'name' => 'Test Tenant',
        'slug' => 'test-tenant-'.uniqid(),
        'status' => Tenant::STATUS_ACTIVE,
    ]);

    app(CurrentContext::class)->setTenant($tenant);

    // Path tenancy (docs/path-based-tenancy-plan.md Lever 2): IdentifyTenant
    // back-fills the {workspace} route parameter from the URL, and tests that
    // never make an HTTP request (Livewire::test, unit-level URL generation)
    // need the same default so route()/getUrl() resolve — e.g.
    // redirect()->route('filament.app.auth.login') in the session severance.
    URL::defaults(['workspace' => $tenant->slug]);

    return $tenant;
}

/**
 * Switch into landlord/central context, exactly as IdentifyTenant does on the
 * central domain: the central flag set AND no tenant bound.
 *
 * Forgetting the tenant is not optional. The global beforeEach binds one via
 * testTenant(), and TenantScope resolves `tenantId() !== null` BEFORE it checks
 * isCentral() — so marking central while a tenant is still bound leaves every
 * query filtered to that tenant, and a landlord screen silently shows nothing.
 */
function asCentral(): void
{
    $context = app(CurrentContext::class);
    $context->forgetTenant();
    $context->markCentral();

    // Central routes carry no {workspace} parameter, so the default is inert
    // for URL generation here — but swapping it keeps tenant-route generation
    // from silently prefixing with the last test tenant's slug.
    URL::defaults(['workspace' => (string) config('tenancy.central_prefix')]);
}

/**
 * The tenant bound by the global beforeEach (testTenant()) for this test.
 */
function currentTestTenant(): Tenant
{
    return app(CurrentContext::class)->tenant();
}

function testEmployeeId(): string
{
    return Employee::firstOrCreate(
        ['employee_id' => 'TEST-EMP-001'],
        ['first_name' => 'Test', 'last_name' => 'Cashier'],
    )->employee_id;
}

/**
 * Write landlord-controlled settings columns onto the current tenant's
 * `tenant_settings` row and bust every cache that reads them.
 *
 * The sales order deadline window, auto-invoice switch and WhatsApp
 * destination live here rather than in the tenant's own `app_settings` — they
 * are configured from Master Control, so a test that needs one set has to set
 * it the way the landlord panel does.
 *
 * @param  array<string, mixed>  $columns
 */
function setTenantSettings(array $columns): void
{
    $tenant = currentTestTenant();
    $tenant->settingsRow()->updateOrCreate([], $columns);
    $tenant->unsetRelation('settingsRow');
    $tenant->flushEntitlementCache();
}

/**
 * Build an absolute URL for the current test tenant. Path tenancy (the
 * production routing): "/<slug>/<path>" on the single host — the first URL
 * segment identifies the tenant. Subdomain tenancy (rollback): the host
 * "<slug>.test" — needed because config('app.url') does NOT match the test's
 * dynamically created slug, and IdentifyTenant resolved the tenant strictly
 * from the Host header.
 */
function tenantUrl(string $path): string
{
    $slug = currentTestTenant()->slug;

    return config('tenancy.routing') === 'path'
        ? url('/'.$slug.'/'.ltrim($path, '/'))
        : 'http://'.$slug.'.test/'.ltrim($path, '/');
}

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| Ported from leolanka-inertia/tests/Pest.php (same helper shape) — see
| docs/migration-plan.md Working Protocol §"move, don't transcribe".
*/

/**
 * A user who bypasses every permission check (full-admin role).
 */
function fullAdmin(): User
{
    $role = Role::firstOrCreate(
        ['name' => 'Test Full Admin'],
        ['is_full_admin' => true, 'is_active' => true, 'is_system' => false],
    );

    $user = User::factory()->create();
    $user->roles()->syncWithoutDetaching([$role->id]);
    $user->flushPermissionCache();

    return $user;
}

/**
 * A user holding exactly the given permissions, via a throwaway role.
 * Requires MenuSeeder + PermissionsAndRolesSeeder to have run first so the
 * named permissions actually exist.
 */
function userWithPermissions(string ...$permissionNames): User
{
    static $seq = 0;
    $seq++;

    $role = Role::create(['name' => "Test Role {$seq}", 'is_full_admin' => false, 'is_active' => true, 'is_system' => false]);
    $role->permissions()->sync(Permission::whereIn('name', $permissionNames)->pluck('id'));

    $user = User::factory()->create();
    $user->roles()->sync([$role->id]);
    $user->flushPermissionCache();

    return $user;
}

/**
 * A branch/warehouse in the current test tenant.
 */
function testBranch(array $attributes = []): Branch
{
    return Branch::create(array_merge([
        'name' => 'Test Branch',
        'is_active' => true,
    ], $attributes));
}

/**
 * The catalogue the POS page's browser would ask for (Pos::terminalUpdates()),
 * at the branch the page is on; the page itself does not carry it.
 *
 * @return array{products: array<int, array<string, mixed>>, packaging: array<int, array<string, mixed>>}
 */
function posCatalog(?Testable $page = null): array
{
    $branchId = ($page ?? Livewire::test(Pos::class))->viewData('selectedBranchId');
    expect($branchId)->not->toBeNull();

    return app(Pos::class)->terminalUpdates(['branch_id' => $branchId]);
}

/** @return array<int, array<string, mixed>> */
function posProducts(?Testable $page = null): array
{
    return posCatalog($page)['products'];
}

/**
 * A till at the branch with a shift open on it, selected as this device's
 * till the way Pos::assignTill() does — so anything that banks cash against
 * "the current active till" (POS checkout, a sales-order advance) has one.
 * Requires LookupSeeder (the session status codes) to have run.
 */
function openTestTill(Branch $branch, float $openingBalance = 0, ?string $name = null): PosSession
{
    $till = Till::create([
        'identifier' => 'TILL-'.uniqid(),
        'name' => $name ?? $branch->name.' Till',
        'branch_id' => $branch->id,
        'is_active' => true,
    ]);

    session([PosSessionService::DEVICE_TILL_SESSION_KEY => $till->id]);

    return app(PosSessionService::class)->open(
        branchId: $branch->id,
        tillId: $till->id,
        openingBalance: $openingBalance,
    );
}
