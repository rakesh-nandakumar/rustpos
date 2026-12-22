<?php

use App\Filament\Widgets\ExpiringStockWidget;
use App\Filament\Widgets\IsmsStatsOverview;
use App\Filament\Widgets\LowStockWidget;
use App\Filament\Widgets\RecentInvoicesWidget;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Phase 11 (docs/migration-plan.md) — the tenant dashboard, ported from
 * Isms\IsmsDashboardController::index().
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function dashboardUser(Branch $branch): User
{
    $user = userWithPermissions('dashboard.access');
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

function dashboardProduct(): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'DASH'], ['name' => 'DASH', 'is_active' => true]);

    $product = Product::create([
        'name' => 'Dashboard Item '.uniqid(),
        'sku' => 'DASH-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
    ]);
    // The product row no longer carries a price — keep it in memory so
    // dashboardStock()'s lot prices itself from it (the lot IS the price).
    $product->setAttribute('sale_price', 100);

    return $product;
}

/** Stock a product with a sellable lot — the lot IS the price. */
function dashboardStock(Product $product, Branch $branch, float $qty): void
{
    app(StockMovementService::class)->record(
        branchId: $branch->id, productId: $product->id,
        movementTypeCode: MovementType::PURCHASE, quantityChange: $qty, unitCost: 10,
    );

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'DASH-B-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $product->sale_price,
        'batch_cost' => 10,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

it('computes today\'s sales, collections and outstanding balance', function (): void {
    $branch = testBranch();
    $this->actingAs(dashboardUser($branch));
    $product = dashboardProduct();
    dashboardStock($product, $branch, 10);

    // Fully paid.
    app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 100]],
        splits: [['method' => 'cash', 'amount' => 200]],
    );
    // Unpaid — contributes to outstanding only.
    app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
    );

    $widget = Livewire::test(IsmsStatsOverview::class)->instance();
    $stats = (fn () => $this->getStats())->call($widget);

    $byLabel = collect($stats)->mapWithKeys(fn ($stat) => [
        (fn () => $this->label)->call($stat) => (fn () => $this->value)->call($stat),
    ]);

    expect($byLabel['Sales today'])->toBe('Rs. 300.00');
    expect($byLabel['Collected today'])->toBe('Rs. 200.00');
    expect($byLabel['Outstanding'])->toBe('Rs. 100.00');
});

it('renders the dashboard page with the full widget grid', function (): void {
    $branch = testBranch();
    $this->actingAs(dashboardUser($branch));

    $this->get(tenantUrl('/app'))->assertOk();
});

it('is only visible to a user with dashboard.access', function (): void {
    $branch = testBranch();
    $unprivileged = userWithPermissions('isms_products.access');
    $unprivileged->warehouses()->attach($branch->id);
    $this->actingAs($unprivileged);

    expect(IsmsStatsOverview::canView())->toBeFalse();

    $this->actingAs(dashboardUser($branch));
    expect(IsmsStatsOverview::canView())->toBeTrue();
});

it('lists products at or below the low-stock threshold, lowest first', function (): void {
    $branch = testBranch();
    $this->actingAs(dashboardUser($branch));

    $low = dashboardProduct();
    dashboardStock($low, $branch, 3);

    $healthy = dashboardProduct();
    dashboardStock($healthy, $branch, 50);

    $out = dashboardProduct();
    // Zero stock — never moved.

    $rows = Livewire::test(LowStockWidget::class)->instance()->getTable()->getRecords();

    $ids = $rows->pluck('id')->all();
    expect($ids)->toContain($low->id);
    expect($ids)->toContain($out->id);
    expect($ids)->not->toContain($healthy->id);

    // Lowest first: the zero-stock product sorts ahead of the 3-unit one.
    expect($rows->first()->id)->toBe($out->id);
});

it('lists the ten most recent invoices for the branch', function (): void {
    $branch = testBranch();
    $this->actingAs(dashboardUser($branch));
    $product = dashboardProduct();
    dashboardStock($product, $branch, 20);

    $invoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
    );

    $rows = Livewire::test(RecentInvoicesWidget::class)->instance()->getTable()->getRecords();

    expect($rows->pluck('id')->all())->toContain($invoice->id);
});

