<?php

use App\Models\BranchStock;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Inventory\Grn;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\Purchasing\SupplierLedger;
use App\Models\StockMovement;
use App\Services\CurrentContext;
use App\Services\OpeningStockService;
use Database\Seeders\LookupSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    (new LookupSeeder)->run();
    $this->openingBranch = testBranch();
    $this->openingUser = fullAdmin();
    $this->actingAs($this->openingUser);
    app(CurrentContext::class)->setBranch($this->openingBranch->id);
});

function openingServiceProduct(array $overrides = []): Product
{
    $category = MainCategory::firstOrCreate(['sort_code' => 'OS'], ['name' => 'Opening stock', 'is_active' => true]);

    return Product::create(array_replace([
        'name' => 'Opening service product',
        'sku' => 'OS-'.uniqid(),
        'main_category_id' => $category->id,
        'base_unit_id' => UnitOfMeasure::where('code', UnitOfMeasure::KG)->firstOrFail()->id,
        'is_batch_tracked' => false,
        'is_serial_tracked' => false,
        'is_expiry_tracked' => false,
    ], $overrides));
}

function openingServiceErrors(callable $callback): array
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    throw new RuntimeException('Expected opening stock validation to fail.');
}

it('pins the product and base unit and clears tracking fields outside the saved profile', function (): void {
    $product = openingServiceProduct();
    $other = openingServiceProduct();
    $grn = app(OpeningStockService::class)->create($product, [
        'branch_id' => $this->openingBranch->id,
        'supplier_id' => '',
        'items' => [[
            'product_id' => $other->id,
            'unit_id' => 999999,
            'quantity' => 1.2345,
            'unit_cost' => 12,
            'sale_price' => 20,
            'batch_cost' => 999,
            'manufacture_date' => 'invalid stale date',
            'expiry_date' => 'invalid stale date',
            'serial_numbers' => ['UNEXPECTED-SERIAL'],
        ]],
    ], $this->openingUser->id);

    $item = $grn->items()->sole();
    $lot = StockBatch::sole();
    expect((int) $item->product_id)->toBe($product->id)
        ->and((int) $item->unit_id)->toBe($product->base_unit_id)
        ->and($item->manufacture_date)->toBeNull()
        ->and($item->expiry_date)->toBeNull()
        ->and($item->serial_numbers)->toBeNull()
        ->and($item->batch_cost)->toBeNull()
        // The posted receipt rounds 1.2345 x 12 to 14.81; its effective unit
        // cost carries that exact posted amount, including the rounding penny.
        ->and((float) $grn->net_total)->toBe(14.81)
        ->and((float) $lot->batch_cost)->toBe(11.99676)
        ->and((float) $lot->available_quantity)->toBe(1.2345)
        ->and(ProductSerial::count())->toBe(0)
        ->and(BranchStock::quantityFor($this->openingBranch->id, $other->id))->toBe(0.0);
});

it('normalizes comma and newline serial input into individual tracked units', function (): void {
    $product = openingServiceProduct(['is_batch_tracked' => true, 'is_serial_tracked' => true]);
    $grn = app(OpeningStockService::class)->create($product, [
        'branch_id' => $this->openingBranch->id,
        'items' => [['quantity' => 3, 'sale_price' => 20, 'serial_numbers' => " SN-1, SN-2;\n SN-3, "]],
    ], $this->openingUser->id);

    expect($grn->items()->sole()->serial_numbers)->toBe(['SN-1', 'SN-2', 'SN-3'])
        ->and(ProductSerial::orderBy('id')->pluck('serial_number')->all())->toBe(['SN-1', 'SN-2', 'SN-3'])
        ->and(BranchStock::quantityFor($this->openingBranch->id, $product->id))->toBe(3.0);
});

it('rejects quantities that cannot be represented for the products unit or tracking', function (string $unit, bool $serial, string $quantity): void {
    $product = openingServiceProduct([
        'base_unit_id' => UnitOfMeasure::where('code', $unit)->firstOrFail()->id,
        'is_batch_tracked' => $serial,
        'is_serial_tracked' => $serial,
    ]);
    $errors = openingServiceErrors(fn () => app(OpeningStockService::class)->create($product, [
        'branch_id' => $this->openingBranch->id,
        'items' => ['row-uuid' => ['quantity' => $quantity, 'sale_price' => 20, 'serial_numbers' => ['SN-1']]],
    ], $this->openingUser->id));

    expect($errors)->toHaveKey('data.opening_stock.items.row-uuid.quantity')
        ->and(Grn::count())->toBe(0)
        ->and(StockMovement::count())->toBe(0);
})->with([
    'excess decimal precision' => [UnitOfMeasure::KG, false, '1.23456'],
    'below storage precision' => [UnitOfMeasure::KG, false, '0.00001'],
    'quantity overflow' => [UnitOfMeasure::KG, false, '100000000'],
    'fractional discrete unit' => [UnitOfMeasure::EACH, false, '1.5'],
    'fractional serialized unit' => [UnitOfMeasure::KG, true, '1.5'],
]);

