<?php

use App\Models\MenuItem;
use App\Models\Permission;
use App\Services\CurrentContext;
use App\Services\MenuSync;
use Database\Seeders\Menu\MenuDefinition;
use Database\Seeders\MenuSeeder;

/** Every node in the definition, flattened. */
function menuNodeCount(?array $nodes = null): int
{
    $count = 0;

    foreach ($nodes ?? MenuDefinition::tree() as $node) {
        $count += 1 + menuNodeCount($node['children'] ?? []);
    }

    return $count;
}

it('creates the whole menu on an empty table and does nothing the second time', function () {
    MenuItem::withTrashed()->forceDelete();

    $first = MenuSync::run();

    expect($first['created'])->toBe(menuNodeCount())
        ->and($first['updated'] + $first['restored'] + $first['removed'])->toBe(0)
        ->and(MenuItem::count())->toBe(menuNodeCount());

    expect(MenuSync::run())->toBe(['created' => 0, 'updated' => 0, 'restored' => 0, 'removed' => 0]);
});

it('adds only what is missing and keeps the ids of what exists', function () {
    $this->seed(MenuSeeder::class);

    $syncIssues = MenuItem::where('module_key', 'pos_sync_issues')->firstOrFail();
    $pos = MenuItem::where('module_key', 'pos')->firstOrFail();

    // A deploy of the new module onto a database seeded before it existed.
    $syncIssues->forceDelete();

    $stats = MenuSync::run();

    expect($stats['created'])->toBe(1)
        ->and($stats['updated'])->toBe(0)
        ->and(MenuItem::where('module_key', 'pos_sync_issues')->exists())->toBeTrue()
        ->and(MenuItem::where('module_key', 'pos')->value('id'))->toBe($pos->id);
});

it('updates a changed row in place', function () {
    $this->seed(MenuSeeder::class);

    $pos = MenuItem::where('module_key', 'pos')->firstOrFail();
    $pos->update(['name' => 'Old name', 'actions' => ['access']]);

    $stats = MenuSync::run();

    expect($stats['updated'])->toBe(1)
        ->and($pos->fresh()->name)->toBe('POS Terminal')
        ->and($pos->fresh()->actions)->toContain('checkout');
});

it('moves the Day Book menu item into Point of Sale without replacing its row', function () {
    $this->seed(MenuSeeder::class);

    $dayBook = MenuItem::where('module_key', 'reports_sales_accumulation')->firstOrFail();
    $reports = MenuItem::whereNull('module_key')->where('name', 'Reports')->firstOrFail();
    $pointOfSale = MenuItem::whereNull('module_key')->where('name', 'Point of Sale')->firstOrFail();
    $dayBook->update(['parent_id' => $reports->id, 'name' => 'Sales Accumulation']);

    MenuSync::run();

    expect($dayBook->fresh()->id)->toBe($dayBook->id)
        ->and($dayBook->fresh()->name)->toBe('Day Book')
        ->and($dayBook->fresh()->parent_id)->toBe($pointOfSale->id);
});

it('keeps separate report links that share the same permission module', function () {
    MenuItem::withTrashed()->forceDelete();
    MenuSync::run();

    $reports = MenuItem::where('module_key', 'reports_customers')->orderBy('route_name')->pluck('id', 'route_name');
    expect($reports->keys()->all())->toBe(['reports.customer-payments-new', 'reports.customers']);

    expect(MenuSync::run())->toBe(['created' => 0, 'updated' => 0, 'restored' => 0, 'removed' => 0])
        ->and(MenuItem::where('module_key', 'reports_customers')->orderBy('route_name')->pluck('id', 'route_name')->all())
        ->toBe($reports->all());
});

it('restores a removed row that is back in the definition', function () {
    $this->seed(MenuSeeder::class);

    $row = MenuItem::where('module_key', 'pos_cash_movements')->firstOrFail();
    $row->delete();

    $stats = MenuSync::run();

    expect($stats['restored'])->toBe(1)
        ->and($row->fresh()->trashed())->toBeFalse()
        ->and(MenuItem::withTrashed()->where('module_key', 'pos_cash_movements')->count())->toBe(1);
});

it('removes a row that is no longer in the definition', function () {
    $this->seed(MenuSeeder::class);

    MenuItem::create(['name' => 'Retired', 'module_key' => 'retired_module', 'route_name' => 'x', 'actions' => ['access'], 'order' => 99, 'is_active' => true]);

    $stats = MenuSync::run();

    expect($stats['removed'])->toBe(1)
        ->and(MenuItem::where('module_key', 'retired_module')->exists())->toBeFalse();
});

it('runs through menu:sync, the way /migrate/menu does, and derives the sync-issue permissions', function () {
    MenuItem::withTrashed()->forceDelete();

    $this->artisan('menu:sync')->assertSuccessful();

    foreach (['access', 'resolve', 'void'] as $action) {
        expect(Permission::where('name', "pos_sync_issues.{$action}")->exists())->toBeTrue();
    }

    expect(Permission::where('name', 'pos.edit_price')->exists())->toBeTrue();
});

it('runs from an ordinary console process with no tenant bound', function () {
    $this->seed(MenuSeeder::class);
    userWithPermissions('pos.access');

    $context = app(CurrentContext::class);
    $context->forgetTenant();
    $context->markCentral(false);

    $this->artisan('menu:sync')->assertSuccessful();

    expect(Permission::where('name', 'pos.stock_withdrawal')->exists())->toBeTrue()
        ->and($context->hasTenant())->toBeFalse()
        ->and($context->isCentral())->toBeFalse();
});
