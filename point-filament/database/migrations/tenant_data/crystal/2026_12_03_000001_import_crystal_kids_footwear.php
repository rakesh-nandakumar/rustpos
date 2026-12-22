<?php

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Department;
use App\Models\Inventory\Grn;
use App\Models\Lookups\GrnStatus;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Scopes\AccessibleBranchScope;
use App\Models\User;
use App\Services\CategorySkuService;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Support\SortCodeGenerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Crystal kids footwear products and opening stock. */
return new class extends Migration
{
    private const TENANT_ID = 15;

    private const TENANT_NAME = 'Crystal';

    private const TENANT_SLUG = 'crystal';

    private const REFERENCE = 'CRYSTAL-KIDS-FOOTWEAR-OPENING-01';

    private const EXPECTED_PRODUCTS = 32;

    private const EXPECTED_UNITS = 47;

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return;
        }
        if (strcasecmp(trim($tenant->name), self::TENANT_NAME) !== 0 || $tenant->slug !== self::TENANT_SLUG) {
            throw new RuntimeException('Tenant 15 is not Crystal; Crystal kids footwear inventory was not imported.');
        }

        $items = $this->items();
        app(CurrentContext::class)->runForTenant($tenant, function () use ($items): void {
            if ($this->alreadyReceived()) {
                return;
            }

            $department = Department::query()->where('name', 'KIDS')->first();
            if ($department === null || ! $department->is_active) {
                throw new RuntimeException('Crystal needs an active KIDS department before importing kids footwear.');
            }

            $branches = Branch::query()
                ->withoutGlobalScope(AccessibleBranchScope::class)
                ->where('is_active', true)
                ->orderBy('id')
                ->get();
            $mainBranches = $branches->filter(fn (Branch $branch): bool => strcasecmp(trim($branch->name), 'Main Branch') === 0);
            if ($mainBranches->count() > 1) {
                throw new RuntimeException('Crystal has multiple active Main Branches; the opening-stock destination is ambiguous.');
            }
            $branch = $mainBranches->first() ?? ($branches->count() === 1 ? $branches->first() : null);
            if ($branch === null) {
                throw new RuntimeException('Crystal needs one active Main Branch to receive the kids footwear opening stock.');
            }

            $admin = User::query()
                ->where('status', User::STATUS_ACTIVE)
                ->whereHas('roles', fn ($query) => $query->where('is_full_admin', true)->where('is_active', true))
                ->orderBy('id')
                ->first();
            if ($admin === null) {
                throw new RuntimeException('Crystal needs an active full administrator to confirm the opening-stock GRN.');
            }

            $unit = UnitOfMeasure::findByCode(UnitOfMeasure::EACH);
            if ($unit === null || Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE) === null) {
                throw new RuntimeException('Crystal is missing the EACH unit or active stock-batch status.');
            }

            $previousUser = Auth::guard('web')->user();
            Auth::guard('web')->login($admin);
            try {
                DB::transaction(function () use ($department, $items, $branch, $admin, $unit): void {
                    $categories = [];
                    $lines = [];
                    $skuService = app(CategorySkuService::class);

                    foreach ($items as $item) {
                        $categoryKey = $item['main_category'].'>'.$item['subcategory'];
                        if (! isset($categories[$categoryKey])) {
                            $main = $this->resolveMainCategory($department, $item['main_category']);
                            $sub = $this->resolveSubCategory($department, $main, $item['subcategory']);
                            $categories[$categoryKey] = [$main, $sub];
                        }
                        [$main, $sub] = $categories[$categoryKey];

                        $existing = Product::query()->withTrashed()
                            ->where(function ($query) use ($item): void {
                                $query->where('barcode', $item['barcode'])
                                    ->orWhere('name', $item['name']);
                            })
                            ->first();
                        if ($existing !== null) {
                            throw new RuntimeException("Crystal already has a product matching {$item['name']} or barcode {$item['barcode']}.");
                        }

                        $product = Product::query()->create([
                            'name' => $item['name'],
                            'sku' => $skuService->next($sub->loadMissing('mainCategory'), $main),
                            'barcode' => $item['barcode'],
                            'department_id' => $department->id,
                            'main_category_id' => $main->id,
                            'sub_category_id' => $sub->id,
                            'base_unit_id' => $unit->id,
                            'is_active' => true,
                            'vat_rate' => 0,
                        ] + $unit->trackingDefaults());

                        $lines[] = [
                            'product_id' => $product->id,
                            'unit_id' => $unit->id,
                            'quantity' => $item['quantity'],
                            'unit_cost' => $item['unit_cost'],
                            'sale_price' => $item['sale_price'],
                            'min_sale_price' => null,
                        ];
                    }

                    $grn = app(GrnService::class)->create([
                        'branch_id' => $branch->id,
                        'reference' => self::REFERENCE,
                        'note' => 'Crystal kids footwear opening stock. No supplier payable was created.',
                    ], $lines);
                    app(GrnService::class)->confirm($grn, $admin->id);
                });
            } finally {
                $previousUser === null ? Auth::guard('web')->logout() : Auth::guard('web')->login($previousUser);
            }
        });
    }

    /**
     * @return list<array{main_category: string, subcategory: string, name: string, barcode: string, quantity: int, unit_cost: int, sale_price: int}>
     */
    private function items(): array
    {
        $items = [
            ['BOYS', 'LOAFERS', 'INDIANLF-LBOYBL', 'LBOYBL', 3, 1750, 3990],
            ['BOYS', 'LOAFERS', 'INDIANLF-LBOYBR', 'LBOYBR', 5, 1750, 3990],
            ['BOYS', 'LOAFERS', 'INDIANLF-LBOYTN', 'LBOYTN', 2, 1750, 3990],
            ['BABY', 'LOAFERS', 'INDIANLF-LBBYBL', 'LBBYBL', 9, 1700, 2990],
        ];

        foreach ([
            ['BOYS', 'BOOTS', 'BOOT(3-10)-BLB310', 'BLB310', [3, 4, 5, 7, 8, 9, 10], 2000, 3990],
            ['BOYS', 'PUMPS', 'PUMPS(3-10)-CBP310', 'CBP310', [3, 4, 6, 7, 9, 10], 1900, 3990],
            ['BOYS', 'BOOTS', 'BOOTBLACK(30-39)-BTBL339', 'BTBL339', [31, 32, 33, 34, 35], 2250, 3990],
            ['BOYS', 'BOOTS', 'BOOTTAN(30-39)-BTTN339', 'BTTN339', [31, 33, 34, 36, 39], 2250, 3990],
            ['BOYS', 'BOOTS', 'BOOTBROWN(30-39)-BTBR339', 'BTBR339', [31, 32, 33, 34, 35], 2250, 3990],
        ] as [$main, $sub, $namePrefix, $article, $sizes, $unitCost, $salePrice]) {
            foreach ($sizes as $size) {
                $items[] = [
                    $main,
                    $sub,
                    $namePrefix.'-'.$size,
                    $article.$size,
                    1,
                    $unitCost,
                    $salePrice,
                ];
            }
        }

        $items = array_map(static fn (array $item): array => [
            'main_category' => $item[0],
            'subcategory' => $item[1],
            'name' => $item[2],
            'barcode' => $item[3],
            'quantity' => $item[4],
            'unit_cost' => $item[5],
            'sale_price' => $item[6],
        ], $items);

        $names = array_column($items, 'name');
        $barcodes = array_column($items, 'barcode');
        if (count($items) !== self::EXPECTED_PRODUCTS
            || array_sum(array_column($items, 'quantity')) !== self::EXPECTED_UNITS
            || count(array_unique($names)) !== self::EXPECTED_PRODUCTS
            || count(array_unique($barcodes)) !== self::EXPECTED_PRODUCTS) {
            throw new RuntimeException('Crystal kids footwear inventory has duplicate identifiers or unexpected totals.');
        }

        return $items;
    }

    private function resolveMainCategory(Department $department, string $name): MainCategory
    {
        $category = MainCategory::withTrashed()
            ->where('department_id', $department->id)
            ->where('name', $name)
            ->first();

        if ($category === null) {
            return MainCategory::query()->create([
                'department_id' => $department->id,
                'name' => $name,
                'sort_code' => SortCodeGenerator::generate(MainCategory::class, $name, 'CAT'),
                'is_active' => true,
                'is_system' => false,
            ]);
        }

        if ($category->trashed() || ! $category->is_active || $category->is_system) {
            throw new RuntimeException("Crystal main category {$name} is deleted, inactive, or reserved for system use.");
        }

        return $category;
    }

    private function resolveSubCategory(Department $department, MainCategory $main, string $name): SubCategory
    {
        $category = SubCategory::withTrashed()
            ->where('main_category_id', $main->id)
            ->where('name', $name)
            ->first();

        if ($category === null) {
            return SubCategory::query()->create([
                'department_id' => $department->id,
                'main_category_id' => $main->id,
                'name' => $name,
                'sort_code' => SortCodeGenerator::generate(SubCategory::class, $name, 'SUB'),
                'is_active' => true,
            ]);
        }

        if ($category->trashed() || ! $category->is_active
            || ($category->department_id !== null && (int) $category->department_id !== (int) $department->id)) {
            throw new RuntimeException("Crystal subcategory {$name} is deleted, inactive, or assigned to another department.");
        }

        return $category;
    }

    private function alreadyReceived(): bool
    {
        $grn = Grn::query()->where('reference', self::REFERENCE)->first();
        if ($grn === null) {
            return false;
        }

        $actual = DB::table('grn_items as gi')
            ->join('products as p', 'p.id', '=', 'gi.product_id')
            ->where('gi.tenant_id', self::TENANT_ID)
            ->where('gi.grn_id', $grn->id)
            ->orderBy('p.barcode')
            ->get(['p.barcode', 'gi.quantity', 'gi.unit_cost', 'gi.sale_price'])
            ->map(static fn (object $line): array => [
                'barcode' => $line->barcode,
                'quantity' => (int) $line->quantity,
                'unit_cost' => (float) $line->unit_cost,
                'sale_price' => (float) $line->sale_price,
            ])
            ->all();
        $expected = collect($this->items())
            ->sortBy('barcode')
            ->map(static fn (array $item): array => [
                'barcode' => $item['barcode'],
                'quantity' => $item['quantity'],
                'unit_cost' => (float) $item['unit_cost'],
                'sale_price' => (float) $item['sale_price'],
            ])
            ->values()
            ->all();

        if ($grn->grn_status_id !== GrnStatus::CONFIRMED || $actual !== $expected) {
            throw new RuntimeException('A partial Crystal kids footwear GRN exists; review it before retrying.');
        }

        return true;
    }

    public function down(): void
    {
        if (DB::table('grns')->where('tenant_id', self::TENANT_ID)->where('reference', self::REFERENCE)->exists()) {
            throw new RuntimeException('Crystal kids footwear inventory cannot be rolled back automatically after posting.');
        }
    }
};
