<?php

require_once __DIR__.'/SyncHelpers.php';

use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

/**
 * The offline sales store is loaded for anyone who can sell, however they
 * signed in.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('carries the offline sales store for a cashier', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    spOpenShift($branch);

    $html = $this->get(tenantUrl('/app/pos'))->assertOk()->getContent();

    expect($html)->toContain('window.VellixOutbox = ');
});

it('carries it too when signed in from Master Control, so those sales work offline as well', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    spOpenShift($branch);

    $html = $this->withSession(['impersonator' => ['by_email' => 'platform@vellix.com']])
        ->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('window.VellixOutbox = ')
        ->and($html)->not->toContain('signed in from Master Control. Sales made that way');
});
