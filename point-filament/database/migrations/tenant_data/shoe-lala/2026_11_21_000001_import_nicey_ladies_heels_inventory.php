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
use App\Models\Scopes\AccessibleBranchScope;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Support\SortCodeGenerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** NICEY ladies heels inventory, received into SHOE LALA opening stock. */
return new class extends Migration
{
    private const TENANT_ID = 10;

    private const CHUNK_SIZE = 75;

    private const SOURCE_FILE = 'nicey_ladies_heels_inventory_20261121.json';

    private const EXPECTED_ROWS = 96;

    private const EXPECTED_UNITS = 159;

    private const REFERENCE = 'NICEY-HEELS-T10-OPENING';

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return;
        }
        if (strcasecmp(trim($tenant->name), 'SHOE LALA') !== 0) {
            throw new RuntimeException('Tenant 10 is not SHOE LALA; NICEY ladies heels inventory was not imported.');
        }

        $items = $this->sourceItems();
        app(CurrentContext::class)->runForTenant($tenant, function () use ($items): void {
            $branches = Branch::query()
                ->withoutGlobalScope(AccessibleBranchScope::class)
                ->where('is_active', true)
                ->orderBy('id')
                ->get();
            $mainBranches = $branches->filter(fn (Branch $branch): bool => strcasecmp(trim($branch->name), 'Main Branch') === 0);
            if ($mainBranches->count() > 1) {
                throw new RuntimeException('SHOE LALA has multiple active branches named Main Branch; NICEY opening stock destination is ambiguous.');
            }
            $branch = $mainBranches->first() ?? ($branches->count() === 1 ? $branches->first() : null);
            if ($branch === null) {
                throw new RuntimeException('SHOE LALA needs one active Main Branch to receive NICEY opening stock.');
            }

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

            if ($this->alreadyReceived()) {
                return;
            }

            $previousUser = Auth::guard('web')->user();
            Auth::guard('web')->login($admin);
            try {
                DB::transaction(function () use ($items, $branch, $admin, $unit): void {
                    $categories = [];
                    $lines = [];
                    $grns = app(GrnService::class);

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
                            $sub = SubCategory::query()->firstOrCreate(
                                ['main_category_id' => $main->id, 'name' => $subName],
                                ['sort_code' => SortCodeGenerator::generate(SubCategory::class, $subName, 'SUB'), 'is_active' => true],
                            );
                            if (! $sub->is_active) {
                                throw new RuntimeException("Subcategory {$subName} is inactive.");
                            }
                            $categories[$categoryKey] = $sub;
                        }
                        $sub = $categories[$categoryKey];

                        $sku = $this->skuFor($item['item_name']);
                        $barcode = $item['barcode'];
                        $skuOwner = Product::query()->withTrashed()->where('sku', $sku)->first();
                        $barcodeOwner = Product::query()->withTrashed()->where('barcode', $barcode)->first();

                        if ($skuOwner !== null && $barcodeOwner !== null && $skuOwner->id !== $barcodeOwner->id) {
                            throw new RuntimeException("SKU {$sku} and barcode {$barcode} belong to different SHOE LALA products.");
                        }
                        $product = $skuOwner ?? $barcodeOwner;

                        if ($product !== null) {
                            if ($product->trashed() || ! $product->is_active) {
                                throw new RuntimeException("Existing product {$sku} or barcode {$barcode} is inactive or deleted.");
                            }
                        } else {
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
                            'reference' => self::REFERENCE.'-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                            'note' => 'Opening stock from '.self::SOURCE_FILE.'. No supplier payable was created.',
                        ], $chunk);
                        $grns->confirm($grn, $admin->id);
                    }
                });
            } finally {
                $previousUser === null ? Auth::guard('web')->logout() : Auth::guard('web')->login($previousUser);
            }
        });
    }

    private function sourceItems(): array
    {
        $path = database_path('data/shoe-lala/'.self::SOURCE_FILE);
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Inventory source '.self::SOURCE_FILE.' is missing or unreadable.');
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Inventory source '.self::SOURCE_FILE.' could not be read.');
        }
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        $items = is_array($decoded) ? ($decoded['inventory'] ?? null) : null;
        if (! is_array($items) || ! array_is_list($items) || count($items) !== self::EXPECTED_ROWS) {
            throw new RuntimeException(self::SOURCE_FILE.' must contain exactly '.self::EXPECTED_ROWS.' inventory rows.');
        }

        $skus = [];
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
                throw new RuntimeException(self::SOURCE_FILE.' contains an invalid inventory row.');
            }
            $sku = $this->skuFor($item['item_name']);
            $barcode = $item['barcode'];
            if (isset($skus[$sku]) || isset($barcodes[$barcode])) {
                throw new RuntimeException('Duplicate SKU or barcode in '.self::SOURCE_FILE.': '.$sku.' / '.$barcode.'.');
            }
            $skus[$sku] = true;
            $barcodes[$barcode] = true;
            $quantity += $item['quantity'];
        }
        if ($quantity !== self::EXPECTED_UNITS) {
            throw new RuntimeException(self::SOURCE_FILE.' has an unexpected stock total.');
        }

        return $items;
    }

    private function skuFor(string $name): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($name)));
    }

    private function alreadyReceived(): bool
    {
        $expected = [];
        for ($index = 1; $index <= (int) ceil(self::EXPECTED_ROWS / self::CHUNK_SIZE); $index++) {
            $expected[] = self::REFERENCE.'-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT);
        }
        $existing = Grn::query()->where('reference', 'like', self::REFERENCE.'-%')->get();
        if ($existing->isEmpty()) {
            return false;
        }

        $actual = $existing->pluck('reference')->sort()->values()->all();
        $lineQuery = DB::table('grn_items')
            ->where('tenant_id', self::TENANT_ID)
            ->whereIn('grn_id', $existing->pluck('id'));
        if ($actual !== $expected
            || ! $existing->every(fn (Grn $grn) => $grn->grn_status_id === GrnStatus::CONFIRMED)
            || (clone $lineQuery)->count() !== self::EXPECTED_ROWS
            || (float) $lineQuery->sum('quantity') !== (float) self::EXPECTED_UNITS) {
            throw new RuntimeException('A partial NICEY ladies heels opening-stock GRN exists; review it before retrying.');
        }

        return true;
    }

    public function down(): void
    {
        if (DB::table('grns')->where('tenant_id', self::TENANT_ID)->where('reference', 'like', self::REFERENCE.'-%')->exists()) {
            throw new RuntimeException('NICEY ladies heels inventory cannot be rolled back automatically after posting.');
        }
    }
};
