<?php

use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Central\Tenant;
use App\Models\Inventory\Grn;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Scopes\AccessibleBranchScope;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use App\Services\GrnService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Diamond V Auto Lanka (PVT) LTD (tenant 16): the stock on hand in their old
 * system (the leolanka database, exported 2026-12-17), received into the Main
 * Branch only, as one confirmed GRN. No other branch is touched.
 *
 * The products are already here (2026_12_06_100000), matched by SKU; none is
 * created. Only products with stock are received, at the old system's current
 * selling price. The old system only ever held a copy of the selling price as
 * its cost, so each product's purchase cost comes from the cost sheet the
 * business supplied afterwards (cost.xlsx, kept as leo_lanka_costs_20261217.json).
 * Stocked products the sheet does not list are received at a cost of zero, as on
 * the last Diamond import (2026_12_10_000001). There is no supplier, so nothing
 * becomes payable.
 */
return new class extends Migration
{
    private const TENANT_ID = 16;

    private const TENANT_NAME = 'Diamond V Auto Lanka (PVT) LTD';

    private const TENANT_SLUG = 'diamond';

    private const BRANCH = 'main branch';

    private const REFERENCE = 'LEOLANKA-STOCK-20261217';

    /** The cost of a stocked product the cost sheet does not list. */
    private const UNCOSTED = 0.0;

    private const SOURCE = 'data/diamond/leo_lanka_stock_20261217.json';

    private const SOURCE_SHA256 = '9f532c7df5e653dae8fd84956712f4dc5998a2bfe6f0cefb02d03d37d0fd03d4';

    private const EXPECTED_LINES = 218;

    private const EXPECTED_UNITS = 10544;

    private const EXPECTED_VALUE_CENTS = 1500730500;

    private const COSTS = 'data/diamond/leo_lanka_costs_20261217.json';

    private const COSTS_SHA256 = '52fc80e4b610ef773935d1ae0d8736ad92274c24bfe134bef2b79cbc9d4adb4c';

    private const EXPECTED_COST_ROWS = 245;

    private const EXPECTED_COSTED_LINES = 206;

    /** The stocked units of the costed lines, at their cost. */
    private const EXPECTED_COST_VALUE_CENTS = 1148404800;

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return;
        }

        if (self::comparable((string) $tenant->name) !== self::comparable(self::TENANT_NAME)
            && strtolower(trim((string) $tenant->slug)) !== self::TENANT_SLUG) {
            throw new RuntimeException('Tenant 16 is "'.$tenant->name.'", not '.self::TENANT_NAME.'; the stock was not imported.');
        }

        $items = $this->items();
        app(CurrentContext::class)->runForTenant($tenant, fn () => DB::transaction(fn () => $this->import($items)));
    }

    public function down(): void
    {
        throw new RuntimeException('Posted Diamond Main Branch stock cannot be rolled back automatically.');
    }

    /** @param list<array{sku: string, name: string, quantity: int, sale_price: string, cost: ?string}> $items */
    private function import(array $items): void
    {
        DB::table('tenants')->where('id', self::TENANT_ID)->lockForUpdate()->first();

        if (Grn::query()->withoutGlobalScope(BranchScope::class)->where('reference', self::REFERENCE)->exists()) {
            return;
        }

        $branches = Branch::query()->withoutGlobalScope(AccessibleBranchScope::class)
            ->whereRaw('LOWER(TRIM(name)) = ?', [self::BRANCH])->get();
        if ($branches->count() !== 1 || ! $branches->first()->is_active) {
            throw new RuntimeException('Tenant 16 must have exactly one active Main Branch.');
        }
        $branchId = (int) $branches->first()->id;

        // With purchase costs switched off a GRN drops every cost it is given:
        // the stock would arrive looking costed and not be.
        if (! app(CostTracking::class)->enabled()) {
            throw new RuntimeException('Tenant 16 has purchase cost tracking switched off, so the costs would be discarded; the stock was not imported.');
        }

        if (Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE) === null
            || MovementType::idOf(MovementType::PURCHASE) === null) {
            throw new RuntimeException('Tenant 16 requires an active batch status and purchase movement type.');
        }

        $admin = User::query()->where('status', User::STATUS_ACTIVE)
            ->whereHas('roles', fn ($query) => $query->where('is_full_admin', true)->where('is_active', true))
            ->orderBy('id')->first();
        if ($admin === null) {
            throw new RuntimeException('Tenant 16 requires an active full administrator to confirm the GRN.');
        }

        $skus = array_column($items, 'sku');
        $products = Product::query()->whereIn('sku', $skus)->get()->keyBy('sku');
        $missing = array_values(array_diff($skus, $products->keys()->all()));
        if ($missing !== []) {
            throw new RuntimeException('These products are not on tenant 16 and are never created by this migration: '.implode(', ', $missing));
        }

        // The file is the whole of the Main Branch's stock. Adding it on top
        // of stock someone has already entered would count it twice.
        $stocked = DB::table('branch_stock as s')->join('products as p', 'p.id', '=', 's.product_id')
            ->where('s.tenant_id', self::TENANT_ID)->where('s.branch_id', $branchId)
            ->whereIn('s.product_id', $products->pluck('id'))->where('s.quantity', '<>', 0)
            ->orderBy('p.sku')->pluck('p.sku')->all();
        if ($stocked !== []) {
            throw new RuntimeException('The Main Branch already holds stock of '.count($stocked).' of these products, so nothing was added: '.implode(', ', $stocked));
        }

        $lines = [];
        foreach ($items as $item) {
            /** @var Product $product */
            $product = $products->get($item['sku']);
            if ($product->is_serial_tracked || $product->is_expiry_tracked) {
                throw new RuntimeException("Product {$item['sku']} requires serial numbers or expiry dates.");
            }

            $lines[] = [
                'product_id' => $product->id,
                'unit_id' => $product->base_unit_id,
                'quantity' => $item['quantity'],
                'unit_cost' => $item['cost'] === null ? self::UNCOSTED : (float) $item['cost'],
                'batch_cost' => null,
                'sale_price' => (float) $item['sale_price'],
                'free_quantity' => 0,
                'discounts' => [],
            ];
        }

        $this->actingAs($admin, fn () => app(CurrentContext::class)->runForBranch($branchId, function () use ($branchId, $admin, $lines): void {
            $grn = app(GrnService::class)->create([
                'branch_id' => $branchId,
                'reference' => self::REFERENCE,
                'grn_date' => '2026-12-17',
                'note' => 'Stock on hand and selling prices from the old system on 2026-12-17. Purchase costs are from the cost sheet; products it does not list are recorded at zero.',
            ], $lines);
            app(GrnService::class)->confirm($grn, (int) $admin->id);
        }));
    }

    /**
     * Post as a user of the workspace. From /migrate/tenant the default guard
     * is the landlord's, whose ids must never be written as a tenant's user.
     */
    private function actingAs(User $user, Closure $callback): void
    {
        $guard = Auth::getDefaultDriver();
        $previous = Auth::guard('web')->user();
        Auth::shouldUse('web');
        Auth::guard('web')->setUser($user);

        try {
            $callback();
        } finally {
            $previous === null ? Auth::guard('web')->forgetUser() : Auth::guard('web')->setUser($previous);
            Auth::shouldUse($guard);
        }
    }

    /** @return list<array{sku: string, name: string, quantity: int, sale_price: string, cost: ?string}> */
    private function items(): array
    {
        $path = database_path(self::SOURCE);
        if (! is_readable($path) || hash_file('sha256', $path) !== self::SOURCE_SHA256) {
            throw new RuntimeException('The old system\'s stock file is missing or differs from the reviewed data.');
        }

        $items = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $units = $cents = 0;
        foreach ($items as $item) {
            $units += $item['quantity'];
            $cents += $item['quantity'] * (int) str_replace('.', '', $item['sale_price']);
        }
        if (count($items) !== self::EXPECTED_LINES || count(array_unique(array_column($items, 'sku'))) !== self::EXPECTED_LINES
            || $units !== self::EXPECTED_UNITS || $cents !== self::EXPECTED_VALUE_CENTS) {
            throw new RuntimeException('The old system\'s stock file does not match its reviewed totals.');
        }

        $costs = $this->costs();
        $costedLines = $costedCents = 0;
        foreach ($items as $index => $item) {
            $cost = $costs[$item['sku']] ?? null;
            $items[$index]['cost'] = $cost;
            if ($cost !== null) {
                $costedLines++;
                $costedCents += $item['quantity'] * (int) str_replace('.', '', $cost);
            }
        }
        if ($costedLines !== self::EXPECTED_COSTED_LINES || $costedCents !== self::EXPECTED_COST_VALUE_CENTS) {
            throw new RuntimeException('The cost sheet does not match the stock file\'s reviewed totals.');
        }

        return $items;
    }

    /**
     * The purchase cost of each product on the business's cost sheet, per unit
     * and with two decimals, by SKU. The sheet also lists products with no stock;
     * those are not received, so their costs are not used here.
     *
     * @return array<string, string>
     */
    private function costs(): array
    {
        $path = database_path(self::COSTS);
        if (! is_readable($path) || hash_file('sha256', $path) !== self::COSTS_SHA256) {
            throw new RuntimeException('The cost sheet is missing or differs from the reviewed data.');
        }

        $rows = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $costs = [];
        foreach ($rows as $row) {
            if (! preg_match('/^[1-9]\d*\.\d{2}$/', (string) $row['cost'])) {
                throw new RuntimeException("The cost sheet gives {$row['sku']} a cost that is not a positive amount: {$row['cost']}.");
            }
            $costs[$row['sku']] = $row['cost'];
        }
        if (count($rows) !== self::EXPECTED_COST_ROWS || count($costs) !== self::EXPECTED_COST_ROWS) {
            throw new RuntimeException('The cost sheet does not match its reviewed row count.');
        }

        return $costs;
    }

    private static function comparable(string $name): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower($name)) ?? '';
    }
};
