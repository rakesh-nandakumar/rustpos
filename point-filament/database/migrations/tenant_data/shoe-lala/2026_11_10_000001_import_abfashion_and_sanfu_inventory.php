<?php

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Inventory\Grn;
use App\Models\Lookups\GrnStatus;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Support\SortCodeGenerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Abfashion court shoes and Sanfu leather inventories, received into opening stock. */
return new class extends Migration
{
    private const TENANT_ID = 10;

    private const CHUNK_SIZE = 75;

    /** Source name, rows, units, GRN reference prefix. */
    private const SOURCES = [
        ['abfashion_ladies_court_shoes_inventory.json', 18, 24, 'ABFASHION-COURT-T10-OPENING'],
        ['sanfu_gents_leather_inventory 2.json', 36, 36, 'SANFU-GENTS-LEATHER-T10-OPENING'],
        ['sanfu_ladies_leather_inventory 2.json', 10, 12, 'SANFU-LADIES-LEATHER-T10-OPENING'],
    ];

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return; // This client-specific import must not block other installations.
        }
        if (strcasecmp(trim($tenant->name), 'SHOE LALA') !== 0) {
            throw new RuntimeException('Tenant 10 is not SHOE LALA; opening inventory was not imported.');
        }

        // Verify the source and its identifiers before making any write.
        $datasets = [];
        $allSkus = [];
        $allBarcodes = [];
        foreach (self::SOURCES as $source) {
            $items = $this->sourceItems($source);
            foreach ($items as $item) {
                $sku = $this->skuFor($item['item_name']);
                $barcode = $item['barcode'];
                if (isset($allSkus[$sku]) || isset($allBarcodes[$barcode])) {
                    throw new RuntimeException("Duplicate SKU or barcode in the supplied inventory: {$sku} / {$barcode}.");
                }
                $allSkus[$sku] = true;
                $allBarcodes[$barcode] = true;
            }
            $datasets[] = ['source' => $source, 'items' => $items];
        }

        app(CurrentContext::class)->runForTenant($tenant, function () use ($datasets): void {
            $branches = Branch::query()->where('is_active', true)->get();
            if ($branches->count() !== 1) {
                throw new RuntimeException('SHOE LALA must have exactly one active branch before importing opening stock.');
            }
            $branch = $branches->first();

            $admin = User::query()
                ->where('status', User::STATUS_ACTIVE)
                ->whereHas('roles', fn ($query) => $query->where('is_full_admin', true)->where('is_active', true))
                ->orderBy('id')
                ->first();
            if ($admin === null) {
                throw new RuntimeException('SHOE LALA needs an active full administrator to confirm the opening-stock GRNs.');
            }

            $unit = UnitOfMeasure::findByCode(UnitOfMeasure::EACH);
            if ($unit === null || Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE) === null) {
                throw new RuntimeException('SHOE LALA is missing the EACH unit or active stock-batch status.');
            }

            $previousUser = Auth::guard('web')->user();
            Auth::guard('web')->login($admin);
            try {
                DB::transaction(function () use ($datasets, $branch, $admin, $unit): void {
                    $categories = [];
                    $grns = app(GrnService::class);

                    foreach ($datasets as ['source' => $source, 'items' => $items]) {
                        [$file, $rowCount, $unitCount, $reference] = $source;
                        if ($this->alreadyReceived($reference, $rowCount, $unitCount)) {
                            continue;
                        }

                        $lines = [];
                        foreach ($items as $item) {
                            $mainName = $item['main_category'];
                            $subName = $item['subcategory'];
                            $categoryKey = $mainName.'>'.$subName;
                            if (! isset($categories[$categoryKey])) {
                                $main = MainCategory::query()->firstOrCreate(
                                    ['name' => $mainName],
                                    ['sort_code' => SortCodeGenerator::generate(MainCategory::class, $mainName, 'CAT'), 'is_active' => true, 'is_system' => false],
                                );
                                if (! $main->is_active || $main->is_system) {
                                    throw new RuntimeException("Category {$mainName} is inactive or reserved for system use.");
                                }
                                $categories[$categoryKey] = SubCategory::query()->firstOrCreate(
                                    ['main_category_id' => $main->id, 'name' => $subName],
                                    ['sort_code' => SortCodeGenerator::generate(SubCategory::class, $subName, 'SUB'), 'is_active' => true],
                                );
                                if (! $categories[$categoryKey]->is_active) {
                                    throw new RuntimeException("Subcategory {$subName} is inactive.");
                                }
                            }
                            $sub = $categories[$categoryKey];
                            $sku = $this->skuFor($item['item_name']);
                            $barcode = $item['barcode'];
                            $product = Product::query()->withTrashed()->where('sku', $sku)->first();
                            $barcodeOwner = Product::query()->withTrashed()->where('barcode', $barcode)->first();

                            if ($product !== null) {
                                if ($product->trashed() || ! $product->is_active || $product->name !== $sku
                                    || $product->barcode !== $barcode || (int) $product->main_category_id !== (int) $sub->main_category_id
                                    || (int) $product->sub_category_id !== $sub->id || (int) $product->base_unit_id !== (int) $unit->id) {
                                    throw new RuntimeException("Existing product {$sku} does not match {$file}.");
                                }
                            } else {
                                if ($barcodeOwner !== null) {
                                    throw new RuntimeException("Barcode {$barcode} already belongs to another SHOE LALA product.");
                                }
                                $product = Product::query()->create([
                                    'name' => $sku,
                                    'sku' => $sku,
                                    'barcode' => $barcode,
                                    'main_category_id' => $sub->main_category_id,
                                    'sub_category_id' => $sub->id,
                                    'base_unit_id' => $unit->id,
                                    'is_active' => true,
                                    'vat_rate' => 0,
                                ] + $unit->trackingDefaults());
                            }

                            $lines[] = [
                                'product_id' => $product->id,
                                'quantity' => $item['quantity'],
                                'unit_cost' => $item['purchase_price'],
                                'sale_price' => $item['selling_price'],
                            ];
                        }

                        foreach (array_chunk($lines, self::CHUNK_SIZE) as $index => $chunk) {
                            $grn = $grns->create([
                                'branch_id' => $branch->id,
                                'reference' => $reference.'-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                                'note' => "Opening stock from {$file}. No supplier payable was created.",
                            ], $chunk);
                            $grns->confirm($grn, $admin->id);
                        }
                    }
                });
            } finally {
                $previousUser === null ? Auth::guard('web')->logout() : Auth::guard('web')->login($previousUser);
            }
        });
    }

    /** @param array{string,int,int,string} $source */
    private function sourceItems(array $source): array
    {
        [$file, $expectedRows, $expectedUnits] = $source;
        $path = database_path('data/shoe-lala/'.$file);
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("Inventory source {$file} is missing or unreadable.");
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException("Inventory source {$file} could not be read.");
        }
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        $items = is_array($decoded) && array_is_list($decoded)
            ? $decoded
            : (is_array($decoded) ? ($decoded['inventory'] ?? null) : null);
        if (! is_array($items) || ! array_is_list($items) || count($items) !== $expectedRows) {
            throw new RuntimeException("{$file} must contain exactly {$expectedRows} inventory rows.");
        }

        $names = [];
        $barcodes = [];
        $quantity = 0;
        foreach ($items as $item) {
            if (! is_array($item)
                || ! is_string($item['main_category'] ?? null) || trim($item['main_category']) === ''
                || ! is_string($item['subcategory'] ?? null) || trim($item['subcategory']) === ''
                || ! is_string($item['item_name'] ?? null) || trim($item['item_name']) === ''
                || strlen($item['item_name']) > 200 || strlen($this->skuFor($item['item_name'])) > 60
                || ! is_string($item['barcode'] ?? null) || trim($item['barcode']) === ''
                || strlen($item['barcode']) > 50
                || ! is_int($item['quantity'] ?? null) || $item['quantity'] <= 0
                || ! is_numeric($item['purchase_price'] ?? null) || $item['purchase_price'] <= 0
                || ! is_numeric($item['selling_price'] ?? null) || $item['selling_price'] <= 0) {
                throw new RuntimeException("{$file} contains an invalid inventory row.");
            }
            $names[] = $this->skuFor($item['item_name']);
            $barcodes[] = $item['barcode'];
            $quantity += $item['quantity'];
        }
        if (count(array_unique($names)) !== $expectedRows || count(array_unique($barcodes)) !== $expectedRows || $quantity !== $expectedUnits) {
            throw new RuntimeException("{$file} has duplicate identifiers or an unexpected stock total.");
        }

        return $items;
    }

    private function skuFor(string $name): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($name)));
    }

    /** Check a complete receipt, and refuse to treat a partial receipt as finished. */
    private function alreadyReceived(string $reference, int $rowCount, int $unitCount): bool
    {
        $expected = [];
        for ($index = 1; $index <= (int) ceil($rowCount / self::CHUNK_SIZE); $index++) {
            $expected[] = $reference.'-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT);
        }
        $existing = Grn::query()->where('reference', 'like', $reference.'-%')->get();
        if ($existing->isEmpty()) {
            return false;
        }

        $actual = $existing->pluck('reference')->sort()->values()->all();
        $lineQuery = DB::table('grn_items')->where('tenant_id', self::TENANT_ID)->whereIn('grn_id', $existing->pluck('id'));
        if ($actual !== $expected
            || ! $existing->every(fn (Grn $grn) => $grn->grn_status_id === GrnStatus::CONFIRMED)
            || (clone $lineQuery)->count() !== $rowCount
            || (float) $lineQuery->sum('quantity') !== (float) $unitCount) {
            throw new RuntimeException("A partial opening-stock GRN exists for {$reference}; review it before retrying.");
        }

        return true;
    }

    public function down(): void
    {
        // Posted stock may already have been sold or transferred. Deleting its
        // GRNs, lots, and products would corrupt the immutable stock ledger.
        $query = DB::table('grns')->where('tenant_id', self::TENANT_ID)->where(function ($query): void {
            foreach (self::SOURCES as $source) {
                $query->orWhere('reference', 'like', $source[3].'-%');
            }
        });
        if ($query->exists()) {
            throw new RuntimeException('SHOE LALA opening stock cannot be rolled back automatically after posting.');
        }
    }
};