it('rejects a supplier belonging to a different tenant before posting stock', function (): void {
    $product = openingServiceProduct();
    $otherTenant = Tenant::create(['name' => 'Other opening business', 'slug' => 'other-opening-service', 'status' => Tenant::STATUS_ACTIVE]);
    $foreign = app(CurrentContext::class)->runForTenant($otherTenant, function (): Supplier {
        (new LookupSeeder)->run();

        return Supplier::create(['name' => 'Foreign supplier', 'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE)]);
    });
    $errors = openingServiceErrors(fn () => app(OpeningStockService::class)->create($product, [
        'branch_id' => $this->openingBranch->id,
        'supplier_id' => $foreign->id,
        'items' => [['quantity' => 2, 'unit_cost' => 10, 'sale_price' => 20]],
    ], $this->openingUser->id));

    expect($errors)->toHaveKey('data.supplier_id')
        ->and(Grn::count())->toBe(0)
        ->and(StockBatch::count())->toBe(0)
        ->and(StockMovement::count())->toBe(0);
});

it('restores the exact branch selection after receiving in another authorized branch', function (string $mode): void {
    $product = openingServiceProduct();
    $other = testBranch(['name' => 'Opening destination']);
    $context = app(CurrentContext::class);
    $context->clearBranchCache();
    if ($mode === 'all') {
        $context->setAllBranches();
    } else {
        $context->setBranch($this->openingBranch->id, explicit: $mode === 'explicit');
    }
    $before = [$context->branchId(), $context->hasExplicitBranch(), $context->isAllBranches()];

    $grn = app(OpeningStockService::class)->create($product, [
        'branch_id' => $other->id,
        'items' => [['quantity' => 2, 'sale_price' => 20]],
    ], $this->openingUser->id);

    expect([$context->branchId(), $context->hasExplicitBranch(), $context->isAllBranches()])->toBe($before)
        ->and((int) $grn->branch_id)->toBe($other->id)
        ->and(BranchStock::quantityFor($other->id, $product->id))->toBe(2.0)
        ->and(BranchStock::quantityFor($this->openingBranch->id, $product->id))->toBe(0.0);
})->with(['implicit', 'explicit', 'all']);

it('rolls back a failed supplier credit check and restores the previous branch context', function (): void {
    $product = openingServiceProduct(['is_batch_tracked' => true, 'is_serial_tracked' => true]);
    $other = testBranch(['name' => 'Failed opening destination']);
    $supplier = Supplier::create([
        'name' => 'Limited supplier', 'credit_limit' => 10, 'outstanding_balance' => 5,
        'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
    ]);
    $context = app(CurrentContext::class);
    $context->clearBranchCache();
    $context->setAllBranches();

    $errors = openingServiceErrors(fn () => app(OpeningStockService::class)->create($product, [
        'branch_id' => $other->id,
        'supplier_id' => $supplier->id,
        'items' => [['quantity' => 1, 'unit_cost' => 20, 'sale_price' => 30, 'serial_numbers' => ['ROLLBACK-SN']]],
    ], $this->openingUser->id));

    expect($errors)->toHaveKey('data.supplier_id')
        ->and($context->isAllBranches())->toBeTrue()
        ->and($context->hasExplicitBranch())->toBeTrue()
        ->and($context->branchId())->toBeNull()
        ->and(Grn::count())->toBe(0)
        ->and(StockBatch::count())->toBe(0)
        ->and(StockMovement::count())->toBe(0)
        ->and(ProductSerial::count())->toBe(0)
        ->and(SupplierLedger::count())->toBe(0)
        ->and(BranchStock::quantityFor($other->id, $product->id))->toBe(0.0)
        ->and((float) $supplier->fresh()->outstanding_balance)->toBe(5.0);
});
