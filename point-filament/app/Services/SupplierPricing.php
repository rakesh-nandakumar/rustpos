<?php

namespace App\Services;

use App\Models\Catalog\Product;
use App\Models\Catalog\ProductSupplier;
use App\Models\Inventory\GrnItem;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\GrnStatus;
use App\Models\Purchasing\Supplier;
use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The prices of a product from its one supplier (products.supplier_id): what
 * the supplier charges for it before any discount (Supplier Price), what we
 * sell it for (Selling Price), and the most a cashier may take off that price
 * on their own (Max. Cashier Discount). Selling Price - Max. Cashier Discount
 * is the Cashier Discount Limit; below it a discount authorization code is
 * needed, down to the Minimum Selling Price.
 *
 * A product has at most one supplier, so it has at most one row of prices
 * (product_suppliers, for that supplier). The same goods from another
 * supplier are another product.
 *
 * Kept on the product, and only ever a starting point: choosing the supplier
 * and the product on a GRN pre-fills the line, where every one of them is still
 * editable. Nothing here changes a lot, a price at the till, or a past receipt.
 * The one place the till reads them is a product with no lot at all at the
 * branch, sold into negative stock: its first sale opens a lot at the Selling
 * Price saved here ({@see NegativeStockLots}).
 */
class SupplierPricing
{
    private const MAX_PRICE = 9999999999.99;

    private const FIELDS = ['supplier_price', 'sale_price', 'max_discount', 'max_discount_type'];

    /**
     * The saved prices of some products from one supplier, by product id.
     *
     * @param  array<int, int>  $productIds
     * @return Collection<int, ProductSupplier>
     */
    public function listsFor(array $productIds, ?int $supplierId): Collection
    {
        if (! $supplierId || $productIds === []) {
            return collect();
        }

        return ProductSupplier::query()
            ->where('supplier_id', $supplierId)
            ->whereIn('product_id', $productIds)
            ->get()
            ->keyBy('product_id');
    }

    /**
     * Selling Price - Max. Cashier Discount: the lowest price a cashier may give
     * without a code. Null until both are known.
     */
    public static function cashierLimit(mixed $salePrice, mixed $maxDiscount, ?string $maxDiscountType = 'fixed'): ?float
    {
        if (! is_numeric($salePrice) || ! is_numeric($maxDiscount)) {
            return null;
        }

        $selling = (float) $salePrice;
        $discount = (float) $maxDiscount;
        $amount = $maxDiscountType === 'percentage'
            ? $selling * min(max($discount, 0.0), 100.0) / 100
            : min(max($discount, 0.0), $selling);

        return round(max(0.0, $selling - $amount), 2);
    }

    /**
     * The product's prices as the product form holds them. The Supplier Price
     * is left out while the workspace hides purchase costs, so it never
     * reaches the browser.
     *
     * @return array{supplier_price: float|null, sale_price: float|null, max_discount: float|null, max_discount_type: string}
     */
    public function formState(?Product $product): array
    {
        $blank = ['supplier_price' => null, 'sale_price' => null, 'max_discount' => null, 'max_discount_type' => 'fixed'];
        $row = $product !== null && $product->exists ? $product->supplierPrice()->first() : null;

        if ($row === null) {
            return $blank;
        }

        $number = fn (mixed $value): ?float => $value === null ? null : (float) $value;

        return [
            'supplier_price' => app(CostTracking::class)->enabled() ? $number($row->supplier_price) : null,
            'sale_price' => $number($row->sale_price),
            'max_discount' => $number($row->max_discount),
            'max_discount_type' => $row->max_discount_type ?: 'fixed',
        ];
    }

    /**
     * What is wrong with the submitted prices, one sentence each. A Selling
     * Price must have a Max. Cashier Discount (0 for none).
     *
     * @return array<int, string>
     */
    public function errors(mixed $state): array
    {
        $row = $this->row($state);
        $errors = [];
        $labels = [
            'supplier_price' => 'Supplier Price',
            'sale_price' => 'Selling Price',
            'max_discount' => 'Max. Cashier Discount',
        ];

        foreach ($labels as $field => $label) {
            $value = $row[$field];

            if ($value !== null && (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0 || (float) $value > self::MAX_PRICE)) {
                return ["{$label} must be a number from 0 to ".number_format(self::MAX_PRICE, 2).'.'];
            }
        }

        $selling = $row['sale_price'];
        $discount = $row['max_discount'];
        $discountType = $row['max_discount_type'] ?? 'fixed';

        if (! in_array($discountType, ['fixed', 'percentage'], true)) {
            $errors[] = 'Choose Fixed amount or Percentage for Max. Cashier Discount.';
        }

        if ($selling !== null && $discount === null) {
            $errors[] = 'Enter the Max. Cashier Discount for the Selling Price (0 for none).';
        } elseif ($selling === null && $discount !== null) {
            $errors[] = 'Enter the Selling Price the Max. Cashier Discount comes off.';
        } elseif ($selling !== null && $discount !== null && $discountType === 'fixed' && (float) $discount > (float) $selling + 0.0001) {
            $errors[] = 'The fixed Max. Cashier Discount cannot be more than the Selling Price.';
        } elseif ($discount !== null && $discountType === 'percentage' && (float) $discount > 100 + 0.0001) {
            $errors[] = 'The percentage Max. Cashier Discount cannot be more than 100%.';
        }

        return $errors;
    }

