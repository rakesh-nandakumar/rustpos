<?php

use App\Filament\Resources\SalesOrderResource\Pages\CreateSalesOrder;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

/**
 * The order desk asks for the customer and the order's dates / rep / status /
 * note in a sheet opened by "Place Order", not in the order panel while lines
 * are still being added.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('asks for the customer and order details in the Place Order sheet, not the order panel', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_sales_orders.access', 'isms_sales_orders.create');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);
    $this->actingAs($user);

    $html = $this->get(CreateSalesOrder::getUrl())->assertOk()->getContent();

    $sheet = strpos($html, 'x-show="placeOrderOpen"');
    $panelButton = strpos($html, 'x-on:click="openPlaceOrder()"');

    expect($sheet)->not->toBeFalse()
        ->and($panelButton)->not->toBeFalse();

    // Every one of these lives inside the sheet, which comes after the panel.
    foreach (['Delivery deadline', 'Sales rep', 'Search customers', 'Note (optional)'] as $field) {
        expect(strpos($html, $field))->toBeGreaterThan($sheet, "{$field} should be inside the Place Order sheet");
    }

    // The panel's button opens the sheet; only the sheet's button submits.
    expect(substr_count($html, 'x-on:click="placeOrder()"'))->toBe(1)
        ->and(strpos($html, 'x-on:click="placeOrder()"'))->toBeGreaterThan($sheet);
});
