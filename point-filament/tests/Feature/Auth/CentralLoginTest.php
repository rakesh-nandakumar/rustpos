<?php

use App\Filament\Central\Pages\Auth\Login;
use App\Models\Central\CentralAdmin;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 0 verification for the central/landlord login (docs/migration-plan.md
 * §5) — separate guard, no rate limiting/lockout (matches the source app),
 * TOTP-only MFA.
 */
beforeEach(function (): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
});

it('logs in an active central admin with correct credentials', function (): void {
    $admin = CentralAdmin::create([
        'name' => 'Platform Admin',
        'email' => 'admin@vellix.com',
        'password' => 'secret-password',
        'is_active' => true,
    ]);

    Livewire::test(Login::class)
        ->fillForm(['email' => $admin->email, 'password' => 'secret-password'])
        ->call('authenticate');

    $this->assertAuthenticatedAs($admin, 'central');
});

it('rejects an inactive central admin', function (): void {
    $admin = CentralAdmin::create([
        'name' => 'Disabled Admin',
        'email' => 'disabled@vellix.com',
        'password' => 'secret-password',
        'is_active' => false,
    ]);

    Livewire::test(Login::class)
        ->fillForm(['email' => $admin->email, 'password' => 'secret-password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email' => 'These credentials do not match our records.']);

    $this->assertGuest('central');
});

it('routes a TOTP-enabled central admin into the challenge instead of logging in immediately', function (): void {
    $admin = CentralAdmin::create([
        'name' => 'Secure Admin',
        'email' => 'secure@vellix.com',
        'password' => 'secret-password',
        'is_active' => true,
    ]);
    $admin->forceFill([
        'two_factor_secret' => 'SOMESECRETKEY123',
        'two_factor_confirmed_at' => now(),
    ])->save();

    Livewire::test(Login::class)
        ->fillForm(['email' => $admin->email, 'password' => 'secret-password'])
        ->call('authenticate');

    $this->assertGuest('central');
});
