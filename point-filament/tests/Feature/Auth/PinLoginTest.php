<?php

use App\Models\AuditLog as AuditLogModel;
use App\Models\User;
use App\Services\DeviceTokenService;
use Illuminate\Support\Facades\Hash;

/**
 * Phase 0 security-audit verification (docs/migration-plan.md §5) for the
 * PIN login route, which is deliberately outside both auth and guest
 * middleware. Confirms: rate limiting is wired, wrong-PIN and
 * untrusted-device are indistinguishable, locked/inactive accounts are
 * rejected, and PIN is never a downgrade path for an account with a
 * stronger factor configured.
 */
function pinUser(array $attributes = []): User
{
    $user = userWithPermissions('dashboard.access');
    $user->forceFill(array_merge(['pin_hash' => Hash::make('1234')], $attributes));
    $user->save();

    return $user;
}

it('logs in with a valid device token + pin and writes an audit entry', function (): void {
    $user = pinUser();
    $token = app(DeviceTokenService::class)->issue($user);

    $response = $this->postJson(tenantUrl('/pin-login'), [
        'device_token' => $token,
        'pin' => '1234',
    ]);

    $response->assertOk();
    $this->assertAuthenticatedAs($user);

    expect(AuditLogModel::where('action', 'user.pin_login')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('rejects a wrong pin with the same generic error as an untrusted device', function (): void {
    $user = pinUser();
    $token = app(DeviceTokenService::class)->issue($user);

    $wrongPin = $this->postJson(tenantUrl('/pin-login'), ['device_token' => $token, 'pin' => '9999']);
    $badToken = $this->postJson(tenantUrl('/pin-login'), ['device_token' => 'not-a-real-token', 'pin' => '1234']);

    $wrongPin->assertStatus(422)->assertJson(['code' => 'device_untrusted']);
    $badToken->assertStatus(422)->assertJson(['code' => 'device_untrusted']);
    expect($wrongPin->json('message'))->toBe($badToken->json('message'));
    $this->assertGuest();
});

it('refuses pin login for a locked account', function (): void {
    $user = pinUser(['locked_until' => now()->addHour()]);
    $token = app(DeviceTokenService::class)->issue($user);

    $this->postJson(tenantUrl('/pin-login'), ['device_token' => $token, 'pin' => '1234'])
        ->assertStatus(422)
        ->assertJson(['code' => 'account_unavailable']);
    $this->assertGuest();
});

it('never allows pin login to downgrade an account with TOTP configured', function (): void {
    $user = pinUser(['two_factor_secret' => encrypt('SECRETKEY'), 'two_factor_confirmed_at' => now()]);
    $token = app(DeviceTokenService::class)->issue($user);

    $this->postJson(tenantUrl('/pin-login'), ['device_token' => $token, 'pin' => '1234'])
        ->assertStatus(422)
        ->assertJson(['code' => 'stronger_auth_required']);
    $this->assertGuest();
});

it('never allows pin login to downgrade an account with email-OTP enabled', function (): void {
    $user = pinUser(['two_factor_email_enabled' => true]);
    $token = app(DeviceTokenService::class)->issue($user);

    $this->postJson(tenantUrl('/pin-login'), ['device_token' => $token, 'pin' => '1234'])
        ->assertStatus(422)
        ->assertJson(['code' => 'stronger_auth_required']);
    $this->assertGuest();
});

it('is rate limited', function (): void {
    $user = pinUser();

    for ($i = 0; $i < 10; $i++) {
        $this->postJson(tenantUrl('/pin-login'), ['device_token' => 'bad', 'pin' => '1234']);
    }

    $this->postJson(tenantUrl('/pin-login'), ['device_token' => 'bad', 'pin' => '1234'])
        ->assertStatus(429);
});