it('excludes invoices from another branch on the recent-invoices widget', function (): void {
    $branch = testBranch();
    $user = dashboardUser($branch);
    $this->actingAs($user);
    $product = dashboardProduct();
    dashboardStock($product, $branch, 10);
    $ownInvoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
    );

    // A different branch's invoice, created via a direct tenant-context call
    // (bypassing the current branch binding) so it exists in the same tenant
    // but on a branch this widget must not surface.
    $otherBranch = Branch::create(['name' => 'Elsewhere', 'is_active' => true]);
    dashboardStock($product, $otherBranch, 10);
    $otherInvoice = app(InvoiceService::class)->create(
        header: ['channel' => 'sales_order', 'branch_id' => $otherBranch->id],
        lines: [['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 100]],
    );

    $rows = Livewire::test(RecentInvoicesWidget::class)->instance()->getTable()->getRecords();
    $ids = $rows->pluck('id')->all();

    expect($ids)->toContain($ownInvoice->id);
    expect($ids)->not->toContain($otherInvoice->id);
});

function dashboardBatch(Branch $branch, Product $product, string $number, string $expiryDate, int $qty = 5): StockBatch
{
    return StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => $number,
        'received_quantity' => $qty, 'available_quantity' => $qty,
        'expiry_date' => $expiryDate,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);
}

it('lists batches expiring within 30 days, expired ones always included', function (): void {
    $branch = testBranch();
    $this->actingAs(dashboardUser($branch));
    $product = dashboardProduct();

    $expired = dashboardBatch($branch, $product, 'B-EXP', now()->subDay()->toDateString());
    $critical = dashboardBatch($branch, $product, 'B-CRIT', now()->addDays(3)->toDateString());
    $warning = dashboardBatch($branch, $product, 'B-WARN', now()->addDays(20)->toDateString());
    dashboardBatch($branch, $product, 'B-OK', now()->addDays(90)->toDateString());

    $rows = Livewire::test(ExpiringStockWidget::class)->instance()->getTable()->getRecords();
    $numbers = $rows->pluck('internal_batch_number')->all();

    expect($numbers)->toContain($expired->internal_batch_number);
    expect($numbers)->toContain($critical->internal_batch_number);
    expect($numbers)->toContain($warning->internal_batch_number);
    expect($numbers)->not->toContain('B-OK');
});

it('orders expiring stock soonest-first and skips empty or dateless batches', function (): void {
    $branch = testBranch();
    $this->actingAs(dashboardUser($branch));
    $product = dashboardProduct();

    dashboardBatch($branch, $product, 'B-LATE', now()->addDays(10)->toDateString());
    dashboardBatch($branch, $product, 'B-EARLY', now()->addDays(2)->toDateString());
    // Zero available quantity — must not surface.
    dashboardBatch($branch, $product, 'B-EMPTY', now()->addDays(1)->toDateString(), qty: 0);
    // No expiry date — must not surface.
    StockBatch::create([
        'branch_id' => $branch->id, 'product_id' => $product->id,
        'internal_batch_number' => 'B-DATELESS', 'received_quantity' => 5, 'available_quantity' => 5,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    $rows = Livewire::test(ExpiringStockWidget::class)->instance()->getTable()->getRecords();
    $numbers = $rows->pluck('internal_batch_number')->all();

    expect($numbers)->toBe(['B-EARLY', 'B-LATE']);
});

it('excludes another branch from the expiring stock widget', function (): void {
    $branch = testBranch();
    $this->actingAs(dashboardUser($branch));
    $product = dashboardProduct();

    dashboardBatch($branch, $product, 'B-OWN', now()->addDays(5)->toDateString());

    $otherBranch = Branch::create(['name' => 'Elsewhere', 'is_active' => true]);
    dashboardBatch($otherBranch, $product, 'B-OTHER', now()->addDays(2)->toDateString());

    $rows = Livewire::test(ExpiringStockWidget::class)->instance()->getTable()->getRecords();
    $numbers = $rows->pluck('internal_batch_number')->all();

    expect($numbers)->toContain('B-OWN');
    expect($numbers)->not->toContain('B-OTHER');
});
