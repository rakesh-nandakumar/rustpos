<?php

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\StockBatchResource\Pages\ListStockBatches;
use App\Filament\Resources\StockBatchResource\Pages\ViewStockBatch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\LotPricingService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->actingAs(fullAdmin());
    $this->branch = testBranch();
    app(CurrentContext::class)->setBranch($this->branch->id);
    $department = \App\Models\Department::create(['name' => 'Dept', 'is_active' => true]);
    $category = MainCategory::create(['name' => 'Pricing', 'sort_code' => 'PRC', 'department_id' => $department->id]);
    $this->product = Product::create(['name' => 'Pricing shoes', 'sku' => 'PRICE-1', 'main_category_id' => $category->id, 'department_id' => $department->id,
        'base_unit_id' => UnitOfMeasure::first()->id, 'is_batch_tracked' => true]);
    $this->lot = StockBatch::create(['product_id' => $this->product->id, 'branch_id' => $this->branch->id,
        'internal_batch_number' => 'PRICE-LOT', 'received_quantity' => 10, 'available_quantity' => 10,
        'batch_cost' => 20, 'sale_price' => 100, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE)]);
});

it('edits both prices from the item master table and stock batch menu', function (): void {
    // The lot table is part of the product's own form: no Save button of its own, the product's Save does it.
    Livewire::test(EditProduct::class, ['record' => $this->product->id])->assertDontSee('Save pricing')
        ->set('data.lot_rows.l'.$this->lot->id.'.cost', '25.123456')
        ->set('data.lot_rows.l'.$this->lot->id.'.price', '120')
        ->call('save')->assertHasNoErrors();
    expect((float) $this->lot->fresh()->batch_cost)->toBe(25.123456);
    expect((float) $this->lot->fresh()->sale_price)->toBe(120.0);
    Livewire::test(ListStockBatches::class)->callTableAction('editPricing', $this->lot, data: ['batch_cost' => 30, 'sale_price' => 150])
        ->assertHasNoTableActionErrors();
    expect((float) $this->lot->fresh()->batch_cost)->toBe(30.0);
    expect((float) $this->lot->fresh()->sale_price)->toBe(150.0);
    Livewire::test(ViewStockBatch::class, ['record' => $this->lot->id])
        ->callAction('editPricing', data: ['batch_cost' => 35, 'sale_price' => 160])->assertHasNoActionErrors();
    expect((float) $this->lot->fresh()->batch_cost)->toBe(35.0);
});

it('preserves old invoice costs while repricing future sales', function (): void {
    app(StockMovementService::class)->record($this->branch->id, $this->product->id, MovementType::PURCHASE, 10, 20, stockBatchId: $this->lot->id);
    $sell = fn () => app(InvoiceService::class)->create(['branch_id' => $this->branch->id, 'channel' => 'sales'], [[
        'product_id' => $this->product->id, 'product_name' => $this->product->name, 'quantity' => 1, 'unit_price' => 100,
    ]])->fresh('items');
    $before = $sell();
    app(LotPricingService::class)->update($this->lot, 40, 120);
    expect((float) $before->fresh('items')->items->sum('cogs_total'))->toBe(20.0);
    expect((float) $sell()->items->sum('cogs_total'))->toBe(40.0);
});

it('rejects invalid prices and requires explicit editing permission', function (): void {
    expect(fn () => app(LotPricingService::class)->update($this->lot, -1, 120))->toThrow(ValidationException::class);
    expect(fn () => app(LotPricingService::class)->update($this->lot, 20, 0))->toThrow(ValidationException::class);
    $this->actingAs(userWithPermissions('inventory_batches.access', 'inventory_batches.view'));
    expect(fn () => app(LotPricingService::class)->update($this->lot, 20, 100))->toThrow(HttpException::class);
});

it('updates every physical lot of unified stock in the same branch', function (): void {
    $this->product->update(['is_batch_tracked' => false]);
    $other = $this->lot->replicate();
    $other->uuid = null;
    $other->internal_batch_number = 'POOL-SECOND';
    $other->save();
    app(LotPricingService::class)->update($this->lot, 0, 120, fromProduct: true);
    expect((float) $other->fresh()->batch_cost)->toBe(0.0)->and((float) $other->fresh()->sale_price)->toBe(120.0);
});

it('preserves costs when cost tracking is disabled while allowing selling price updates', function (): void {
    setTenantSettings(['cost_tracking_mode' => 'disabled']);
    app(LotPricingService::class)->update($this->lot, 999, 120);
    expect((float) $this->lot->fresh()->batch_cost)->toBe(20.0)->and((float) $this->lot->fresh()->sale_price)->toBe(120.0);
});