    /**
     * Saves the prices of the product from its supplier. With all of them
     * cleared, or no supplier, the row goes. The Supplier Price is kept as it
     * was while the workspace hides purchase costs.
     */
    public function sync(Product $product, mixed $state, bool $mirrorToProduct = true): void
    {
        $supplierId = $product->supplier_id ? (int) $product->supplier_id : null;
        $row = $this->row($state);

        DB::transaction(function () use ($product, $supplierId, $row, $mirrorToProduct): void {
            $current = $product->supplierPrice()->lockForUpdate()->first();

            if (! app(CostTracking::class)->enabled()) {
                $row['supplier_price'] = $current?->supplier_price;
            }

            foreach (['supplier_price', 'sale_price', 'max_discount'] as $field) {
                $row[$field] = $row[$field] === null ? null : round((float) $row[$field], 2);
            }
            $row['max_discount_type'] = in_array($row['max_discount_type'] ?? null, ['fixed', 'percentage'], true)
                ? $row['max_discount_type']
                : 'fixed';

            $empty = $row['supplier_price'] === null && $row['sale_price'] === null && $row['max_discount'] === null;

            if ($supplierId === null || $empty) {
                if ($current !== null) {
                    $current->delete();
                    $this->audit($product, (int) $current->supplier_id, null);
                }

                // Cleared on the supplier's tab: the product's defaults go with it.
                if ($mirrorToProduct && $supplierId !== null) {
                    $this->writeDefaults($product, $row);
                }

                return;
            }

            $record = $current ?? new ProductSupplier(['product_id' => $product->id]);
            $record->fill($row + ['supplier_id' => $supplierId]);

            if (! $record->exists || $record->isDirty()) {
                $record->save();
                $this->audit($product, $supplierId, $row);
            }

            if ($mirrorToProduct) {
                $this->writeDefaults($product, $row);
            }
        });
    }

    /**
     * The product's default prices (Item Master) as the product form holds
     * them: the Supplier Price is left out while purchase costs are hidden.
     *
     * @return array{default_supplier_price: float|null, default_selling_price: float|null, max_discount: float|null, max_discount_type: string}
     */
    public function defaultsState(?Product $product): array
    {
        $number = fn (mixed $value): ?float => $value === null ? null : (float) $value;

        return [
            'default_supplier_price' => app(CostTracking::class)->enabled() ? $number($product?->default_supplier_price) : null,
            'default_selling_price' => $number($product?->default_selling_price),
            'max_discount' => $number($product?->max_discount),
            'max_discount_type' => $product?->max_discount_type ?: 'fixed',
        ];
    }

    /**
     * What is wrong with the default prices submitted on the product form,
     * one sentence each. A Selling Price takes a Max. Discount (blank is 0),
     * and the discount has a Selling Price to come off.
     *
     * @return array<int, string>
     */
    public function defaultsErrors(mixed $state): array
    {
        $state = is_array($state) ? $state : [];

        return $this->errors([
            'supplier_price' => $state['default_supplier_price'] ?? null,
            'sale_price' => $state['default_selling_price'] ?? null,
            // Blank is "no discount" when there is a price to take it off.
            'max_discount' => ($state['max_discount'] ?? null) === '' || ($state['max_discount'] ?? null) === null
                ? (filled($state['default_selling_price'] ?? null) ? 0 : null)
                : $state['max_discount'],
            'max_discount_type' => $state['max_discount_type'] ?? 'fixed',
        ]);
    }

    /**
     * Writes the product's default prices to its supplier's row (products
     * saved with default prices, or moved to another supplier).
     */
    public function mirrorDefaults(Product $product): void
    {
        // A discount the product never configured (a GRN set its prices) leaves
        // the supplier's row as it was.
        $current = $product->max_discount === null ? $product->supplierPrice()->first() : null;
        $discount = $product->max_discount ?? $current?->max_discount ?? ($product->default_selling_price !== null ? 0 : null);

        $this->sync($product, [
            'supplier_price' => $product->default_supplier_price,
            'sale_price' => $product->default_selling_price,
            'max_discount' => $discount,
            'max_discount_type' => $product->max_discount === null && $current !== null ? $current->max_discount_type : $product->max_discount_type,
        ], mirrorToProduct: false);
    }

