<?php

namespace App\Services;

use App\Models\Catalog\Product;
use App\Models\Inventory\BarcodeLabel;
use Illuminate\Support\Facades\DB;

/**
 * The barcode a new product gets when none is scanned: the next code in the
 * series the shop already gives products like it.
 *
 * Goods that arrive with the maker's barcode (EAN/UPC, all digits) are scanned
 * in as they are. For everything else a shop makes its own code, as a series:
 * letters, then a running number - VGW885, TSR012, CT 023 at VISVAM TRADERS.
 * The letters go with the category and often with the supplier as well (VWH…
 * for one watch supplier, VWS… for another). Each series is one running count,
 * shared by every category and supplier that uses it.
 *
 * Nothing is set up: the series is read from the products already on file,
 * most specific first - the same sub category from the same supplier, then the
 * sub category, then the main category from the same supplier, then the main
 * category. Checked against VISVAM's own 25,635 codes, that order picks the
 * series staff actually chose 83% of the time; the sub category alone, 65%.
 * A category with no such code yet has no series to continue: the caller
 * falls back to the SKU, and the first code someone types starts one.
 */
class InHouseBarcodes
{
    /**
     * A lone code more than this far above the next one down is a one-off (a
     * typo, a supplier's own number), not how far the series has got.
     */
    public const STRAY_GAP = 1000;

    /** The products.barcode column. */
    public const MAX_LENGTH = 50;

    /** Letters, at most one space or dash, then the running number. */
    private const SHAPE = '/^([A-Za-z]+)([ -]?)(\d{1,9})$/';

    public const MAX_NUMBER = 999_999_999;

    /**
     * The code a new product in this category would get now, for the form to
     * show. Someone else may take it first, so never save it as issued.
     */
    public function suggest(?int $mainCategoryId, ?int $subCategoryId = null, ?int $supplierId = null): ?string
    {
        $prefix = $this->prefixFor($mainCategoryId, $subCategoryId, $supplierId);

        return $prefix === null ? null : $this->next($prefix);
    }

    /**
     * The code to save on a new product, or null when its category has no
     * series yet. Call it inside the transaction that inserts the product: the
     * tenant stays locked until that commits, so two products saved at the same
     * moment never get one code, even from two categories sharing a series.
     */
    public function issue(?int $mainCategoryId, ?int $subCategoryId = null, ?int $supplierId = null): ?string
    {
        $prefix = $this->prefixFor($mainCategoryId, $subCategoryId, $supplierId);

        if ($prefix === null) {
            return null;
        }

        return DB::transaction(function () use ($prefix): ?string {
            DB::table('tenants')->where('id', app(CurrentContext::class)->tenantId())->lockForUpdate()->first();

            return $this->next($prefix);
        });
    }

    /**
     * The letters of the series that products like this one carry: the most
     * common among the same sub category's products from the same supplier,
     * else the sub category's, else the main category's from the same
     * supplier, else the main category's. A tie goes to the series that was
     * used most recently.
     */
    public function prefixFor(?int $mainCategoryId, ?int $subCategoryId = null, ?int $supplierId = null): ?string
    {
        if ($mainCategoryId === null || app(CurrentContext::class)->tenantId() === null) {
            return null;
        }

        $coded = [];

        foreach (Product::query()
            ->where('main_category_id', $mainCategoryId)
            ->whereNotNull('barcode')
            ->toBase()
            ->get(['id', 'sub_category_id', 'supplier_id', 'barcode']) as $product) {
            $code = self::parse($product->barcode);

            if ($code !== null) {
                $coded[] = [
                    'prefix' => $code['prefix'],
                    'id' => (int) $product->id,
                    'sub' => $product->sub_category_id === null ? null : (int) $product->sub_category_id,
                    'supplier' => $product->supplier_id === null ? null : (int) $product->supplier_id,
                ];
            }
        }

        $levels = array_filter([
            $subCategoryId !== null && $supplierId !== null ? ['sub' => $subCategoryId, 'supplier' => $supplierId] : null,
            $subCategoryId !== null ? ['sub' => $subCategoryId] : null,
            $supplierId !== null ? ['supplier' => $supplierId] : null,
            [],
        ], fn (?array $level): bool => $level !== null);

        foreach ($levels as $level) {
            $count = $latest = [];

            foreach ($coded as $product) {
                if ((isset($level['sub']) && $product['sub'] !== $level['sub'])
                    || (isset($level['supplier']) && $product['supplier'] !== $level['supplier'])) {
                    continue;
                }

                $count[$product['prefix']] = ($count[$product['prefix']] ?? 0) + 1;
                $latest[$product['prefix']] = max($latest[$product['prefix']] ?? 0, $product['id']);
            }

            $best = null;

            foreach ($count as $prefix => $products) {
                if ($best === null || $products > $count[$best] || ($products === $count[$best] && $latest[$prefix] > $latest[$best])) {
                    $best = $prefix;
                }
            }

            if ($best !== null) {
                return (string) $best;
            }
        }

        return null;
    }

