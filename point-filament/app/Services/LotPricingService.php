<?php

namespace App\Services;

use App\Models\Inventory\StockBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class LotPricingService
{
    /**
     * @param  mixed  $discountLimit  the Cashier Discount Limit; blank clears it, false leaves
     *                                whatever the lot has
     * @param  mixed  $minimum  the Minimum Selling Price; blank clears it (back to cost +
     *                          markup), false leaves whatever the lot has
     */
    public function update(StockBatch $lot, mixed $cost, mixed $sellingPrice, bool $fromProduct = false, mixed $discountLimit = false, mixed $minimum = false): void
    {
        abort_unless(auth()->user()?->hasPermissionTo($fromProduct ? 'isms_products.edit' : 'inventory_batches.edit'), 403);
        abort_unless(app(CurrentContext::class)->canAccessBranch($lot->branch_id), 403);
        $data = ['sale_price' => $sellingPrice];
        $rules = ['sale_price' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99']];
        if (app(CostTracking::class)->enabled()) {
            $data['batch_cost'] = $cost === '' ? null : $cost;
            $rules['batch_cost'] = ['nullable', 'numeric', 'min:0', 'max:9999999999.999999'];
        }
        // In order: Minimum Selling Price <= Cashier Discount Limit <= Selling Price.
        if ($minimum !== false) {
            $data['min_sale_price'] = $minimum === '' ? null : $minimum;
            $rules['min_sale_price'] = ['nullable', 'numeric', 'min:0', 'max:9999999999.99', 'lte:sale_price'];
        }
        if ($discountLimit !== false) {
            $data['discount_limit_price'] = $discountLimit === '' ? null : $discountLimit;
            $rules['discount_limit_price'] = ['nullable', 'numeric', 'min:0', 'max:9999999999.99', 'lte:sale_price'];
            // Left as it is, the minimum is whatever the lot has now.
            $floor = $minimum === false
                ? StockBatch::query()->withoutGlobalScopes()->whereKey($lot->id)->value('min_sale_price')
                : $data['min_sale_price'];
            if (is_numeric($floor)) {
                $rules['discount_limit_price'][] = 'gte:'.(float) $floor;
            }
        }
        $data = Validator::make($data, $rules, [
            'batch_cost.min' => 'Cost Price must be zero or greater.',
            'discount_limit_price.lte' => app(PriceSettings::class)->lastPrices()
                ? 'The last price cannot be above the selling price.'
                : 'The cashier discount limit cannot be above the selling price.',
            'discount_limit_price.gte' => 'The cashier discount limit cannot be below the minimum selling price.',
            'min_sale_price.lte' => 'The minimum selling price cannot be above the selling price.',
        ])->validate();
        DB::transaction(function () use ($lot, $data): void {
            $locked = StockBatch::query()->lockForUpdate()->findOrFail($lot->id);
            $before = $locked->only(['batch_cost', 'sale_price', 'discount_limit_price', 'min_sale_price']);
            // Unified stock keeps one price/cost across its physical lots in a branch.
            $lots = $locked->product->is_batch_tracked ? collect([$locked]) : StockBatch::query()
                ->where('product_id', $locked->product_id)->where('branch_id', $locked->branch_id)->lockForUpdate()->get();
            foreach ($lots as $row) {
                $row->update($data);
            }
            AuditLog::record('batch.pricing_updated', $locked, ['before' => $before, 'after' => $data]);
        });
    }
}