    /**
     * A confirmed GRN line: what the supplier charged and the Final Selling
     * Price become the product's defaults for the next GRN. The Max. Discount
     * is the product form's alone and is never touched here. A blank or zero
     * price changes nothing, and so does a Supplier Price while purchase costs
     * are hidden.
     */
    public function recordReceipt(int $productId, mixed $supplierPrice, mixed $sellingPrice): void
    {
        $product = Product::query()->find($productId);

        if ($product === null) {
            return;
        }

        if (is_numeric($supplierPrice) && (float) $supplierPrice >= 0 && app(CostTracking::class)->enabled()) {
            $product->default_supplier_price = round((float) $supplierPrice, 2);
        }

        if (is_numeric($sellingPrice) && (float) $sellingPrice > 0) {
            $product->default_selling_price = round((float) $sellingPrice, 2);
        }

        if ($product->isDirty(['default_supplier_price', 'default_selling_price'])) {
            // Keeps an existing supplier row in step; never starts one.
            $product->createsSupplierPrices = false;
            $product->save();
        }
    }

    /** Sets the product's default prices without going through its own save. */
    private function writeDefaults(Product $product, array $row): void
    {
        $values = [
            'default_supplier_price' => $row['supplier_price'],
            'default_selling_price' => $row['sale_price'],
            'max_discount' => $row['max_discount'],
            'max_discount_type' => $row['max_discount_type'] ?? 'fixed',
        ];

        Product::withoutGlobalScopes()->whereKey($product->getKey())->update($values);
        $product->forceFill($values)->syncOriginalAttributes(array_keys($values));
    }

    /**
     * What the product last cost from this supplier (after discounts and free
     * goods), on the newest confirmed receipt. Only used to warn when a price
     * is below cost + markup. Null while purchase costs are hidden.
     */
    public function lastCost(?Product $product, ?int $supplierId): ?float
    {
        if ($product === null || ! $product->exists || ! $supplierId || ! app(CostTracking::class)->enabled()) {
            return null;
        }

        $cost = GrnItem::query()
            ->where('product_id', $product->id)
            ->whereNotNull('effective_unit_cost')
            ->whereHas('grn', fn (Builder $query) => $query
                ->where('grn_status_id', GrnStatus::CONFIRMED)
                ->where('supplier_id', $supplierId))
            ->latest('id')
            ->value('effective_unit_cost');

        return $cost === null ? null : (float) $cost;
    }

