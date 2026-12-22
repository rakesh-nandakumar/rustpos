<?php

use App\Models\AuditLog as AuditLogModel;
use App\Models\Central\Tenant;
use App\Services\CurrentContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Phase 0 security-audit verification (docs/migration-plan.md §5) for the
 * cross-domain impersonation hand-off: single-use token, 2-minute TTL,
 * tenant-replay protection, and audit trail on both ends.
 */
it('mints a single-use token and hands off to the correct tenant, logging in as the target user', function (): void {
    $tenant = currentTestTenant();
    $admin = fullAdmin();

    // Simulate what Central\ImpersonationController::start() does (its own
    // route requires the `central` guard, tested separately by controller
    // unit coverage) — mint the token the same way.
    $token = Str::random(48);
    Cache::put("impersonate:{$token}", [
        'user_id' => $admin->id,
        'tenant_id' => $tenant->id,
        'by_email' => 'platform@vellix.com',
    ], now()->addMinutes(2));

    $this->get(tenantUrl("/impersonate/{$token}"))->assertRedirect();

    $this->assertAuthenticatedAs($admin);
    expect(session('impersonator.by_email'))->toBe('platform@vellix.com');
    expect(AuditLogModel::where('action', 'user.impersonated')->where('subject_id', $admin->id)->exists())->toBeTrue();
});

it('refuses a token minted for a different tenant', function (): void {
    $myTenant = currentTestTenant();
    $otherTenant = Tenant::create(['name' => 'Other Co', 'slug' => 'other-co', 'status' => Tenant::STATUS_ACTIVE]);

    $otherAdmin = app(CurrentContext::class)->runForTenant($otherTenant, fn () => fullAdmin());

    $token = Str::random(48);
    Cache::put("impersonate:{$token}", [
        'user_id' => $otherAdmin->id,
        'tenant_id' => $otherTenant->id,
        'by_email' => 'platform@vellix.com',
    ], now()->addMinutes(2));

    // Hit it under MY workspace's path prefix, not the token's tenant.
    $this->get(tenantUrl("/impersonate/{$token}"))->assertForbidden();
    $this->assertGuest();
});

it('cannot be replayed once consumed', function (): void {
    $tenant = currentTestTenant();
    $admin = fullAdmin();

    $token = Str::random(48);
    Cache::put("impersonate:{$token}", [
        'user_id' => $admin->id,
        'tenant_id' => $tenant->id,
        'by_email' => 'platform@vellix.com',
    ], now()->addMinutes(2));

    $this->get(tenantUrl("/impersonate/{$token}"))->assertRedirect();
    auth('web')->logout();

    $this->get(tenantUrl("/impersonate/{$token}"))->assertForbidden();
    $this->assertGuest();
});

it('rejects an expired token', function (): void {
    $tenant = currentTestTenant();
    $admin = fullAdmin();

    $token = Str::random(48);
    // Already-expired entry — Cache::put with a past TTL is immediately a miss.
    Cache::put("impersonate:{$token}", [
        'user_id' => $admin->id,
        'tenant_id' => $tenant->id,
        'by_email' => 'platform@vellix.com',
    ], now()->subMinute());

    $this->get(tenantUrl("/impersonate/{$token}"))->assertForbidden();
    $this->assertGuest();
});

it('stop clears the impersonator flag and fully logs out', function (): void {
    $admin = fullAdmin();

    $this->actingAs($admin)
        ->withSession(['impersonator' => ['by_email' => 'platform@vellix.com']])
        ->post(tenantUrl('/impersonate/stop'))
        ->assertRedirect();

    $this->assertGuest();
});

it('renders the end-impersonation banner while an impersonator session is active', function (): void {
    $admin = fullAdmin();

    $this->actingAs($admin)
        ->withSession(['impersonator' => ['by_email' => 'platform@vellix.com']])
        ->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->assertSee('End impersonation')
        ->assertSee('platform@vellix.com')
        ->assertSee('impersonate/stop');
});

it('hides the end-impersonation banner for a normal session', function (): void {
    $this->actingAs(fullAdmin())
        ->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->assertDontSee('End impersonation');
});
