<?php

use App\Filament\Pages\Pos;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\People\Employee;
use App\Models\Sales\PosSession;
use App\Models\Sales\QueuedSale;
use App\Models\Sales\Till;
use App\Models\User;
use App\Services\BatchService;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use App\Services\StockMovementService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/*
| Shared fixtures for the instant-checkout / sale-sync tests. Prefixed `sp`
| (sale-sync POS) so they never collide with the helpers other test files
| declare globally (posUser, posProduct, printUser, ...), and loaded with
| require_once so any one of these files can run alone.
*/

/** A cashier who can ring up and check out, with the branch bound as context. */
function spCashier(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'pos.access', 'pos.checkout', 'pos.cart_discount', 'pos.line_discount',
        'pos.voucher', 'pos.loyalty_redeem', 'pos_cash_movements.create',
    ]));
    $user->warehouses()->attach($branch->id);
    app(CurrentContext::class)->setBranch($branch->id);

    return $user;
}

/** An open shift on a fresh till, selected as this device's till. */
function spOpenShift(Branch $branch, float $opening = 0): PosSession
{
    $till = Till::create([
        'identifier' => 'TILL-'.uniqid(),
        'name' => 'Front Till',
        'branch_id' => $branch->id,
        'is_active' => true,
    ]);

    session(['pos_till_id' => $till->id]);

    return app(PosSessionService::class)->open(
        branchId: $branch->id,
        tillId: $till->id,
        openingBalance: $opening,
    );
}

/** A sellable product with one priced lot of `$qty` units at the branch. */
function spStockedProduct(Branch $branch, float $price = 100, float $qty = 10, float $vatRate = 0): Product
{
    $main = MainCategory::firstOrCreate(['sort_code' => 'SYN'], ['name' => 'Sync', 'is_active' => true]);

    $product = Product::create([
        'name' => 'Item '.uniqid(),
        'sku' => 'SYN-'.strtoupper(uniqid()),
        'main_category_id' => $main->id,
        'base_unit_id' => UnitOfMeasure::first()->id,
        'vat_rate' => $vatRate,
        'is_batch_tracked' => true,
    ]);

    app(StockMovementService::class)->record(
        branchId: $branch->id,
        productId: $product->id,
        movementTypeCode: MovementType::PURCHASE,
        quantityChange: $qty,
        unitCost: 40,
    );

    StockBatch::create([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'internal_batch_number' => 'B-SYN-'.uniqid(),
        'received_quantity' => $qty,
        'available_quantity' => $qty,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'sale_price' => $price,
        'batch_cost' => 40,
        'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
    ]);

    return $product;
}

/** One cart line in the exact shape the terminal's cartPayload() sends. */
function spLine(Product $product, float $qty = 1, float $price = 100, array $overrides = []): array
{
    $lot = app(BatchService::class)->sellableFor($product->id, (int) app(CurrentContext::class)->branchId())->first();

    return array_merge([
        'product_id' => $product->id,
        'bundle_id' => null,
        'is_unlisted' => false,
        'unit_id' => null,
        'name' => $product->name,
        'quantity' => $qty,
        'price' => $price,
        'vat_rate' => (float) $product->vat_rate,
        'batch_id' => $lot?->id,
        'serial_ids' => [],
        'discount_type' => null,
        'discount_value' => 0,
    ], $overrides);
}

/** A checkout payload for the lines, paid in cash unless told otherwise. */
function spPayload(array $lines, float $cash, array $extra = []): array
{
    return array_merge([
        'items' => $lines,
        'payments' => [['method' => 'cash', 'amount' => $cash]],
        'employee_ids' => [spEmployeeId()],
    ], $extra);
}

function spEmployeeId(): string
{
    return Employee::firstOrCreate(
        ['employee_id' => 'TEST-EMP-001'],
        ['first_name' => 'Test', 'last_name' => 'Cashier'],
    )->employee_id;
}

/**
 * The body the terminal posts to the sale-sync endpoint for one instant sale.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function spEnvelope(PosSession $session, array $lines, float $total, array $overrides = []): array
{
    $body = array_merge([
        'sale_id' => spSaleId(),
        'reference' => 'T1'.now()->format('ym').str_pad((string) 1, 5, '0', STR_PAD_LEFT),
        'branch_id' => $session->branch_id,
        'till_id' => $session->till_id,
        'pos_session_id' => $session->id,
        'sold_at' => now()->toIso8601String(),
        'expected_total' => $total,
        'payload' => spPayload($lines, cash: $total),
        'snapshot' => ['lines' => []],
    ], $overrides);

    $body['payload']['employee_ids'] ??= [spEmployeeId()];

    return $body;
}

/** A manager who can work the Sale Sync Issues queue, with access to the branch. */
function spManager(Branch $branch, string ...$permissions): User
{
    $user = userWithPermissions(...($permissions ?: [
        'pos_sync_issues.access', 'pos_sync_issues.resolve', 'pos_sync_issues.void',
    ]));
    $user->warehouses()->attach($branch->id);

    return $user;
}

/**
 * Sends one instant sale to the sync endpoint as the signed-in cashier and
 * returns the stored row, in whatever state the server left it.
 *
 * @param  array<string, mixed>  $overrides
 */
function spSend(TestCase $test, PosSession $session, array $lines, float $total, array $overrides = []): QueuedSale
{
    $body = spEnvelope($session, $lines, $total, $overrides);

    $test->postJson(tenantUrl('pos/sales'), $body)->assertOk();

    return QueuedSale::where('uuid', strtoupper($body['sale_id']))->firstOrFail();
}

/** A fresh client-style sale id (a ULID, like the browser generates). */
function spSaleId(): string
{
    return strtolower((string) Str::ulid());
}

/** Mounts the POS page and returns the component, for calling its actions. */
function spPos(): Pos
{
    return Livewire::test(Pos::class)->instance();
}
