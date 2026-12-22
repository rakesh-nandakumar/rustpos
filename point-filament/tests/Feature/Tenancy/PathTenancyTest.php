<?php

use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Services\CurrentContext;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\Checksum;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Tests\Fixtures\WorkspaceProbe;

/**
 * Path-based tenancy (docs/path-based-tenancy-plan.md): the tenant slug is the
 * FIRST URL segment ("/<workspace>/app/..."), the master-control panel lives
 * under the central prefix, and Livewire's root-level AJAX endpoints resolve
 * their tenant through the persistent-middleware pass.
 *
 * Path-mode only: under the subdomain rollback strategy the tenancy lives in
 * the host again and every URL shape here is wrong by design.
 */
beforeEach(function (): void {
    if (config('tenancy.routing') !== 'path') {
        $this->markTestSkipped('Path-mode only (docs/path-based-tenancy-plan.md).');
    }
});

it('resolves the tenant from the first path segment on a panel request', function (): void {
    $tenant = currentTestTenant();

    // Guests are redirected to the (tenant-branded) login page.
    $this->get(tenantUrl('/app'))
        ->assertRedirect(url('/'.$tenant->slug.'/app/login'));

    $this->get(url('/'.$tenant->slug.'/app/login'))
        ->assertOk()
        ->assertSee('Sign in');

    expect(app(CurrentContext::class)->tenant()->id)->toBe($tenant->id);
});

it('404s an unknown workspace', function (): void {
    $this->get('/does-not-exist/app')
        ->assertNotFound();
});

it('403s a suspended workspace', function (): void {
    currentTestTenant()->update(['status' => Tenant::STATUS_SUSPENDED]);

    $this->get(tenantUrl('/app'))
        ->assertForbidden();
});

