<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Filament\Pages\Pos;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

/**
 * Quick stock batch and product creation from the POS terminal itself.
 *
 * A cashier can create a small batch with opening stock for an existing
 * product, or create a brand-new product (with main and sub category, each
 * creatable on the spot) plus mandatory opening stock, straight from the till.
 */
beforeEach(function (): void {
    (new \Database\Seeders\MenuSeeder)->run();
    (new \Database\Seeders\PermissionsAndRolesSeeder)->run();
    (new \Database\Seeders\LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

/** A cashier who can access the POS. */
function qcCashier(Branch $branch, string ...$permissions): \App\Models\User
{
    $user = userWithPermissions(...($permissions ?: ['pos.access', 'pos.checkout']));
    $user->warehouses()->attach($branch->id);
    Auth::login($user);
    app(\App\Services\CurrentContext::class)->setBranch($branch->id);

    return $user;
}

/** An open shift on a fresh till, selected as this device's till. */
function qcOpenShift(Branch $branch, float $opening = 0): \App\Models\Sales\PosSession
{
    $till = \App\Models\Sales\Till::create([
        'identifier' => 'TILL-'.uniqid(),
        'name' => 'Front Till',
        'branch_id' => $branch->id,
        'is_active' => true,
    ]);

    session(['pos_till_id' => $till->id]);

    return app(\App\Services\PosSessionService::class)->open(
        branchId: $branch->id,
        tillId: $till->id,
        openingBalance: $opening,
    );
}

/** Mounts the POS page for calling actions. */
function qcPos()
{
    return Livewire::test(Pos::class);
}

describe('Quick batch creation from the till', function () {
    it('creates an active batch with opening stock and a sale price', function (): void {
        $branch = testBranch();
        $user = qcCashier($branch);
        $session = qcOpenShift($branch);

        $main = MainCategory::firstOrCreate(['sort_code' => 'QC'], ['name' => 'QC Cat', 'is_active' => true]);
        $unit = UnitOfMeasure::first();
        $product = Product::create([
            'name' => 'Existing Product'.uniqid(),
            'sku' => 'QCEX-'.uniqid(),
            'main_category_id' => $main->id,
            'base_unit_id' => $unit->id,
            'is_batch_tracked' => true,
        ]);

        $pos = qcPos();
        $pos->call('createBatch', [
            'product_id' => $product->id,
            'quantity' => 10,
            'sale_price' => 150.00,
            'notes' => 'Till-side opening stock',
        ])->assertOk();

        $batch = StockBatch::where('product_id', $product->id)
            ->where('branch_id', $branch->id)
            ->where('sale_price', 150.00)
            ->first();

        expect($batch)->not->toBeNull();
        expect((float) $batch->available_quantity)->toBe(10.0);
        expect((float) $batch->received_quantity)->toBe(10.0);
        expect($batch->notes)->toBe('Till-side opening stock');
        expect($batch->status?->code)->toBe(Status::BATCH_ACTIVE);
    });

    it('refuses an empty batch where the workspace does not sell into minus stock', function (): void {
        $branch = testBranch();
        qcCashier($branch);
        qcOpenShift($branch);

        $product = Product::create([
            'name' => 'Empty batch product'.uniqid(),
            'sku' => 'QCZERO-'.uniqid(),
            'main_category_id' => MainCategory::firstOrCreate(['sort_code' => 'QCZ'], ['name' => 'QCZ', 'is_active' => true])->id,
            'base_unit_id' => UnitOfMeasure::first()->id,
            'is_batch_tracked' => true,
        ]);

        qcPos()->call('createBatch', ['product_id' => $product->id, 'quantity' => 0, 'sale_price' => 90])
            ->assertReturned(fn (array $result): bool => $result['ok'] === false);

        expect(StockBatch::where('product_id', $product->id)->count())->toBe(0);
    });

    it('opens an empty batch where the workspace sells into minus stock', function (): void {
        setTenantSettings(['pos_allow_negative_stock' => true]);

        $branch = testBranch();
        qcCashier($branch);
        qcOpenShift($branch);

        $product = Product::create([
            'name' => 'Empty batch product'.uniqid(),
            'sku' => 'QCZERO-'.uniqid(),
            'main_category_id' => MainCategory::firstOrCreate(['sort_code' => 'QCZ'], ['name' => 'QCZ', 'is_active' => true])->id,
            'base_unit_id' => UnitOfMeasure::first()->id,
            'is_batch_tracked' => true,
        ]);

        qcPos()->call('createBatch', ['product_id' => $product->id, 'quantity' => 0, 'sale_price' => 90])
            ->assertReturned(fn (array $result): bool => $result['ok'] === true);

        $batch = StockBatch::where('product_id', $product->id)->sole();
        expect((float) $batch->sale_price)->toBe(90.0)->and((float) $batch->available_quantity)->toBe(0.0);
    });

    it('records batch cost when cost tracking is enabled', function (): void {
        $branch = testBranch();
        qcCashier($branch);
        qcOpenShift($branch);

        $product = Product::create([
            'name' => 'Costed Product'.uniqid(),
            'sku' => 'QCCOST-'.uniqid(),
            'main_category_id' => MainCategory::firstOrCreate(['sort_code' => 'QCC'], ['name' => 'QCC', 'is_active' => true])->id,
            'base_unit_id' => UnitOfMeasure::first()->id,
            'is_batch_tracked' => true,
        ]);

        qcPos()->call('createBatch', [
            'product_id' => $product->id,
            'quantity' => 4,
            'sale_price' => 150,
            'batch_cost' => 75.125,
        ])->assertReturned(fn (array $result): bool => $result['ok'] === true);

        expect((float) StockBatch::where('product_id', $product->id)->value('batch_cost'))->toBe(75.125);
    });

    it('requires batch cost when cost tracking is required', function (): void {
        setTenantSettings(['cost_tracking_mode' => 'required']);

        $branch = testBranch();
        qcCashier($branch);
        qcOpenShift($branch);

        $product = Product::create([
            'name' => 'Required Cost Product'.uniqid(),
            'sku' => 'QCREQ-'.uniqid(),
            'main_category_id' => MainCategory::firstOrCreate(['sort_code' => 'QCR'], ['name' => 'QCR', 'is_active' => true])->id,
            'base_unit_id' => UnitOfMeasure::first()->id,
            'is_batch_tracked' => true,
        ]);

        qcPos()->call('createBatch', [
            'product_id' => $product->id,
            'quantity' => 4,
            'sale_price' => 150,
        ])->assertReturned(fn (array $result): bool => $result['ok'] === false);

        expect(StockBatch::where('product_id', $product->id)->exists())->toBeFalse();
    });

    it('does not store batch cost when cost tracking is disabled', function (): void {
        setTenantSettings(['cost_tracking_mode' => 'disabled']);

        $branch = testBranch();
        qcCashier($branch);
        qcOpenShift($branch);

        $product = Product::create([
            'name' => 'Uncosted Product'.uniqid(),
            'sku' => 'QCDIS-'.uniqid(),
            'main_category_id' => MainCategory::firstOrCreate(['sort_code' => 'QCD'], ['name' => 'QCD', 'is_active' => true])->id,
            'base_unit_id' => UnitOfMeasure::first()->id,
            'is_batch_tracked' => true,
        ]);

        qcPos()->call('createBatch', [
            'product_id' => $product->id,
            'quantity' => 4,
            'sale_price' => 150,
            'batch_cost' => 75,
        ])->assertReturned(fn (array $result): bool => $result['ok'] === true);

        expect(StockBatch::where('product_id', $product->id)->value('batch_cost'))->toBeNull();
    });

    it('requires a branch to be selected', function (): void {
        // No branch set → resolveBranchId returns null.
        $pos = qcPos();
        $pos->call('createBatch', [
            'product_id' => 1,
            'quantity' => 10,
            'sale_price' => 100.00,
        ])->assertReturned([
            'ok' => false,
            'errors' => ['Select a branch to sell from first.'],
        ]);
    });

    it('requires quantity above zero', function (): void {
        $branch = testBranch();
        $user = qcCashier($branch);
        qcOpenShift($branch);

        $product = Product::create([
            'name' => 'P'.uniqid(),
            'sku' => 'QCP-'.uniqid(),
            'main_category_id' => MainCategory::firstOrCreate(['sort_code' => 'QC2'], ['name' => 'QC2', 'is_active' => true])->id,
            'base_unit_id' => UnitOfMeasure::first()->id,
            'is_batch_tracked' => true,
        ]);

        $pos = qcPos();
        $pos->call('createBatch', [
            'product_id' => $product->id,
            'quantity' => 0,
            'sale_price' => 100.00,
        ])->assertOk();

        $pos->assertReturned(fn (array $result): bool => $result['ok'] === false);
    });
});

describe('Quick product creation from the till', function () {
    it('creates a product with main category, sub category, opening stock, and batch', function (): void {
        $branch = testBranch();
        $user = qcCashier($branch);
        qcOpenShift($branch);

        $pos = qcPos();
        $pos->call('createProduct', [
            'name' => 'Fresh Product'.uniqid(),
            'main_category_name' => 'Beverages',
            'sub_category_name' => 'Cold Drinks',
            'unit_id' => UnitOfMeasure::first()->id,
            'quantity' => 5,
            'sale_price' => 120.00,
            'vat_rate' => 0,
            'notes' => 'POS opening stock',
        ])->assertOk();

        $product = Product::where('name', 'like', 'Fresh Product%')->first();
        expect($product)->not->toBeNull();
        expect((bool) $product->is_active)->toBeTrue();

        $main = MainCategory::where('name', 'Beverages')->first();
        expect($main)->not->toBeNull();
        expect($product->main_category_id)->toBe($main->id);

        $sub = SubCategory::where('name', 'Cold Drinks')->where('main_category_id', $main->id)->first();
        expect($sub)->not->toBeNull();
        expect($product->sub_category_id)->toBe($sub->id);

        $batch = StockBatch::where('product_id', $product->id)
            ->where('branch_id', $branch->id)
            ->first();

        expect($batch)->not->toBeNull();
        expect((float) $batch->available_quantity)->toBe(5.0);
        expect((float) $batch->sale_price)->toBe(120.00);
        expect($batch->notes)->toBe('POS opening stock');
        expect($batch->status?->code)->toBe(Status::BATCH_ACTIVE);
    });

    it('requires opening stock above zero', function (): void {
        $branch = testBranch();
        $user = qcCashier($branch);
        qcOpenShift($branch);

        $pos = qcPos();
        $pos->call('createProduct', [
            'name' => 'NoStock'.uniqid(),
            'main_category_name' => 'Cat',
            'quantity' => 0,
            'sale_price' => 100.00,
        ])->assertOk();

        expect(Product::where('name', 'like', 'NoStock%')->exists())->toBeFalse();
    });

    it('requires a main category', function (): void {
        $branch = testBranch();
        $user = qcCashier($branch);
        qcOpenShift($branch);

        $pos = qcPos();
        $pos->call('createProduct', [
            'name' => 'NoCat'.uniqid(),
            'quantity' => 5,
            'sale_price' => 100.00,
        ])->assertOk();

        expect(Product::where('name', 'like', 'NoCat%')->exists())->toBeFalse();
    });

    it('reuses an existing main category by id instead of duplicating', function (): void {
        $branch = testBranch();
        $user = qcCashier($branch);
        qcOpenShift($branch);

        $existing = MainCategory::firstOrCreate(['sort_code' => 'REUSE'], ['name' => 'Reuse Me', 'is_active' => true]);
        $unit = UnitOfMeasure::first();

        $pos = qcPos();
        $pos->call('createProduct', [
            'name' => 'Reused Cat'.uniqid(),
            'main_category_id' => $existing->id,
            'unit_id' => $unit->id,
            'quantity' => 3,
            'sale_price' => 50.00,
        ])->assertOk();

        $product = Product::where('name', 'like', 'Reused Cat%')->first();
        expect($product->main_category_id)->toBe($existing->id);
        expect(MainCategory::where('name', 'Reuse Me')->count())->toBe(1);
    });

    it('requires sale price above zero', function (): void {
        $branch = testBranch();
        $user = qcCashier($branch);
        qcOpenShift($branch);

        $pos = qcPos();
        $pos->call('createProduct', [
            'name' => 'NoPrice'.uniqid(),
            'main_category_name' => 'Cat',
            'quantity' => 5,
            'sale_price' => 0,
        ])->assertOk();

        expect(Product::where('name', 'like', 'NoPrice%')->exists())->toBeFalse();
    });
});
