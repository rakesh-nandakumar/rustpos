<?php

/**
 * Guests on plain (non-Filament) `auth:*` routes are sent to the login of the
 * panel that owns the guard. There is no route named `login` in this app, so
 * Laravel's default redirect used to 500 with "Route [login] not defined".
 */
beforeEach(function (): void {
    if (config('tenancy.routing') !== 'path') {
        $this->markTestSkipped('Path-mode only (docs/path-based-tenancy-plan.md).');
    }
});

it('redirects a guest on /migrate to the central login', function (): void {
    $this->get('/migrate')
        ->assertRedirect(route('filament.central.auth.login'));
});

it('redirects a guest on a tenant auth route to that workspace login', function (): void {
    $tenant = currentTestTenant();

    $this->get(tenantUrl('/products/1/barcode.png'))
        ->assertRedirect(url('/'.$tenant->slug.'/app/login'));
});