    /**
     * What a GRN line starts from once its supplier and product are known, by
     * product id. The supplier's prices on the product come first; whatever
     * they leave blank falls back to the last receipt, so an untouched line
     * re-confirms what is already in force. Every value stays editable on the line.
     *
     *  - Supplier Price: the supplier's, else what a supplier last charged for
     *    it (this one's charge before anyone else's), else the newest lot's cost.
     *  - Selling Price and Cashier Discount Limit: the supplier's Selling Price,
     *    with Selling Price - Max. Cashier Discount as its limit; else the newest
     *    lot's, taken together, never one from each. max_discount goes with it so
     *    the GRN screen can keep the limit that far below a Selling Price changed there.
     *  - Minimum Selling Price: the one entered for the newest lot, with its
     *    price. The supplier's prices have none: its goods are held to cost + markup.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array{unit_cost: float|null, sale_price: float|null, discount_limit_price: float|null, max_discount: float|null, max_discount_type: string|null, min_sale_price: float|null, from_list: bool}>
     */
    public function prefill(array $productIds, ?int $supplierId, ?int $branchId): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));

        if ($productIds === []) {
            return [];
        }

        $lists = $this->listsFor($productIds, $supplierId);
        $costs = app(CostTracking::class)->enabled();

        $lot = fn (string $column): Builder => StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->select($column)
            ->whereColumn('stock_batches.product_id', 'products.id')
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->active()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(1);

        // What a supplier last charged, before discounts — a lot's own cost is
        // what it came to after them, and would discount the goods twice.
        $charged = GrnItem::query()
            ->selectRaw('COALESCE(grn_items.batch_cost, grn_items.unit_cost)')
            ->join('grns', 'grns.id', '=', 'grn_items.grn_id')
            ->whereColumn('grn_items.product_id', 'products.id')
            ->where('grns.grn_status_id', GrnStatus::CONFIRMED)
            ->when($branchId !== null, fn (Builder $query) => $query->where('grns.branch_id', $branchId))
            ->where(fn (Builder $query) => $query->whereNotNull('grn_items.batch_cost')->orWhereNotNull('grn_items.unit_cost'))
            ->when($supplierId, fn (Builder $query) => $query->orderByRaw('CASE WHEN grns.supplier_id = ? THEN 0 ELSE 1 END', [$supplierId]))
            ->orderByDesc('grn_items.id')
            ->limit(1);

        $number = fn (mixed $value): ?float => $value === null ? null : (float) $value;
        $prefill = [];

        $products = Product::withTrashed()
            ->whereKey($productIds)
            ->select('products.id', 'products.default_supplier_price', 'products.default_selling_price', 'products.max_discount', 'products.max_discount_type')
            ->addSelect([
                'last_charged' => $charged,
                'lot_cost' => $lot('batch_cost'),
                'lot_sale_price' => $lot('sale_price'),
                'lot_discount_limit' => $lot('discount_limit_price'),
                'lot_minimum' => $lot('min_sale_price'),
            ])
            ->get();

        // Entered costs work as before supplier prices: the newest lot's cost and
        // price - and, with Last Prices, its Last Price, as the Max. Cashier
        // Discount it leaves, so a new Selling Price keeps the same discount.
        $calculated = app(PriceSettings::class)->costCalculated();
        $lastPrices = ! $calculated && app(PriceSettings::class)->lastPrices();

        foreach ($products as $product) {
            if (! $calculated) {
                $limit = $lastPrices ? $number($product->lot_discount_limit) : null;
                $selling = $number($product->lot_sale_price);

                $prefill[(int) $product->id] = [
                    'unit_cost' => $costs ? $number($product->lot_cost) : null,
                    'sale_price' => $selling,
                    'discount_limit_price' => $limit,
                    'max_discount' => $limit !== null && $selling !== null ? round(max(0, $selling - $limit), 2) : null,
                    'max_discount_type' => $limit !== null && $selling !== null ? 'fixed' : null,
                    'min_sale_price' => null,
                    'from_list' => false,
                ];

                continue;
            }

            // The product's own default prices (Item Master) come first, then the
            // supplier's row, then the last receipt. A Selling Price always comes
            // with its Max. Discount, never one from each source.
            //
            // A master with no Max. Discount was only ever set by a GRN. It has
            // no discount of its own, so the newest lot's limit and minimum
            // stand for it, as long as that lot is at the same price.
            $list = $lists->get($product->id);
            $master = $product->default_selling_price !== null ? $product : null;
            $configured = $master !== null && $master->max_discount !== null;
            $sameLot = $master !== null && $product->lot_sale_price !== null
                && abs((float) $master->default_selling_price - (float) $product->lot_sale_price) < 0.005;
            $priced = $configured ? $master : ($list?->sale_price !== null ? $list : null);
            $selling = $configured ? $master->default_selling_price
                : ($priced ? $priced->sale_price : ($master?->default_selling_price ?? $product->lot_sale_price));

            $prefill[(int) $product->id] = [
                'unit_cost' => $costs ? $number($product->default_supplier_price ?? $list?->supplier_price ?? $product->last_charged ?? $product->lot_cost) : null,
                'sale_price' => $number($selling),
                'discount_limit_price' => $priced
                    ? self::cashierLimit($selling, $priced->max_discount, $priced->max_discount_type)
                    : ($master === null || $sameLot ? $number($product->lot_discount_limit) : null),
                'max_discount' => $priced ? $number($priced->max_discount) : null,
                'max_discount_type' => $priced ? ($priced->max_discount_type ?: 'fixed') : null,
                'min_sale_price' => $configured || $list?->sale_price !== null || ($master !== null && ! $sameLot) ? null : $number($product->lot_minimum),
                'from_list' => $list !== null || $configured,
            ];
        }

        return $prefill;
    }

    /** @param  array<string, mixed>|null  $prices */
    private function audit(Product $product, int $supplierId, ?array $prices): void
    {
        AuditLog::record('product.supplier_prices_updated', $product, [
            'name' => $product->name,
            'code' => $product->sku,
            'suppliers' => [[
                'supplier' => Supplier::withTrashed()->whereKey($supplierId)->value('name') ?? "Supplier#{$supplierId}",
                'prices' => $prices,
            ]],
        ]);
    }

    /**
     * The submitted prices, with blanks as null.
     *
     * @return array{supplier_price: mixed, sale_price: mixed, max_discount: mixed, max_discount_type: mixed}
     */
    private function row(mixed $state): array
    {
        $state = is_array($state) ? $state : [];
        $clean = [];

        foreach (self::FIELDS as $field) {
            $value = $state[$field] ?? null;
            $value = is_string($value) ? trim($value) : $value;
            $clean[$field] = $value === '' ? null : $value;
        }

        return $clean;
    }
}
