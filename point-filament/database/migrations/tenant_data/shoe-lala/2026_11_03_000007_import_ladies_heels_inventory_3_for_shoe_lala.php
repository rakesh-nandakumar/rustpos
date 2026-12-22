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

/** Import the third ladies heels list as SHOE LALA opening stock. */
return new class extends Migration
{
    private const TENANT_ID = 10;

    private const REFERENCE = 'LH3-T10-OPENING-01';

    /** Reviewed rows from ladies_heels_inventory_3.json: name, barcode, quantity, purchase price, selling price. */
    private const ITEMS = [
        ['LC001 - LC001 - 6 - ALLT', 'LC0016', 1, 3220, 6590],
        ['LC001 - LC001 - 8 - ALLT', 'LC0018', 1, 3220, 6590],
        ['LC001 - LC001 - 9 - ALLT', 'LC0019', 1, 3220, 6590],
        ['LC001 - LC001 - 10 - ALLT', 'LC00110', 1, 3220, 6590],
        ['LC001 - LC001 - 11 - ALLT', 'LC00111', 1, 3220, 6590],
        ['VF001 - VF001 - 7 - LGNT', 'VF0017', 1, 2860, 6590],
        ['VF001 - VF001 - 8 - LGNT', 'VF0018', 2, 2860, 6590],
        ['VF001 - VF001 - 9 - LGNT', 'VF0019', 2, 2860, 6590],
        ['VF001 - VF001 - 10 - LGNT', 'VF00110', 1, 2860, 6590],
        ['FC002 - FC002 - 7 - ABOT', 'FC0027', 1, 3100, 4990],
        ['FC002 - FC002 - 8 - ABOT', 'FC0028', 1, 3100, 4990],
        ['FC002 - FC002 - 9 - ABOT', 'FC0029', 2, 3100, 4990],
        ['FC002 - FC002 - 10 - ABOT', 'FC00210', 1, 3100, 4990],
        ['FC002 - FC002 - 11 - ABOT', 'FC00211', 1, 3100, 4990],
        ['KKR001 - KKR001 - 6 - AACT', 'KKR0016', 1, 3340, 6950],
        ['KKR001 - KKR001 - 7 - AACT', 'KKR0017', 2, 3340, 6950],
        ['KKR001 - KKR001 - 8 - AACT', 'KKR0018', 1, 3340, 6950],
        ['KKR001 - KKR001 - 10 - AACT', 'KKR00110', 1, 3340, 6950],
        ['KKR001 - KKR001 - 11 - AACT', 'KKR00111', 1, 3340, 6950],
        ['709 - 709 - 6 - AACT', '7096', 1, 3340, 6950],
        ['709 - 709 - 7 - AACT', '7097', 1, 3340, 6950],
        ['709 - 709 - 8 - AACT', '7098', 1, 3340, 6950],
        ['709 - 709 - 9 - AACT', '7099', 1, 3340, 6950],
        ['709 - 709 - 10 - AACT', '70910', 1, 3340, 6950],
        ['709 - 709 - 11 - AACT', '70911', 1, 3340, 6950],
        ['222 - 222 - 7 - AGOT', '2227', 1, 3800, 7290],
        ['222 - 222 - 8 - AGOT', '2228', 2, 3800, 7290],
        ['222 - 222 - 9 - AGOT', '2229', 1, 3800, 7290],
        ['222 - 222 - 10 - AGOT', '22210', 1, 3800, 7290],
        ['222 - 222 - 11 - AGOT', '22211', 1, 3800, 7290],
    ];

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return;
        }
        if (strcasecmp(trim($tenant->name), 'SHOE LALA') !== 0) {
            throw new RuntimeException('Tenant 10 is not SHOE LALA; ladies heels inventory 3 was not imported.');
        }

        $this->validateItems();

        app(CurrentContext::class)->runForTenant($tenant, function (): void {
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
                throw new RuntimeException('SHOE LALA needs an active full administrator to confirm the opening-stock GRN.');
            }

            $unit = UnitOfMeasure::findByCode(UnitOfMeasure::EACH);
            if ($unit === null || Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE) === null) {
                throw new RuntimeException('SHOE LALA is missing the EACH unit or active stock-batch status.');
            }

            $existing = Grn::query()->where('reference', self::REFERENCE)->get();
            if ($existing->isNotEmpty()) {
                $lineQuery = DB::table('grn_items')->where('tenant_id', self::TENANT_ID)->whereIn('grn_id', $existing->pluck('id'));
                if ($existing->count() === 1
                    && $existing->first()->grn_status_id === GrnStatus::CONFIRMED
                    && (clone $lineQuery)->count() === 30
                    && (float) $lineQuery->sum('quantity') === 35.0) {
                    return; // A repeated run must never receive the stock again.
                }
                throw new RuntimeException('A partial ladies heels inventory 3 GRN exists; review it before retrying.');
            }

            $previousUser = Auth::guard('web')->user();
            Auth::guard('web')->login($admin);
            try {
                DB::transaction(function () use ($branch, $admin, $unit): void {
                    $main = MainCategory::query()->firstOrCreate(
                        ['name' => 'LADIES'],
                        ['sort_code' => SortCodeGenerator::generate(MainCategory::class, 'LADIES', 'CAT'), 'is_active' => true, 'is_system' => false],
                    );
                    if (! $main->is_active || $main->is_system) {
                        throw new RuntimeException('Category LADIES is inactive or reserved for system use.');
                    }
                    $sub = SubCategory::query()->firstOrCreate(
                        ['main_category_id' => $main->id, 'name' => 'HEELS'],
                        ['sort_code' => SortCodeGenerator::generate(SubCategory::class, 'HEELS', 'SUB'), 'is_active' => true],
                    );
                    if (! $sub->is_active) {
                        throw new RuntimeException('Subcategory HEELS is inactive.');
                    }

                    $lines = [];
                    foreach (self::ITEMS as [$name, $barcode, $quantity, $cost, $sale]) {
                        $sku = $this->skuFor($name);
                        $product = Product::query()->withTrashed()->where('sku', $sku)->first();
                        $barcodeOwner = Product::query()->withTrashed()->where('barcode', $barcode)->first();
                        if ($product !== null) {
                            if ($product->trashed() || ! $product->is_active || $product->name !== $name
                                || $product->barcode !== $barcode || (int) $product->main_category_id !== $main->id
                                || (int) $product->sub_category_id !== $sub->id || (int) $product->base_unit_id !== $unit->id) {
                                throw new RuntimeException("Existing product {$sku} does not match ladies heels inventory 3.");
                            }
                        } else {
                            if ($barcodeOwner !== null) {
                                throw new RuntimeException("Barcode {$barcode} already belongs to another SHOE LALA product.");
                            }
                            $product = Product::query()->create([
                                'name' => $name,
                                'sku' => $sku,
                                'barcode' => $barcode,
                                'main_category_id' => $main->id,
                                'sub_category_id' => $sub->id,
                                'base_unit_id' => $unit->id,
                                'is_active' => true,
                                'vat_rate' => 0,
                            ] + $unit->trackingDefaults());
                        }
                        $lines[] = [
                            'product_id' => $product->id,
                            'quantity' => $quantity,
                            'unit_cost' => $cost,
                            'sale_price' => $sale,
                        ];
                    }

                    $grns = app(GrnService::class);
                    $grn = $grns->create([
                        'branch_id' => $branch->id,
                        'reference' => self::REFERENCE,
                        'note' => 'Opening stock from ladies_heels_inventory_3.json. No supplier payable was created.',
                    ], $lines);
                    $grns->confirm($grn, $admin->id);
                });
            } finally {
                $previousUser === null ? Auth::guard('web')->logout() : Auth::guard('web')->login($previousUser);
            }
        });
    }

    private function validateItems(): void
    {
        if (count(self::ITEMS) !== 30) {
            throw new RuntimeException('Ladies heels inventory 3 must contain exactly 30 rows.');
        }
        $skus = [];
        $barcodes = [];
        $total = 0;
        foreach (self::ITEMS as [$name, $barcode, $quantity, $cost, $sale]) {
            $sku = $this->skuFor($name);
            if (trim($name) === '' || strlen($name) > 200 || strlen($sku) > 60
                || trim($barcode) === '' || strlen($barcode) > 50
                || ! is_int($quantity) || $quantity <= 0 || $cost <= 0 || $sale <= 0
                || isset($skus[$sku]) || isset($barcodes[$barcode])) {
                throw new RuntimeException('Ladies heels inventory 3 has an invalid or duplicate row.');
            }
            $skus[$sku] = true;
            $barcodes[$barcode] = true;
            $total += $quantity;
        }
        if ($total !== 35) {
            throw new RuntimeException('Ladies heels inventory 3 has an unexpected stock total.');
        }
    }

    private function skuFor(string $name): string
    {
        return strtoupper(preg_replace('/\s+/', '-', preg_replace('/\s*-\s*/', '-', trim($name))));
    }

    public function down(): void
    {
        if (DB::table('grns')->where('tenant_id', self::TENANT_ID)->where('reference', self::REFERENCE)->exists()) {
            throw new RuntimeException('Ladies heels inventory 3 cannot be rolled back automatically after posting.');
        }
    }
};