    /**
     * A code the shop made itself, split into its series letters (upper case),
     * the space or dash after them and its number; null for anything else - a
     * maker's barcode (all digits), a generated SKU (BEV-GEN-001), a printed
     * label (LBL-…, which the till reads as a label, never a product).
     *
     * @return array{prefix: string, separator: string, number: string}|null
     */
    public static function parse(mixed $code): ?array
    {
        $code = ProductBarcodes::normalize($code);

        if ($code === null || ! preg_match(self::SHAPE, $code, $match) || stripos($code, BarcodeLabel::CODE_PREFIX) === 0) {
            return null;
        }

        return ['prefix' => strtoupper($match[1]), 'separator' => $match[2], 'number' => $match[3]];
    }

    /**
     * The next free code in a series: one past how far it has got, spaced and
     * zero-padded like the code it follows (ET05436 → ET05437, CT 1220 →
     * CT 1221). Null if that would not fit the barcode column.
     */
    private function next(string $prefix): ?string
    {
        $taken = [];

        foreach ($this->codesInSeries($prefix) as $code) {
            $parsed = self::parse($code);

            if ($parsed !== null && $parsed['prefix'] === $prefix) {
                $taken[(int) $parsed['number']] ??= $parsed;
            }
        }

        if ($taken === []) {
            return $prefix.'1';
        }

        ksort($taken);
        $last = self::reached(array_keys($taken));
        $number = $last + 1;

        // Only a lone stray can sit above where the series has got to.
        while (isset($taken[$number])) {
            $number++;
        }

        $code = $prefix.$taken[$last]['separator'].str_pad((string) $number, strlen($taken[$last]['number']), '0', STR_PAD_LEFT);

        return $number <= self::MAX_NUMBER && strlen($code) <= self::MAX_LENGTH ? $code : null;
    }

    /**
     * How far a series has got: its highest number, leaving out any lone code
     * more than STRAY_GAP above the next one down. Continuing from VGW102034
     * when the run is at VGW9463 would move the whole series to six digits. Two
     * or more codes up there are a new run, and count.
     *
     * @param  list<int>  $numbers  ascending
     */
    public static function reached(array $numbers): int
    {
        $top = count($numbers) - 1;

        while ($top > 0 && $numbers[$top] - $numbers[$top - 1] > self::STRAY_GAP) {
            $top--;
        }

        return $numbers[$top];
    }

    /**
     * Every code in the tenant that may belong to the series: product barcodes
     * and SKUs - deleted products' too, so no code is ever handed out twice -
     * and pack barcodes, since a scan can land on any of them.
     *
     * @return list<string>
     */
    private function codesInSeries(string $prefix): array
    {
        $tenantId = app(CurrentContext::class)->tenantId();
        $codes = [];

        foreach ([['products', 'barcode'], ['products', 'sku'], ['product_units', 'barcode']] as [$table, $column]) {
            $codes = [...$codes, ...self::whereInSeries(DB::table($table)->where('tenant_id', $tenantId), $column, $prefix)
                ->pluck($column)
                ->all()];
        }

        return $codes;
    }

    /**
     * Narrow a query to the rows whose column may hold a code of the series:
     * the letters followed by a digit, a space or a dash. Each is an index
     * range, and series V does not pull in every VGW… code. Parse what comes
     * back to be sure.
     *
     * @template TQuery of \Illuminate\Database\Query\Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function whereInSeries($query, string $column, string $prefix)
    {
        return $query->where(function ($query) use ($column, $prefix): void {
            foreach ([...range(0, 9), ' ', '-'] as $after) {
                $query->orWhere($column, 'like', $prefix.$after.'%');
            }
        });
    }
}
