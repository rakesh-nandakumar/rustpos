<?php

namespace App\Services\Concerns;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductUnit;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use App\Services\VatSettings;
use App\Support\Quantity;

/**
 * What a keyboard line editor (the quotation's, the legacy invoice's) asks the
 * server while a document is keyed in: every active product, compact, to
 * search and scan in the browser as the POS and GRN screens do; the branch
 * price and stock of the ones picked; and one code the browser could not match.
 *
 * Each user of the trait says who may read the catalogue and how a switched-off
 * product is refused, so the permission is always the document's own.
 */
trait ReadsSaleCatalogue
{
    /** Throws (403) unless the current user may build this kind of document. */
    abstract protected function authorizeCatalogue(): void;

    /** Said when a scanned or typed code is a product that is switched off. */
    abstract protected function inactiveProductMessage(Product $product): string;

    public function accessibleBranch(int $branchId): Branch
    {
        abort_unless(app(CurrentContext::class)->canAccessBranch($branchId), 403);

        return Branch::where('is_active', true)->findOrFail($branchId);
    }

    /**
     * Every active product, compact, for the editor to search and scan in the
     * browser. A carton's own barcode adds the carton's size in base units.
     *
     * @return list<array<string, mixed>>
     */
    public function catalogue(): array
    {
        $this->authorizeCatalogue();
        $units = $this->unitLabels();
        $rows = Product::query()->where('is_active', true)->orderBy('name')->toBase()
            ->get(['id', 'name', 'sku', 'barcode', 'base_unit_id']);

        $codes = [];
        foreach (array_chunk($rows->pluck('id')->all(), 1000) as $chunk) {
            ProductUnit::query()->whereIn('product_id', $chunk)->whereNotNull('barcode')->where('conversion_factor', '>', 0)
                ->toBase()->get(['product_id', 'barcode', 'conversion_factor', 'unit_id'])
                ->each(function (object $unit) use (&$codes, $units): void {
                    $codes[(int) $unit->product_id][] = [
                        'code' => (string) $unit->barcode,
                        'factor' => (float) $unit->conversion_factor,
                        'unit' => $units[$unit->unit_id] ?? null,
                    ];
                });
        }

        return $rows->map(fn (object $row): array => [
            'id' => (int) $row->id, 'name' => (string) $row->name, 'sku' => $row->sku, 'barcode' => $row->barcode,
            'unit_label' => $units[$row->base_unit_id] ?? null, 'codes' => $codes[(int) $row->id] ?? [],
        ])->values()->all();
    }

    /**
     * What a line starts from: the latest branch price (also when sold out),
     * the stock on hand there (which may be zero or negative) and the
     * product's VAT rate.
     *
     * @param  array<int, int>  $ids
     * @return list<array<string, mixed>>
     */
    public function productDetails(array $ids, ?int $branchId): array
    {
        $this->authorizeCatalogue();
        if ($branchId) {
            $this->accessibleBranch($branchId);
        }
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, 500);
        if ($ids === []) {
            return [];
        }
        $units = $this->unitLabels();
        $prices = $stock = [];
        if ($branchId) {
            StockBatch::withoutGlobalScope(BranchScope::class)->where('branch_id', $branchId)->whereIn('product_id', $ids)
                ->whereNotNull('sale_price')->orderByDesc('created_at')->orderByDesc('id')
                ->toBase()->get(['product_id', 'sale_price'])
                ->each(function (object $lot) use (&$prices): void {
                    $prices[(int) $lot->product_id] ??= (float) $lot->sale_price;
                });
            $stock = BranchStock::withoutGlobalScope(BranchScope::class)->where('branch_id', $branchId)
                ->whereIn('product_id', $ids)->pluck('quantity', 'product_id')->map(fn ($qty) => (float) $qty)->all();
        }
        $vatEnabled = app(VatSettings::class)->enabled();

        return Product::withTrashed()->whereIn('id', $ids)->get()->map(fn (Product $product): array => [
            'id' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'barcode' => $product->barcode,
            'unit_label' => $units[$product->base_unit_id] ?? null,
            'is_active' => (bool) $product->is_active && ! $product->trashed(),
            'is_serial_tracked' => (bool) $product->is_serial_tracked,
            'price' => $prices[$product->id] ?? null,
            'stock' => $stock[$product->id] ?? 0.0,
            'vat_rate' => $vatEnabled ? (float) $product->vat_rate : 0.0,
        ])->values()->all();
    }

    /**
     * One scanned or typed code, matched exactly: the product's barcode, its
     * SKU, then a carton's barcode (which brings the carton's size).
     *
     * @return array{ok: bool, message?: string, product_id?: int, quantity?: float, unit?: string|null}
     */
    public function scan(string $code): array
    {
        $this->authorizeCatalogue();
        $code = mb_substr(trim($code), 0, 100);
        if ($code === '') {
            return ['ok' => false, 'message' => 'Scan or type a barcode.'];
        }
        $product = Product::query()->where('barcode', $code)->first() ?? Product::query()->where('sku', $code)->first();
        $quantity = 1.0;
        $unit = null;
        if ($product === null) {
            $packed = ProductUnit::query()->with('unit')->where('barcode', $code)->whereHas('product')->first();
            if ($packed !== null && (float) $packed->conversion_factor > 0) {
                $product = $packed->product;
                $quantity = (float) $packed->conversion_factor;
                $unit = $packed->unit?->name;
            }
        }
        if ($product === null) {
            return ['ok' => false, 'message' => 'No product has the barcode or code "'.$code.'".'];
        }
        if (! $product->is_active) {
            return ['ok' => false, 'message' => $this->inactiveProductMessage($product)];
        }

        return ['ok' => true, 'product_id' => $product->id, 'quantity' => $quantity, 'unit' => $unit];
    }

    /** @return array<int, string> unit id => label */
    public function unitLabels(): array
    {
        return UnitOfMeasure::query()->get(['id', 'code', 'name'])
            ->mapWithKeys(fn (UnitOfMeasure $unit): array => [$unit->id => Quantity::unitLabel($unit)])->all();
    }
}
