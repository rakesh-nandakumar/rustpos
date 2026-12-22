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

/** Import the supplied MM opening inventory for SHOE LALA only. */
return new class extends Migration
{
    private const TENANT_ID = 10;

    private const SOURCE_SHA256 = '628dd7f0b0bd51e9943a5f2f6e19a72e217293fcfcce34e1d58de35a4792969e';

    private const REFERENCE = 'MM-HEELS-T10-OPENING';

    public function up(): void
    {
        // Other installations may not have SHOE LALA. Do not create it or write
        // these client-specific products into another tenant.
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return;
        }

        $items = $this->sourceItems();

        app(CurrentContext::class)->runForTenant($tenant, function () use ($items): void {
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

            $references = [self::REFERENCE.'-01'];
            $existing = Grn::query()->whereIn('reference', $references)->get();
            if ($existing->isNotEmpty()) {
                $lineQuery = DB::table('grn_items')->where('tenant_id', self::TENANT_ID)->whereIn('grn_id', $existing->pluck('id'));
                if ($existing->count() === 1
                    && $existing->every(fn (Grn $grn) => $grn->grn_status_id === GrnStatus::CONFIRMED)
                    && (clone $lineQuery)->count() === 63
                    && (float) $lineQuery->sum('quantity') === 81.0) {
                    return; // Already imported; never receive the same opening stock twice.
                }
                throw new RuntimeException('A partial MM opening-stock GRN exists; review it before retrying.');
            }

            $previousUser = Auth::guard('web')->user();
            Auth::guard('web')->login($admin);
            try {
                DB::transaction(function () use ($items, $branch, $admin, $unit): void {
                    $main = MainCategory::query()->firstOrCreate(
                        ['name' => 'LADIES'],
                        ['sort_code' => SortCodeGenerator::generate(MainCategory::class, 'LADIES', 'CAT'), 'is_active' => true, 'is_system' => false],
                    );
                    $sub = SubCategory::query()->firstOrCreate(
                        ['main_category_id' => $main->id, 'name' => 'HEELS'],
                        ['sort_code' => SortCodeGenerator::generate(SubCategory::class, 'HEELS', 'SUB'), 'is_active' => true],
                    );

                    $lines = [];
                    foreach ($items as $item) {
                        $sku = $item['item_name'];
                        $barcode = $item['barcode'];
                        $product = Product::query()->withTrashed()->where('sku', $sku)->first();
                        $barcodeOwner = Product::query()->withTrashed()->where('barcode', $barcode)->first();

                        if ($product !== null) {
                            if ($product->trashed() || ! $product->is_active || $product->name !== $sku
                                || $product->barcode !== $barcode || (int) $product->main_category_id !== $main->id
                                || (int) $product->sub_category_id !== $sub->id || (int) $product->base_unit_id !== $unit->id) {
                                throw new RuntimeException("Existing product {$sku} does not match the MM source.");
                            }
                        } else {
                            if ($barcodeOwner !== null) {
                                throw new RuntimeException("Barcode {$barcode} already belongs to another SHOE LALA product.");
                            }
                            $product = Product::query()->create([
                                'name' => $sku,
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
                            'quantity' => $item['quantity'],
                            'unit_cost' => $item['purchase_price'],
                            'sale_price' => $item['selling_price'],
                        ];
                    }

                    $grns = app(GrnService::class);
                    foreach (array_chunk($lines, 75) as $index => $chunk) {
                        $grn = $grns->create([
                            'branch_id' => $branch->id,
                            'reference' => self::REFERENCE.'-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                            'note' => 'MM ladies heels opening stock from the supplied inventory JSON. No supplier payable was created.',
                        ], $chunk);
                        $grns->confirm($grn, $admin->id);
                    }
                });
            } finally {
                $previousUser === null ? Auth::guard('web')->logout() : Auth::guard('web')->login($previousUser);
            }
        });
    }

    /** @return list<array{item_name:string,barcode:string,quantity:int,purchase_price:int|float,selling_price:int|float}> */
    private function sourceItems(): array
    {
        $path = database_path('data/shoe-lala/mm_ladies_heels_inventory.json');
        if (! is_file($path) || hash_file('sha256', $path) !== self::SOURCE_SHA256) {
            throw new RuntimeException('MM source JSON is missing or differs from the reviewed file.');
        }

        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $items = $data['inventory'] ?? null;
        if (! is_array($items) || ! array_is_list($items) || count($items) !== 63) {
            throw new RuntimeException('MM source must contain exactly 63 inventory rows.');
        }

        $names = [];
        $barcodes = [];
        $quantity = 0;
        foreach ($items as $item) {
            if (! is_array($item) || ($item['main_category'] ?? null) !== 'LADIES'
                || ($item['subcategory'] ?? null) !== 'HEELS'
                || ! is_string($item['item_name'] ?? null) || trim($item['item_name']) === ''
                || strlen($item['item_name']) > 60
                || ! is_string($item['barcode'] ?? null) || trim($item['barcode']) === ''
                || strlen($item['barcode']) > 50
                || ! is_int($item['quantity'] ?? null) || $item['quantity'] <= 0
                || ! is_numeric($item['purchase_price'] ?? null) || $item['purchase_price'] <= 0
                || ! is_numeric($item['selling_price'] ?? null) || $item['selling_price'] <= 0) {
                throw new RuntimeException('MM source contains an invalid inventory row.');
            }
            $names[] = $item['item_name'];
            $barcodes[] = $item['barcode'];
            $quantity += $item['quantity'];
        }
        if (count(array_unique($names)) !== 63 || count(array_unique($barcodes)) !== 63 || $quantity !== 81) {
            throw new RuntimeException('MM source has duplicate identifiers or an unexpected stock total.');
        }

        return $items;
    }

    public function down(): void
    {
        // Posted stock can have been sold or transferred. Deleting its GRNs,
        // lots and products here would corrupt the immutable stock ledger.
        if (DB::table('grns')->where('tenant_id', self::TENANT_ID)->where('reference', 'like', self::REFERENCE.'-%')->exists()) {
            throw new RuntimeException('MM opening stock cannot be rolled back automatically after posting.');
        }
    }
};
