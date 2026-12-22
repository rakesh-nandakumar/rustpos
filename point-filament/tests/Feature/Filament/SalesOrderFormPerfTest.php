<?php

use App\Filament\Resources\SalesOrderResource\Pages\CreateSalesOrder;
use App\Filament\Resources\SalesOrderResource\Pages\EditSalesOrder;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Customers\Customer;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\SalesOrderService;
use App\Services\StockMovementService;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Query-count budget for the Sales Order create form.
 *
 * The form's product grid rebuilds its whole catalog payload on every Livewire
 * render, so an unbounded query count there is felt on EVERY interaction —
 * opening the customer dropdown, picking a branch, adding a payment row. These
 * are the numbers that keep it honest.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function perfUser(Branch $branch): User
{
    $user = userWithPermissions(
        'isms_sales_orders.access', 'isms_sales_orders.view', 'isms_sales_orders.view_all',
        'isms_sales_orders.create', 'isms_sales_orders.edit',
    );
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

/** Builds a catalog of $count products, each with one priced, sellable lot. */
function perfCatalog(Branch $branch, int $count): void
{
    static $seq = 0;

    $main = MainCategory::firstOrCreate(['sort_code' => 'PF'], ['name' => 'Perf', 'is_active' => true]);
    $unitId = UnitOfMeasure::first()->id;
    $activeStatus = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE);

    for ($i = 1; $i <= $count; $i++) {
        $seq++;
        $product = Product::create([
            'name' => 'Perf Product '.$seq,
            'sku' => 'PERF-'.$seq,
            'main_category_id' => $main->id,
            'base_unit_id' => $unitId,
            'is_batch_tracked' => true,
        ]);

        app(StockMovementService::class)->record(
            branchId: $branch->id, productId: $product->id,
            movementTypeCode: MovementType::PURCHASE, quantityChange: 25, unitCost: 40,
        );

        StockBatch::create([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'internal_batch_number' => 'PERF-B-'.$seq,
            'received_quantity' => 25,
            'available_quantity' => 25,
            'reserved_quantity' => 0,
            'damaged_quantity' => 0,
            'sale_price' => 100 + $i,
            'batch_cost' => 40,
            'status_id' => $activeStatus,
        ]);
    }
}

/**
 * Runs $work with the query log on and returns the SQL it ran.
 *
 * @return array<int, string>
 */
