<?php

use App\Filament\Resources\SalesOrderResource\Pages\CreateSalesOrder;
use App\Models\Branch;
use App\Models\User;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * A user restricted to exactly one branch should never be asked to pick it —
 * the terminal resolves the sole branch automatically and skips the blocking
 * branch picker, mirroring the old form's auto-filled and locked branch
 * field.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('auto-selects the sole branch on the sales order terminal for a single-branch user', function (): void {
    $branch = Branch::create(['name' => 'Only Branch', 'is_active' => true]);

    $user = userWithPermissions('isms_sales_orders.access', 'isms_sales_orders.create');
    $user->warehouses()->attach($branch->id);

    $this->actingAs($user);

    $page = Livewire::test(CreateSalesOrder::class);

    expect($page->viewData('branchRequired'))->toBeFalse();
    expect($page->viewData('selectedBranchId'))->toBe($branch->id);
});

it('blocks the terminal behind the branch picker when the user has several', function (): void {
    $branchA = Branch::create(['name' => 'Branch A', 'is_active' => true]);
    $branchB = Branch::create(['name' => 'Branch B', 'is_active' => true]);

    $user = userWithPermissions('isms_sales_orders.access', 'isms_sales_orders.create');
    $user->warehouses()->attach([$branchA->id, $branchB->id]);

    $this->actingAs($user);

    $page = Livewire::test(CreateSalesOrder::class);

    expect($page->viewData('branchRequired'))->toBeTrue();
    expect($page->viewData('selectedBranchId'))->toBeNull();
    expect($page->viewData('products'))->toBe([]);
});

it('remembers an explicitly chosen branch across page loads', function (): void {
    $branchA = Branch::create(['name' => 'Branch A', 'is_active' => true]);
    $branchB = Branch::create(['name' => 'Branch B', 'is_active' => true]);

    $user = userWithPermissions('isms_sales_orders.access', 'isms_sales_orders.create');
    $user->warehouses()->attach([$branchA->id, $branchB->id]);

    $this->actingAs($user);

    // First visit: no pick yet — the picker is up.
    $page = Livewire::test(CreateSalesOrder::class);
    expect($page->viewData('branchRequired'))->toBeTrue();

    // The desk picks a branch (persisted server-side to the session) — the
    // picker is gone on the next load, same as the old form's field default.
    $result = Livewire::test(CreateSalesOrder::class)
        ->instance()
        ->selectBranch($branchB->id);

    expect($result['ok'])->toBeTrue();

    $page = Livewire::test(CreateSalesOrder::class);
    expect($page->viewData('branchRequired'))->toBeFalse();
    expect($page->viewData('selectedBranchId'))->toBe($branchB->id);
});

it('refuses to select a branch the user cannot access', function (): void {
    $branchA = Branch::create(['name' => 'Branch A', 'is_active' => true]);
    $foreign = Branch::create(['name' => 'Foreign Branch', 'is_active' => true]);

    $user = userWithPermissions('isms_sales_orders.access', 'isms_sales_orders.create');
    $user->warehouses()->attach([$branchA->id, $foreign->id]);

    $this->actingAs($user);

    $foreign2 = Branch::create(['name' => 'No Access Branch', 'is_active' => true]);

    $result = Livewire::test(CreateSalesOrder::class)
        ->instance()
        ->selectBranch($foreign2->id);

    expect($result['ok'])->toBeFalse();
    expect($result['errors'])->toContain('You do not have access to that branch.');
});
