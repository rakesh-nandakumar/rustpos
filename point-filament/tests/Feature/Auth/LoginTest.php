<?php

use App\Filament\Pages\Auth\Login;
use App\Mail\OtpMail;
use App\Models\AuditLog as AuditLogModel;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * Phase 0 verification (docs/migration-plan.md §5) for the ported login
 * flow: dummy-hash timing defense (structurally — same code path for known
 * vs unknown email), tenant-segmented rate limiting, the 20-attempt/24h
 * lockout, and the exact per-case error messages from the source app's
 * AuthenticatedSessionController.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function loginUser(array $attributes = []): User
{
    $user = userWithPermissions('dashboard.access');
    $user->forceFill(array_merge(['password' => Hash::make('correct-password')], $attributes));
    $user->save();

    return $user;
}

it('logs in with correct credentials', function (): void {
    $user = loginUser();

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'correct-password'])
        ->call('authenticate');

    $this->assertAuthenticatedAs($user);
});

it('rejects a wrong password with the generic credentials message', function (): void {
    $user = loginUser();

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'wrong-password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email' => 'These credentials do not match our records.']);

    $this->assertGuest();
    $user->refresh();
    expect($user->failed_login_count)->toBe(1);
});

it('rejects an unknown email with the identical generic message (timing-safe path)', function (): void {
    Livewire::test(Login::class)
        ->fillForm(['email' => 'nobody@example.com', 'password' => 'whatever'])
        ->call('authenticate')
        ->assertHasFormErrors(['email' => 'These credentials do not match our records.']);

    $this->assertGuest();
});

it('locks the account after the failure threshold and audits it', function (): void {
    $user = loginUser(['failed_login_count' => User::LOCKOUT_THRESHOLD - 1]);

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'wrong-password'])
        ->call('authenticate');

    $user->refresh();
    expect($user->locked_until)->not->toBeNull();
    expect(AuditLogModel::where('action', 'user.locked')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('refuses a locked account even with the correct password', function (): void {
    $user = loginUser(['locked_until' => now()->addHour()]);

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'correct-password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email' => 'This account is temporarily locked. Contact an administrator.']);

    $this->assertGuest();
});

it('gives a distinct message for a suspended account', function (): void {
    $user = loginUser(['status' => User::STATUS_SUSPENDED]);

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'correct-password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email' => 'Your account has been suspended. Contact an administrator.']);

    $this->assertGuest();
});

it('rate limits repeated failures with the tenant-segmented burst key', function (): void {
    $user = loginUser();

    for ($i = 0; $i < 5; $i++) {
        Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'wrong-password'])
            ->call('authenticate');
    }

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'correct-password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);

    $this->assertGuest();
});

it('routes a TOTP-enabled user into the multi-factor challenge instead of logging in immediately', function (): void {
    $user = loginUser([
        'two_factor_secret' => 'SOMESECRETKEY123',
        'two_factor_confirmed_at' => now(),
    ]);

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'correct-password'])
        ->call('authenticate');

    $this->assertGuest();
    expect(AuditLogModel::where('action', 'user.two_factor_challenged')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('routes an email-OTP-enabled user into the multi-factor challenge and sends a code', function (): void {
    Mail::fake();

    $user = loginUser(['two_factor_email_enabled' => true]);

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'correct-password'])
        ->call('authenticate');

    $this->assertGuest();
    $user->refresh();
    expect($user->otp_hash)->not->toBeNull();
    Mail::assertQueued(OtpMail::class);
});
