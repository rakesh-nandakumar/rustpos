<?php

use App\Filament\Pages\Auth\Login;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

/**
 * Signing out and straight back in on the same workspace — the ordinary end
 * of a shift. Path tenancy makes this the one login that arrives with no
 * "intended" URL in the session (logout just invalidated it), so the
 * post-login redirect has to be built from the workspace route, never from the
 * panel's raw "{workspace}/app" path (which 404s as an unknown workspace).
 */
beforeEach(function (): void {
    if (config('tenancy.routing') !== 'path') {
        $this->markTestSkipped('Path-mode only (docs/path-based-tenancy-plan.md).');
    }

    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function roundTripUser(): User
{
    $user = fullAdmin();
    $user->forceFill(['password' => Hash::make('correct-password')])->save();

    return $user;
}

it('logs out to the workspace login page and logs back in to the workspace dashboard', function (): void {
    $slug = currentTestTenant()->slug;
    $user = roundTripUser();

    $this->actingAs($user)
        ->post(url('/'.$slug.'/app/logout'))
        ->assertRedirect(url('/'.$slug.'/app/login'));

    $this->assertGuest('web');

    // A fresh, empty session — exactly what logout leaves behind.
    $this->flushSession();

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'correct-password'])
        ->call('authenticate')
        ->assertRedirect(url('/'.$slug.'/app'));

    $this->assertAuthenticatedAs($user, 'web');

    // And the place it lands actually exists.
    $this->get(url('/'.$slug.'/app'))->assertOk();
});

it('sends an already signed-in user who opens the login page to the workspace dashboard', function (): void {
    $slug = currentTestTenant()->slug;

    $this->actingAs(roundTripUser())
        ->get(url('/'.$slug.'/app/login'))
        ->assertRedirect(url('/'.$slug.'/app'));
});
