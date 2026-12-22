<?php

use App\Models\User;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;

/**
 * Smoke-tests the custom-screen surfaces the user-visible UI depends on:
 * the POS terminal, the report pages, and the Sales Order create form.
 * These render server-side Blade/Alpine views, so a 200 + expected markup
 * proves they are wired up (theme CSS included).
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
});

function smokeOperator(): User
{
    return fullAdmin();
}

it('renders the POS terminal with the terminal markup and the custom theme css', function (): void {
    $this->actingAs(smokeOperator())
        ->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->assertSee('x-data="posTerminal', false)
        ->assertSee('fi-pos', false)
        ->assertSee('Complete Sale', false);
});

it('renders the theme stylesheet (viteTheme registered)', function (): void {
    $html = $this->actingAs(smokeOperator())
        ->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->getContent();

    // Dev server href: http://[::1]:5174/resources/css/filament/app/theme.css
    // Production build href: /build/assets/theme-<hash>.css
    $hasTheme = str_contains($html, 'filament/app/theme.css') || str_contains($html, '/build/assets/theme-');
    expect($hasTheme)->toBeTrue();
});

it('renders the sales report page', function (): void {
    $this->actingAs(smokeOperator())
        ->get(tenantUrl('/app/reports/sales'))
        ->assertOk()
        ->assertSee('Sales Report', false);
});

it('renders the invoices report page', function (): void {
    $this->actingAs(smokeOperator())
        ->get(tenantUrl('/app/reports/invoices'))
        ->assertOk()
        ->assertSee('Export CSV', false);
});

it('renders the sales order create terminal with the order-desk markup', function (): void {
    $this->actingAs(smokeOperator())
        ->get(tenantUrl('/app/sales-orders/create'))
        ->assertOk()
        ->assertSee('x-data="salesOrderTerminal', false)
        ->assertSee('fi-create-sales-order', false)
        ->assertSee('Record advance payment', false);
});