it('keeps the central panel off the tenant prefix and vice versa', function (): void {
    $admin = fullAdmin();

    // A tenant user reaching the central panel is bounced to the central login.
    $this->actingAs($admin)
        ->get('/'.config('tenancy.central_prefix'))
        ->assertRedirect(route('filament.central.auth.login'));

    // A request through the tenant prefix is resolved as a tenant, and the
    // tenant panel's auth guard redirects a central admin to the tenant login.
    $central = CentralAdmin::create([
        'name' => 'Landlord',
        'email' => 'landlord-'.uniqid().'@vellix.test',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($central, 'central')
        ->get(tenantUrl('/app'))
        ->assertRedirect(route('filament.app.auth.login'));
});

it('severs a session minted on another tenant and does not resurrect it', function (): void {
    $myTenant = currentTestTenant();
    $otherTenant = Tenant::create(['name' => 'Beta Co', 'slug' => 'beta-co', 'status' => Tenant::STATUS_ACTIVE]);

    $myUser = app(CurrentContext::class)->runForTenant($myTenant, fn () => fullAdmin());

    // A browser with MY tenant's session opens BETA CO's workspace: the
    // session is severed and thrown back to the OTHER tenant's login page
    // (URL defaults during the request reflect the requested workspace).
    $this->actingAs($myUser)
        ->get(url('/'.$otherTenant->slug.'/app'))
        ->assertRedirect(url('/'.$otherTenant->slug.'/app/login'));

    $this->assertGuest('web');

    // The severed session must not resurrect on the next request.
    $this->get(url('/'.$otherTenant->slug.'/app/login'))
        ->assertOk();
});

it('rotates the remember token on severance so a stale remember cookie cannot ride back in', function (): void {
    $myTenant = currentTestTenant();
    $otherTenant = Tenant::create(['name' => 'Gamma Co', 'slug' => 'gamma-co', 'status' => Tenant::STATUS_ACTIVE]);

    $myUser = app(CurrentContext::class)->runForTenant($myTenant, fn () => fullAdmin());
    $oldToken = Str::random(60);
    $myUser->setRememberToken($oldToken);
    $myUser->save();

    // The value the guard stores in the remember cookie
    // ("{id}|{rememberToken}|{passwordHmac}"); the cookie itself is encrypted.
    $recaller = $myUser->id.'|'.$oldToken.'|'.auth('web')->hashPasswordForCookie($myUser->getAuthPassword());

    $this->actingAs($myUser)
        ->withCookie(auth('web')->getRecallerName(), encrypt($recaller))
        ->get(url('/'.$otherTenant->slug.'/app'))
        ->assertRedirect(url('/'.$otherTenant->slug.'/app/login'));

    // The remember token is rotated server-side (Laravel's SessionGuard
    // cycled it — the plan's assumption that logout queues a forget-cookie
    // was wrong for this version; rotation is the actual guarantee).
    expect($myUser->refresh()->remember_token)->not->toBe($oldToken);

    // A follow-up request carrying the STALE remember cookie cannot
    // resurrect the account (documents/path-based-tenancy-plan.md Phase 3).
    $this->withSession([])
        ->withCookie(auth('web')->getRecallerName(), encrypt($recaller))
        ->get(url('/'.$otherTenant->slug.'/app/login'))
        ->assertOk();

    $this->assertGuest('web');
});

it('backs the workspace segment into every tenant route URL', function (): void {
    $slug = currentTestTenant()->slug;

    expect(route('filament.app.pages.dashboard'))->toBe(url('/'.$slug.'/app'))
        ->and(route('filament.app.auth.login'))->toBe(url('/'.$slug.'/app/login'))
        ->and(route('pin-login'))->toBe(url('/'.$slug.'/pin-login'))
        ->and(route('impersonate.consume', ['token' => 'abc123']))->toBe(url('/'.$slug.'/impersonate/abc123'));
});

it('a livewire update request still resolves its tenant via persistent middleware', function (): void {
    $tenant = currentTestTenant();
    $user = fullAdmin();
    testBranch();

    $probe = Livewire::test(WorkspaceProbe::class);
    expect($probe)->toBeInstanceOf(Testable::class);

    // Simulate the snapshot of a component mounted at the tenant dashboard:
    // the memo carries the ACTUAL page path, which is the only thing
    // Livewire's persistent-middleware pass has to resolve the workspace from.
    $snapshot = $probe->snapshot;
    $snapshot['memo']['path'] = '/'.$tenant->slug.'/app';

    unset($snapshot['checksum']);
    $snapshot['checksum'] = Checksum::generate($snapshot);

    $response = $this->actingAs($user)
        ->withHeaders(['X-Livewire' => '1'])
        ->postJson(EndpointResolver::prefix().'/update', [
            'components' => [[
                'snapshot' => json_encode($snapshot),
                'updates' => [],
                'calls' => [],
            ]],
        ])
        ->assertOk();

    $html = $response->json('components.0.effects.html');

    // Tenant bound during the update (persistent pass) — not 'none' — and the
    // tenant-scoped Branch query saw the tenant (1 branch, not 0).
    expect($html)->toContain('id="probe-slug">'.$tenant->slug.'</span>')
        ->and($html)->toContain('id="probe-branches">1</span>');
});

it('rejects a livewire update snapshot pointing at an unknown workspace', function (): void {
    $user = fullAdmin();

    $probe = Livewire::test(WorkspaceProbe::class);
    $snapshot = $probe->snapshot;
    $snapshot['memo']['path'] = '/no-such-workspace/app';

    unset($snapshot['checksum']);
    $snapshot['checksum'] = Checksum::generate($snapshot);

    $this->actingAs($user)
        ->withHeaders(['X-Livewire' => '1'])
        ->postJson(EndpointResolver::prefix().'/update', [
            'components' => [[
                'snapshot' => json_encode($snapshot),
                'updates' => [],
                'calls' => [],
            ]],
        ])
        // Unknown workspace -> IdentifyTenant's first pass-404 would abort before
        // the update cycle; 404 either way is the required failure mode.
        ->assertStatus(404);
});
