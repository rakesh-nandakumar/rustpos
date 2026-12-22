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

/** Crystal mens footwear products and opening stock. */
return new class extends Migration
{
    private const TENANT_ID = 15;

    private const TENANT_NAME = 'Crystal';

    private const TENANT_SLUG = 'crystal';

    private const SOURCE_FILE = 'crystal_mens_footwear_inventory_20261203.json';

    private const SOURCE_SHA256 = '76d54565d52b0075087381d8cab71e61fa942a62a5491d37581c10f1203b720d';

    private const REFERENCE = 'CRYSTAL-MENS-FOOTWEAR-OPENING';

    private const EXPECTED_SOURCE_ROWS = 55;

    private const EXPECTED_PRODUCTS = 129;

    private const EXPECTED_UNITS = 208;

    private const CHUNK_SIZE = 75;

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return;
        }
        if (strcasecmp(trim($tenant->name), self::TENANT_NAME) !== 0 || $tenant->slug !== self::TENANT_SLUG) {
            throw new RuntimeException('Tenant 15 is not Crystal; Crystal mens footwear inventory was not imported.');
        }

        $items = $this->items();
        app(CurrentContext::class)->runForTenant($tenant, function () use ($items): void {
            if ($this->alreadyReceived($items)) {
                return;
            }

            $department = Department::query()->whereRaw('LOWER(name) = ?', ['mens'])->first();
            if ($department === null || ! $department->is_active) {
                throw new RuntimeException('Crystal needs an active Mens department before importing mens footwear.');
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
                throw new RuntimeException('Crystal needs one active Main Branch to receive the mens footwear opening stock.');
            }

            $admin = User::query()
                ->where('status', User::STATUS_ACTIVE)
                ->whereHas('roles', fn ($query) => $query->where('is_full_admin', true)->where('is_active', true))
                ->orderBy('id')
                ->first();
            if ($admin === null) {
                throw new RuntimeException('Crystal needs an active full administrator to confirm the opening-stock GRNs.');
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

                    foreach (array_chunk($lines, self::CHUNK_SIZE) as $index => $chunk) {
                        $grn = app(GrnService::class)->create([
                            'branch_id' => $branch->id,
                            'reference' => self::REFERENCE.'-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                            'note' => 'Crystal mens footwear opening stock. No supplier payable was created.',
                        ], $chunk);
                        app(GrnService::class)->confirm($grn, $admin->id);
                    }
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
        $path = database_path('data/crystal/'.self::SOURCE_FILE);
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Crystal mens footwear source is missing or unreadable.');
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Crystal mens footwear source could not be read.');
        }
        $contents = str_replace("\r\n", "\n", $contents);
        if (! hash_equals(self::SOURCE_SHA256, hash('sha256', $contents))) {
            throw new RuntimeException('Crystal mens footwear source differs from the reviewed data.');
        }

        $source = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        $entries = is_array($source) ? ($source['inventory'] ?? null) : null;
        if (! is_array($entries) || ! array_is_list($entries) || count($entries) !== self::EXPECTED_SOURCE_ROWS) {
            throw new RuntimeException('Crystal mens footwear source must contain exactly '.self::EXPECTED_SOURCE_ROWS.' entries.');
        }

        $items = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)
                || ! is_string($entry['main_category'] ?? null) || trim($entry['main_category']) === ''
                || ! is_string($entry['subcategory'] ?? null) || trim($entry['subcategory']) === ''
                || ! is_string($entry['name_prefix'] ?? null) || trim($entry['name_prefix']) === ''
                || ! is_string($entry['article'] ?? null) || trim($entry['article']) === ''
                || ! is_numeric($entry['unit_cost'] ?? null) || $entry['unit_cost'] <= 0
                || ! is_numeric($entry['sale_price'] ?? null) || $entry['sale_price'] <= 0) {
                throw new RuntimeException('Crystal mens footwear source contains an invalid entry.');
            }

            $sizes = $entry['sizes'] ?? null;
            if (is_array($sizes) && $sizes !== []) {
                foreach ($sizes as $size => $quantity) {
                    if (! ctype_digit((string) $size) || ! is_int($quantity) || $quantity <= 0) {
                        throw new RuntimeException('Crystal mens footwear source contains an invalid size quantity.');
                    }
                    $items[] = $this->makeItem($entry, (int) $size, $quantity);
                }
            } elseif ($sizes === null && is_int($entry['quantity'] ?? null) && $entry['quantity'] > 0) {
                $items[] = $this->makeItem($entry, null, $entry['quantity']);
            } else {
                throw new RuntimeException('Crystal mens footwear source must specify either stocked sizes or a grouped quantity.');
            }
        }

        $names = array_column($items, 'name');
        $barcodes = array_column($items, 'barcode');
        if (count($items) !== self::EXPECTED_PRODUCTS
            || array_sum(array_column($items, 'quantity')) !== self::EXPECTED_UNITS
            || count(array_unique($names)) !== self::EXPECTED_PRODUCTS
            || count(array_unique($barcodes)) !== self::EXPECTED_PRODUCTS) {
            throw new RuntimeException('Crystal mens footwear source has duplicate identifiers or unexpected totals.');
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{main_category: string, subcategory: string, name: string, barcode: string, quantity: int, unit_cost: int, sale_price: int}
     */
    private function makeItem(array $entry, ?int $size, int $quantity): array
    {
        $article = trim($entry['article']);
        $name = trim($entry['name_prefix']).'-'.$article.($size === null ? '' : '-'.$size);
        $barcode = $article.($size === null ? '' : $size);

        if (strlen($name) > 200 || strlen($barcode) > 50) {
            throw new RuntimeException("Crystal mens footwear name or barcode is too long for article {$article}.");
        }

        return [
            'main_category' => strtoupper(trim($entry['main_category'])),
            'subcategory' => strtoupper(trim($entry['subcategory'])),
            'name' => $name,
            'barcode' => $barcode,
            'quantity' => $quantity,
            'unit_cost' => (int) $entry['unit_cost'],
            'sale_price' => (int) $entry['sale_price'],
        ];
    }

    private function resolveMainCategory(Department $department, string $name): MainCategory
    {
        $category = MainCategory::withTrashed()
            ->where('department_id', $department->id)
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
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

        if ($category->trashed()) {
            $hasSubcategories = SubCategory::withTrashed()->where('main_category_id', $category->id)->exists();
            $hasProducts = DB::table('products')
                ->where('tenant_id', app(CurrentContext::class)->tenantId())
                ->where('main_category_id', $category->id)
                ->exists();
            if (strtoupper($name) !== 'BOOTS' || $hasSubcategories || $hasProducts) {
                throw new RuntimeException("Crystal main category {$name} is deleted and cannot be safely restored.");
            }

            $category->restore();
        }

        if (! $category->is_active || $category->is_system) {
            throw new RuntimeException("Crystal main category {$name} is deleted, inactive, or reserved for system use.");
        }

        return $category;
    }

    private function resolveSubCategory(Department $department, MainCategory $main, string $name): SubCategory
    {
        $category = SubCategory::withTrashed()
            ->where('main_category_id', $main->id)
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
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

    /**
     * @param  list<array{main_category: string, subcategory: string, name: string, barcode: string, quantity: int, unit_cost: int, sale_price: int}>  $items
     */
    private function alreadyReceived(array $items): bool
    {
        $expectedReferences = [];
        for ($index = 1; $index <= (int) ceil(self::EXPECTED_PRODUCTS / self::CHUNK_SIZE); $index++) {
            $expectedReferences[] = self::REFERENCE.'-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT);
        }
        $grns = Grn::query()->whereIn('reference', $expectedReferences)->orderBy('reference')->get();
        if ($grns->isEmpty()) {
            return false;
        }

        if ($grns->count() !== count($expectedReferences)
            || $grns->pluck('reference')->all() !== $expectedReferences
            || $grns->contains(fn (Grn $grn): bool => $grn->grn_status_id !== GrnStatus::CONFIRMED)) {
            throw new RuntimeException('A partial Crystal mens footwear GRN exists; review it before retrying.');
        }

        $actual = DB::table('grn_items as gi')
            ->join('products as p', 'p.id', '=', 'gi.product_id')
            ->where('gi.tenant_id', self::TENANT_ID)
            ->whereIn('gi.grn_id', $grns->pluck('id'))
            ->orderBy('p.barcode')
            ->get(['p.barcode', 'gi.quantity', 'gi.unit_cost', 'gi.sale_price'])
            ->map(static fn (object $line): array => [
                'barcode' => $line->barcode,
                'quantity' => (int) $line->quantity,
                'unit_cost' => (float) $line->unit_cost,
                'sale_price' => (float) $line->sale_price,
            ])
            ->all();
        $expected = collect($items)
            ->sortBy('barcode')
            ->map(static fn (array $item): array => [
                'barcode' => $item['barcode'],
                'quantity' => $item['quantity'],
                'unit_cost' => (float) $item['unit_cost'],
                'sale_price' => (float) $item['sale_price'],
            ])
            ->values()
            ->all();

        if ($actual !== $expected) {
            throw new RuntimeException('Existing Crystal mens footwear GRNs do not match the reviewed inventory source.');
        }

        return true;
    }

    public function down(): void
    {
        if (DB::table('grns')->where('tenant_id', self::TENANT_ID)->where('reference', 'like', self::REFERENCE.'-%')->exists()) {
            throw new RuntimeException('Crystal mens footwear inventory cannot be rolled back automatically after posting.');
        }
    }
};
