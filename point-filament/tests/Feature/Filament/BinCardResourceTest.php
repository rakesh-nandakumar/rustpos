<?php

use App\Filament\Resources\BinCardResource\Pages\ListBinCard;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\StockMovement;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 4 (docs/migration-plan.md) — ported from BinCardController.
 * Read-only ledger, branch-filtered when a branch is operationally
 * selected, plus a separately-permissioned CSV export.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('renders the bin card list page for a permitted user', function (): void {
    $user = userWithPermissions('isms_bin_card.access');
    $this->actingAs($user);

    $this->get(tenantUrl('/app/bin-cards'))->assertOk();
});

it('only shows movements for the operationally selected branch', function (): void {
    $user = userWithPermissions('isms_bin_card.access');
    $branchA = testBranch();
    $branchB = Branch::create(['name' => 'Branch B', 'is_active' => true]);
    $user->warehouses()->attach($branchA->id);
    app(CurrentContext::class)->setBranch($branchA->id);
    $this->actingAs($user);

    $main = MainCategory::create(['name' => 'Jewellery', 'sort_code' => 'JWL', 'is_active' => true]);
    $product = Product::create(['name' => 'Gold Ring', 'sku' => 'JWL-GEN-001', 'main_category_id' => $main->id, 'base_unit_id' => UnitOfMeasure::first()->id, 'sale_price' => 100]);
    $movementType = MovementType::first();

    StockMovement::create(['branch_id' => $branchA->id, 'product_id' => $product->id, 'movement_type_id' => $movementType->id, 'quantity_before' => 0, 'quantity_change' => 5, 'quantity_after' => 5]);
    StockMovement::create(['branch_id' => $branchB->id, 'product_id' => $product->id, 'movement_type_id' => $movementType->id, 'quantity_before' => 0, 'quantity_change' => 5, 'quantity_after' => 5]);

    Livewire::test(ListBinCard::class)
        ->assertCanSeeTableRecords(StockMovement::where('branch_id', $branchA->id)->get())
        ->assertCanNotSeeTableRecords(StockMovement::where('branch_id', $branchB->id)->get());
});

it('hides the export action without isms_bin_card.export', function (): void {
    $user = userWithPermissions('isms_bin_card.access');
    $this->actingAs($user);

    Livewire::test(ListBinCard::class)
        ->assertTableActionHidden('export');
});

it('shows the export action with isms_bin_card.export', function (): void {
    $user = userWithPermissions('isms_bin_card.access', 'isms_bin_card.export');
    $this->actingAs($user);

    Livewire::test(ListBinCard::class)
        ->assertTableActionVisible('export');
});