function sqlDuring(callable $work): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $work();

        return array_map(fn (array $q): string => $q['query'], DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

/** Runs $work with the query log on and returns how many queries it ran. */
function queriesDuring(callable $work): int
{
    return count(sqlDuring($work));
}

/**
 * Not an assertion — a stopwatch. Writes the real numbers to the scratch file
 * named by PERF_REPORT so a change to the form can be measured, not guessed.
 */
it('reports the create form cost', function (): void {
    $report = getenv('PERF_REPORT');

    if (! $report) {
        $this->markTestSkipped('Set PERF_REPORT to a file path to collect numbers.');
    }

    $branch = testBranch();
    $this->actingAs(perfUser($branch));
    perfCatalog($branch, 200);
    $customer = Customer::create(['business_name' => 'Perf Customer', 'phone' => '0771111111', 'is_active' => true]);

    $lines = [];

    $t = microtime(true);
    $mount = queriesDuring(function () use (&$component) {
        $component = Livewire::test(CreateSalesOrder::class);
    });
    $lines[] = sprintf('mount            : %3d queries, %6.0f ms', $mount, (microtime(true) - $t) * 1000);

    $t = microtime(true);
    $branchPick = queriesDuring(fn () => $component->set('data.branch_id', $branch->id));
    $lines[] = sprintf('pick branch      : %3d queries, %6.0f ms', $branchPick, (microtime(true) - $t) * 1000);

    $t = microtime(true);
    $customerPick = queriesDuring(fn () => $component->set('data.customer_id', $customer->id));
    $lines[] = sprintf('pick customer    : %3d queries, %6.0f ms', $customerPick, (microtime(true) - $t) * 1000);

    $t = microtime(true);
    $note = queriesDuring(fn () => $component->set('data.note', 'hello'));
    $lines[] = sprintf('type a note      : %3d queries, %6.0f ms', $note, (microtime(true) - $t) * 1000);

    // The SQL behind the cheapest possible interaction — anything catalog-sized
    // in here is work the form is repeating for no reason.
    DB::flushQueryLog();
    DB::enableQueryLog();
    $component->set('data.note', 'hello again');
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    $lines[] = '';
    $lines[] = 'SQL for one trivial keystroke:';
    foreach ($log as $i => $q) {
        $lines[] = sprintf('  %2d. %s', $i + 1, preg_replace('/\s+/', ' ', substr($q['query'], 0, 190)));
    }

    file_put_contents($report, implode("\n", $lines)."\n");

    expect(true)->toBeTrue();
});

it('keeps the create form render inside its query budget as the catalog grows', function (): void {
    $branch = testBranch();
    $this->actingAs(perfUser($branch));

    // Two catalog sizes, same form: the per-render cost must not scale with
    // the number of products (that is the N+1 this budget exists to catch).
    perfCatalog($branch, 10);
    Customer::create(['business_name' => 'Perf Customer', 'phone' => '0771111111', 'is_active' => true]);

    $small = queriesDuring(fn () => Livewire::test(CreateSalesOrder::class));

    perfCatalog($branch, 60);

    $large = queriesDuring(fn () => Livewire::test(CreateSalesOrder::class));

    // Report the real numbers so a regression shows what it cost, not just that
    // it failed.
    expect($large)->toBeLessThanOrEqual(
        $small + 5,
        "Mount grew from {$small} to {$large} queries when the catalog went 10 → 60 products."
    );
});

it('never touches the catalog when the form re-renders', function (): void {
    $branch = testBranch();
    $this->actingAs(perfUser($branch));

    perfCatalog($branch, 60);
    $customer = Customer::create(['business_name' => 'Perf Customer', 'phone' => '0771111111', 'is_active' => true]);

    // The grid lives on the resource form, which the edit page renders — the
    // create route is the custom full-screen terminal and has no form state to
    // drive. This is the surface whose re-render cost the grid rework targets.
    $order = app(SalesOrderService::class)->create(
        header: ['branch_id' => $branch->id, 'customer_id' => $customer->id],
        lines: [['product_id' => Product::where('is_active', true)->value('id'), 'quantity' => 1]],
    );

    $component = Livewire::test(EditSalesOrder::class, ['record' => $order->getKey()]);

    // These are the interactions that used to feel like a page load: each one
    // re-renders the form, and each one used to rebuild and re-serialize the
    // whole branch-priced catalog to do it. The grid is wire:ignore'd and
    // fetches its own catalog now, so none of them may query products or
    // stock_batches at all.
    foreach ([
        'pick a branch' => fn () => $component->set('data.branch_id', $branch->id),
        'pick a customer' => fn () => $component->set('data.customer_id', $customer->id),
        'type in the note' => fn () => $component->set('data.note', 'Deliver before noon'),
    ] as $label => $interaction) {
        $sql = sqlDuring($interaction);

        $catalogQueries = array_values(array_filter(
            $sql,
            fn (string $q): bool => str_contains($q, '"products"') || str_contains($q, '"stock_batches"'),
        ));

        expect($catalogQueries)->toBe([], "Interaction \"{$label}\" queried the catalog.");
        expect(count($sql))->toBeLessThanOrEqual(
            10,
            "Interaction \"{$label}\" ran ".count($sql).' queries.'
        );
    }
});

it('serves the catalog itself in a fixed number of queries', function (): void {
    $branch = testBranch();
    $this->actingAs(perfUser($branch));

    perfCatalog($branch, 10);
    $instance = Livewire::test(CreateSalesOrder::class)->instance();

    $small = queriesDuring(fn () => $instance->salesOrderCatalog($branch->id));

    perfCatalog($branch, 90);

    // A fresh instance: the service memoises within a request, and the point
    // here is the cost of building the catalog, not of re-reading it.
    $instance = Livewire::test(CreateSalesOrder::class)->instance();
    $large = queriesDuring(fn () => $instance->salesOrderCatalog($branch->id));

    // Flat in the size of the catalog — one products query, its eager loads,
    // and one lot query, whether there are ten products or a hundred.
    expect($large)->toBe($small, "Catalog cost went from {$small} to {$large} queries for 10 → 100 products.");
});
