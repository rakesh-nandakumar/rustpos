<?php

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductAttribute;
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

/** Crystal ladies DE LEATHERA products with opening stock. */
return new class extends Migration
{
    private const TENANT_ID = 15;

    private const TENANT_NAME = 'Crystal';

    private const TENANT_SLUG = 'crystal';

    private const SOURCE_FILE = 'crystal_ladies_de_leathera_inventory_20261203.json';

    private const SOURCE_SHA256 = '179e82c1709345b15705168d0f55474c0edc100cb7a14932933b9ccf98f8a312';

    private const REFERENCE = 'CRYSTAL-LADIES-DE-LEATHERA-OPENING';

    private const EXPECTED_SOURCE_ROWS = 168;

    private const EXPECTED_PRODUCTS = 168;

    private const EXPECTED_UNITS = 211;

    private const CHUNK_SIZE = 75;

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return;
        }
        if (strcasecmp(trim($tenant->name), self::TENANT_NAME) !== 0 || $tenant->slug !== self::TENANT_SLUG) {
            throw new RuntimeException('Tenant 15 is not Crystal; Crystal ladies DE LEATHERA inventory was not imported.');
        }

        $items = $this->items();
        app(CurrentContext::class)->runForTenant($tenant, function () use ($items): void {
            if ($this->alreadyReceived($items)) {
                return;
            }

            $department = Department::query()->whereRaw('LOWER(name) = ?', ['ladies'])->first();
            if ($department === null || ! $department->is_active) {
                throw new RuntimeException('Crystal needs an active Ladies department before importing DE LEATHERA products.');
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
                throw new RuntimeException('Crystal needs one active Main Branch to receive the DE LEATHERA opening stock.');
            }

            $admin = User::query()
                ->where('status', User::STATUS_ACTIVE)
                ->whereHas('roles', fn ($query) => $query->where('is_full_admin', true)->where('is_active', true))
                ->orderBy('id')
                ->first();
            if ($admin === null) {
                throw new RuntimeException('Crystal needs an active full administrator to confirm the DE LEATHERA opening-stock GRNs.');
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
                    $attributes = [];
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

                        foreach ($item['attributes'] as $index => $attribute) {
                            $attributes[] = [
                                'product_id' => $product->id,
                                'key' => $attribute['key'],
                                'value' => $attribute['value'],
                                'sort_order' => $index,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ];
                        }

                        $lines[] = [
                            'product_id' => $product->id,
                            'unit_id' => $unit->id,
                            'quantity' => $item['quantity'],
                            'unit_cost' => $item['unit_cost'],
                            'sale_price' => $item['sale_price'],
                            'min_sale_price' => null,
                        ];
                    }

                    foreach (array_chunk($attributes, 100) as $chunk) {
                        ProductAttribute::query()->insert($chunk);
                    }

                    foreach (array_chunk($lines, self::CHUNK_SIZE) as $index => $chunk) {
                        $grn = app(GrnService::class)->create([
                            'branch_id' => $branch->id,
                            'reference' => self::REFERENCE.'-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                            'note' => 'Crystal ladies DE LEATHERA opening stock. No supplier payable was created.',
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
     * @return list<array{main_category: string, subcategory: string, name: string, barcode: string, quantity: int, unit_cost: int, sale_price: int, attributes: list<array{key: string, value: string}>}>
     */
    private function items(): array
    {
        $path = database_path('data/crystal/'.self::SOURCE_FILE);
        if (! is_file($path) || ! is_readable($path) || hash_file('sha256', $path) !== self::SOURCE_SHA256) {
            throw new RuntimeException('Crystal ladies DE LEATHERA source is missing, unreadable, or differs from the reviewed data.');
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Crystal ladies DE LEATHERA source could not be read.');
        }
        $entries = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($entries) || ! array_is_list($entries) || count($entries) !== self::EXPECTED_SOURCE_ROWS) {
            throw new RuntimeException('Crystal ladies DE LEATHERA source must contain exactly '.self::EXPECTED_SOURCE_ROWS.' entries.');
        }

        $items = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)
                || ! is_string($entry['department'] ?? null) || strcasecmp(trim($entry['department']), 'LADIES') !== 0
                || ! is_string($entry['main_category'] ?? null) || trim($entry['main_category']) === ''
                || ! is_string($entry['sub_category'] ?? null) || trim($entry['sub_category']) === ''
                || ! is_string($entry['item_name'] ?? null) || trim($entry['item_name']) === ''
                || ! is_string($entry['barcode'] ?? null) || trim($entry['barcode']) === ''
                || ! is_string($entry['colour'] ?? null) || trim($entry['colour']) === ''
                || ! is_numeric($entry['qty'] ?? null) || (int) $entry['qty'] <= 0
                || ! is_numeric($entry['cost_price'] ?? null) || $entry['cost_price'] <= 0
                || ! is_numeric($entry['selling_price'] ?? null) || $entry['selling_price'] <= 0) {
                throw new RuntimeException('Crystal ladies DE LEATHERA source contains an invalid entry.');
            }

            $items[] = $this->makeItem($entry);
        }

        $names = array_column($items, 'name');
        $barcodes = array_column($items, 'barcode');
        if (count($items) !== self::EXPECTED_PRODUCTS
            || array_sum(array_column($items, 'quantity')) !== self::EXPECTED_UNITS
            || count(array_unique($names)) !== self::EXPECTED_PRODUCTS
            || count(array_unique($barcodes)) !== self::EXPECTED_PRODUCTS) {
            throw new RuntimeException('Crystal ladies DE LEATHERA source has duplicate identifiers or unexpected totals.');
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{main_category: string, subcategory: string, name: string, barcode: string, quantity: int, unit_cost: int, sale_price: int, attributes: list<array{key: string, value: string}>}
     */
    private function makeItem(array $entry): array
    {
        $colour = trim($entry['colour']);
        $colourCode = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $colour));
        $name = trim($entry['item_name']).' - '.$colour;
        $barcode = trim($entry['barcode']).'-'.$colourCode;

        if ($colourCode === '' || strlen($name) > 200 || strlen($barcode) > 50) {
            throw new RuntimeException("Crystal ladies DE LEATHERA name or barcode is invalid for {$entry['barcode']}.");
        }

        $attributes = [['key' => 'Color', 'value' => $colour]];
        $heel = trim((string) ($entry['heel'] ?? ''));
        if ($heel !== '') {
            $attributes[] = ['key' => 'Heel', 'value' => $heel];
        }

        return [
            'main_category' => strtoupper(trim($entry['main_category'])),
            'subcategory' => strtoupper(trim($entry['sub_category'])),
            'name' => $name,
            'barcode' => $barcode,
            'quantity' => (int) $entry['qty'],
            'unit_cost' => (int) $entry['cost_price'],
            'sale_price' => (int) $entry['selling_price'],
            'attributes' => $attributes,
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

        if ($category->trashed() || ! $category->is_active || $category->is_system) {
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
     * @param  list<array{main_category: string, subcategory: string, name: string, barcode: string, quantity: int, unit_cost: int, sale_price: int, attributes: list<array{key: string, value: string}>}>  $items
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
            throw new RuntimeException('A partial Crystal ladies DE LEATHERA GRN exists; review it before retrying.');
        }

        $grnIds = $grns->pluck('id');
        $actual = DB::table('grn_items as gi')
            ->join('products as p', 'p.id', '=', 'gi.product_id')
            ->where('gi.tenant_id', self::TENANT_ID)
            ->whereIn('gi.grn_id', $grnIds)
            ->orderBy('p.barcode')
            ->get(['p.name', 'p.barcode', 'gi.quantity', 'gi.unit_cost', 'gi.sale_price'])
            ->map(static fn (object $line): array => [
                'name' => $line->name,
                'barcode' => $line->barcode,
                'quantity' => (int) $line->quantity,
                'unit_cost' => (float) $line->unit_cost,
                'sale_price' => (float) $line->sale_price,
            ])
            ->all();
        $expected = collect($items)
            ->sortBy('barcode')
            ->map(static fn (array $item): array => [
                'name' => $item['name'],
                'barcode' => $item['barcode'],
                'quantity' => $item['quantity'],
                'unit_cost' => (float) $item['unit_cost'],
                'sale_price' => (float) $item['sale_price'],
            ])
            ->values()
            ->all();

        if ($actual !== $expected) {
            throw new RuntimeException('Existing Crystal ladies DE LEATHERA GRNs do not match the reviewed inventory source.');
        }

        $actualAttributes = DB::table('product_attributes as pa')
            ->join('products as p', 'p.id', '=', 'pa.product_id')
            ->whereIn('p.barcode', array_column($items, 'barcode'))
            ->whereIn('pa.key', ['Color', 'Heel'])
            ->orderBy('p.barcode')
            ->orderBy('pa.key')
            ->get(['p.barcode', 'pa.key', 'pa.value'])
            ->map(static fn (object $attribute): array => [
                'barcode' => $attribute->barcode,
                'key' => $attribute->key,
                'value' => $attribute->value,
            ])
            ->all();
        $expectedAttributes = collect($items)
            ->flatMap(fn (array $item): array => array_map(
                fn (array $attribute): array => ['barcode' => $item['barcode']] + $attribute,
                $item['attributes'],
            ))
            ->sortBy(fn (array $attribute): string => $attribute['barcode'].'>'.$attribute['key'])
            ->values()
            ->all();

        if ($actualAttributes !== $expectedAttributes) {
            throw new RuntimeException('Existing Crystal ladies DE LEATHERA product attributes do not match the reviewed inventory source.');
        }

        return true;
    }

    public function down(): void
    {
        if (DB::table('grns')->where('tenant_id', self::TENANT_ID)->where('reference', 'like', self::REFERENCE.'-%')->exists()) {
            throw new RuntimeException('Crystal ladies DE LEATHERA inventory cannot be rolled back automatically after posting.');
        }
    }
};
