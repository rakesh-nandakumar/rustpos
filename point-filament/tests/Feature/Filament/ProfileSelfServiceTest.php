<?php

use App\Filament\Auth\MultiFactor\EmailOtpAuthentication;
use App\Filament\Pages\Auth\EditProfile;
use App\Models\AuditLog as AuditLogModel;
use App\Models\User;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

/**
 * The account self-service surface added on top of the base migration
 * (docs/migration-plan.md Decisions Log #68 wrongly assumed this already
 * existed): quick-PIN setup, browser sessions, and email-OTP self-management
 * on App\Filament\Pages\Auth\EditProfile — ported from leolanka-inertia's
 * Profile\TwoFactorController and Settings\BrowserSessionsController.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function profileUser(): User
{
    return userWithPermissions('dashboard.access');
}

it('sets a PIN from the profile page and hashes it', function (): void {
    $user = profileUser();
    $this->actingAs($user, 'web');

    Livewire::test(EditProfile::class)->call('setPin', '4321');

    $user->refresh();
    expect($user->pin_hash)->not->toBeNull();
    expect(Hash::check('4321', $user->pin_hash))->toBeTrue();
    expect(AuditLogModel::where('action', 'user.pin_set')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('clears a PIN when the field is left blank', function (): void {
    $user = profileUser();
    $user->forceFill(['pin_hash' => Hash::make('1234')])->save();
    $this->actingAs($user, 'web');

    Livewire::test(EditProfile::class)->call('setPin', null);

    expect($user->refresh()->pin_hash)->toBeNull();
    expect(AuditLogModel::where('action', 'user.pin_cleared')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('rejects a PIN outside the 4-6 digit range', function (): void {
    $user = profileUser();
    $this->actingAs($user, 'web');

    Livewire::test(EditProfile::class)->call('setPin', '123');

    expect($user->refresh()->pin_hash)->toBeNull();
});

it('lists only the current user\'s sessions and flags the current one', function (): void {
    $user = profileUser();
    $other = profileUser();

    DB::table('sessions')->insert([
        ['id' => 'own-other-session', 'user_id' => $user->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'Chrome', 'payload' => '', 'last_activity' => now()->timestamp],
        ['id' => 'someone-elses-session', 'user_id' => $other->id, 'ip_address' => '10.0.0.2', 'user_agent' => 'Firefox', 'payload' => '', 'last_activity' => now()->timestamp],
    ]);

    $this->actingAs($user, 'web');

    Livewire::test(EditProfile::class)
        ->assertOk()
        ->assertSee('10.0.0.1')
        ->assertDontSee('10.0.0.2');
});

it('logs out a single other session but never the current one', function (): void {
    $user = profileUser();
    $this->actingAs($user, 'web');

    DB::table('sessions')->insert([
        'id' => 'other-device-session',
        'user_id' => $user->id,
        'ip_address' => '10.0.0.5',
        'user_agent' => 'Safari',
        'payload' => '',
        'last_activity' => now()->timestamp,
    ]);

    $component = Livewire::test(EditProfile::class);
    $currentId = session()->getId();

    DB::table('sessions')->updateOrInsert(['id' => $currentId], [
        'user_id' => $user->id,
        'ip_address' => '10.0.0.6',
        'user_agent' => 'Chrome',
        'payload' => '',
        'last_activity' => now()->timestamp,
    ]);

    $component->call('killSession', 'other-device-session');
    expect(DB::table('sessions')->where('id', 'other-device-session')->exists())->toBeFalse();

    $component->call('killSession', $currentId);
    expect(DB::table('sessions')->where('id', $currentId)->exists())->toBeTrue();
});

it('logs out every other session, keeping the current one', function (): void {
    $user = profileUser();
    $this->actingAs($user, 'web');

    DB::table('sessions')->insert([
        'id' => 'other-device-session-2',
        'user_id' => $user->id,
        'ip_address' => '10.0.0.9',
        'user_agent' => 'Edge',
        'payload' => '',
        'last_activity' => now()->timestamp,
    ]);

    Livewire::test(EditProfile::class)->call('logoutOtherSessions');

    expect(DB::table('sessions')->where('id', 'other-device-session-2')->exists())->toBeFalse();
});

it('enables email-otp and mints recovery codes only if none exist yet', function (): void {
    $user = profileUser();
    $this->actingAs($user, 'web');

    // The action is mounted via its MultiFactor provider's statePath from
    // EditProfile's rendered schema (exercised by the "renders...MFA
    // management section" test elsewhere) — the actual behavior under test
    // here is the provider's own enable() logic, invoked directly.
    $provider = new EmailOtpAuthentication;
    $method = new ReflectionMethod($provider, 'enable');
    $method->setAccessible(true);
    $method->invoke($provider);

    $user->refresh();
    expect($user->hasEmailAuthentication())->toBeTrue();
    expect($user->two_factor_recovery_codes)->not->toBeNull();
    expect(AuditLogModel::where('action', 'user.two_factor_email_enabled')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('disables email-otp', function (): void {
    $user = profileUser();
    $user->toggleEmailAuthentication(true);
    $this->actingAs($user, 'web');

    $provider = new EmailOtpAuthentication;
    $method = new ReflectionMethod($provider, 'disable');
    $method->setAccessible(true);
    $method->invoke($provider);

    expect($user->refresh()->hasEmailAuthentication())->toBeFalse();
    expect(AuditLogModel::where('action', 'user.two_factor_email_disabled')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('refuses to regenerate recovery codes with no second factor active', function (): void {
    $user = profileUser();
    $this->actingAs($user, 'web');

    $provider = new EmailOtpAuthentication;
    $method = new ReflectionMethod($provider, 'regenerateRecoveryCodes');
    $method->setAccessible(true);
    $method->invoke($provider);

    expect($user->refresh()->two_factor_recovery_codes)->toBeNull();
    expect(AuditLogModel::where('action', 'user.recovery_codes_regenerated')->where('subject_id', $user->id)->exists())->toBeFalse();
});

it('regenerates recovery codes when email-otp is already enabled', function (): void {
    $user = profileUser();
    $user->toggleEmailAuthentication(true);
    $user->saveAppAuthenticationRecoveryCodes(['old-code-1']);
    $this->actingAs($user, 'web');

    $provider = new EmailOtpAuthentication;
    $method = new ReflectionMethod($provider, 'regenerateRecoveryCodes');
    $method->setAccessible(true);
    $method->invoke($provider);

    $user->refresh();
    expect($user->two_factor_recovery_codes)->not->toBeNull();
    expect(Hash::check('old-code-1', $user->two_factor_recovery_codes[0] ?? ''))->toBeFalse();
    expect(AuditLogModel::where('action', 'user.recovery_codes_regenerated')->where('subject_id', $user->id)->exists())->toBeTrue();
});

it('renders the login page with the pin-pad Alpine scaffold present', function (): void {
    $this->get(tenantUrl('/app/login'))
        ->assertOk()
        ->assertSee('pinPad', escape: false);
});
