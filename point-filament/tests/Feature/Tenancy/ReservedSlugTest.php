<?php

use App\Filament\Central\Resources\TenantResource\Pages\CreateTenant;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Reserved slug namespace (docs/path-based-tenancy-plan.md Phase 5): a slug
 * shares the first-URL-segment namespace with real top-level paths, so a
 * tenant named "admin", "migrate" etc. is rejected AT THE FORM or the CLI —
 * never discovered at the router.
 */
beforeEach(function (): void {
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
});

it('rejects a reserved slug on the tenant create form', function (): void {
    foreach (config('tenancy.reserved_slugs', []) as $reserved) {
        Livewire::test(CreateTenant::class)
            ->fillForm([
                'name' => 'Acme '.$reserved,
                'slug' => $reserved,
                'admin_name' => 'Acme Admin',
                'admin_email' => 'acme-'.$reserved.'@example.test',
            ])
            ->call('create')
            ->assertHasFormErrors(['slug']);
    }
});

it('rejects the central prefix itself on the tenant create form', function (): void {
    Livewire::test(CreateTenant::class)
        ->fillForm([
            'name' => 'Admin Corp',
            'slug' => config('tenancy.central_prefix'),
            'admin_name' => 'Admin Admin',
            'admin_email' => 'admin-corp@example.test',
        ])
        ->call('create')
        ->assertHasFormErrors(['slug']);
});

it('rejects a reserved slug in the provisioning CLI', function (): void {
    $this->artisan('tenants:provision', ['name' => 'Admin Corp', 'slug' => config('tenancy.central_prefix')])
        ->expectsOutputToContain('The selected slug is invalid.')
        ->assertFailed();
});
