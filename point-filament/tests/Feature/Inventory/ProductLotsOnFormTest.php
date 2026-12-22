<?php

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\StockAdjustmentResource\Pages\CreateStockAdjustment;
use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\CurrentContext;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * The product page prices and adds lots in one Save: the lot table's boxes are
 * part of the form, and a lot added under it is created by a stock adjustment.
 */
beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
    $department = \App\Models\Department::create(['name' => 'Dept', 'is_active' => true]);
    $category = MainCategory::create(['name' => 'Lots', 'sort_code' => 'LOT', 'department_id' => $department->id]);
    $this->product = Product::create(['name' => 'Lot shoes', 'sku' => 'LOT-1', 'main_category_id' => $category->id, 'department_id' => $department->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true]);
    $this->lot = StockBatch::create(['product_id' => $this->product->id, 'branch_id' => $this->branch->id,
        'internal_batch_number' => 'LOT-OLD', 'received_quantity' => 10, 'available_quantity' => 10,
        'sale_price' => 100, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE)]);
    BranchStock::create(['branch_id' => $this->branch->id, 'product_id' => $this->product->id, 'quantity' => 10]);
});

it('saves a re-priced lot with the product, and only the lots that changed', function (): void {
    $key = 'data.lot_rows.l'.$this->lot->id;

    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->assertFormSet(['lot_rows.l'.$this->lot->id.'.price' => '100.00'])
        ->set($key.'.price', '135')
        ->call('save')
        ->assertHasNoFormErrors();

    expect((float) $this->lot->fresh()->sale_price)->toBe(135.0);
});

it('refuses a bad lot price and saves nothing else from the page', function (): void {
    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->fillForm(['name' => 'Should not stick'])
        ->set('data.lot_rows.l'.$this->lot->id.'.price', '0')
        ->call('save')
        ->assertHasErrors();

    expect($this->product->fresh()->name)->toBe('Lot shoes')
        ->and((float) $this->lot->fresh()->sale_price)->toBe(100.0);
});

it('adds a new lot under the table as a stock adjustment when the product is saved', function (): void {
    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->set('data.new_lots', [['branch_id' => $this->branch->id, 'quantity' => '6', 'sale_price' => '150', 'batch_cost' => '', 'expiry_date' => '', 'manufacture_date' => '', 'note' => '']])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertSet('data.new_lots', []);

    $lot = StockBatch::where('product_id', $this->product->id)->where('id', '!=', $this->lot->id)->sole();
    expect((float) $lot->sale_price)->toBe(150.0)
        ->and((float) $lot->available_quantity)->toBe(6.0)
        ->and((float) $lot->received_quantity)->toBe(6.0)
        // The boxes left blank are no dates and no cost, not "today" or zero.
        ->and($lot->expiry_date)->toBeNull()
        ->and($lot->manufacture_date)->toBeNull();

    $adjustment = StockAdjustment::sole();
    expect($adjustment->stock_batch_id)->toBe($lot->id)
        ->and((float) $adjustment->before_stock)->toBe(0.0)
        ->and((float) $adjustment->new_stock)->toBe(6.0)
        ->and((float) $adjustment->diff)->toBe(6.0);

    expect(BranchStock::quantityFor($this->branch->id, $this->product->id))->toBe(16.0);
});

it('refuses a new lot without a price or quantity and rolls the whole save back', function (): void {
    Livewire::test(EditProduct::class, ['record' => $this->product->id])
        ->fillForm(['name' => 'Should not stick'])
        ->set('data.new_lots', [['branch_id' => $this->branch->id, 'quantity' => '6', 'sale_price' => '', 'batch_cost' => '', 'expiry_date' => '', 'manufacture_date' => '', 'note' => '']])
        ->call('save')
        ->assertHasErrors();

    expect($this->product->fresh()->name)->toBe('Lot shoes')
        ->and(StockBatch::where('product_id', $this->product->id)->count())->toBe(1)
        ->and(StockAdjustment::count())->toBe(0);
});

it('does not offer new lots for a product that is not batch-tracked', function (): void {
    $this->product->update(['is_batch_tracked' => false]);

    Livewire::test(EditProduct::class, ['record' => $this->product->id])->assertDontSee('+ Add new lot');
    Livewire::test(EditProduct::class, ['record' => $this->product->fresh()->forceFill(['is_batch_tracked' => true])->id])->assertDontSee('Save pricing');
});

it('adds a new lot from the Stock Adjustments form too, as an adjustment of that lot', function (): void {
    $reason = \App\Models\Lookups\AdjustmentReason::first();

    Livewire::test(CreateStockAdjustment::class)
        ->fillForm([
            'branch_id' => $this->branch->id,
            'product_id' => $this->product->id,
            'adjustment_reason_id' => $reason->id,
            'new_lot' => true,
            'new_stock' => 4,
            'new_lot_sale_price' => 80,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $lot = StockBatch::where('product_id', $this->product->id)->where('id', '!=', $this->lot->id)->sole();
    expect((float) $lot->sale_price)->toBe(80.0)->and((float) $lot->available_quantity)->toBe(4.0);
    expect(StockAdjustment::sole()->stock_batch_id)->toBe($lot->id);
});

it('asks for a selling price when the Stock Adjustments form adds a new lot', function (): void {
    Livewire::test(CreateStockAdjustment::class)
        ->fillForm([
            'branch_id' => $this->branch->id,
            'product_id' => $this->product->id,
            'adjustment_reason_id' => \App\Models\Lookups\AdjustmentReason::first()->id,
            'new_lot' => true,
            'new_stock' => 4,
        ])
        ->call('create')
        ->assertHasFormErrors(['new_lot_sale_price']);

    expect(StockAdjustment::count())->toBe(0);
});
