<?php

namespace App\Services;

use App\Models\Catalog\Product;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\AdjustmentReason;
use App\Models\Lookups\MovementType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Adds a brand-new lot (batch) to a product at a branch, with its stock, as a
 * stock adjustment: the lot starts at 0 and the adjustment takes it to the
 * quantity entered, so the Stock Adjustments list shows where the stock came
 * from and deleting that adjustment takes it away again.
 *
 * One place for both doors to it - the lots table on the product's edit page
 * and the Stock Adjustments form - so a lot added in either is the same lot.
 */
class NewLotAdjustment
{
    public function __construct(private readonly BatchService $batches) {}

    /**
     * Whether new lots can be added to this product at all: only a batch-tracked
     * product has lots, and a serial-tracked one needs a number per unit, which
     * an adjustment cannot take (the Serial Numbers page does that).
     */
    public static function allowedFor(?Product $product): bool
    {
        if ($product === null || ! $product->is_batch_tracked) {
            return false;
        }

        $forced = app(ProductTrackingSettings::class)->forcedFlags();

        return ! (bool) ($forced['is_serial_tracked'] ?? $product->is_serial_tracked);
    }

    /**
     * @param  array{quantity: mixed, sale_price: mixed, batch_cost?: mixed, expiry_date?: mixed, manufacture_date?: mixed, adjustment_reason_id?: mixed, note?: mixed}  $data
     */
    public function add(Product $product, int $branchId, array $data): StockAdjustment
    {
        if (! static::allowedFor($product)) {
            throw ValidationException::withMessages([
                'quantity' => '“'.$product->name.'” does not take new lots here: it is not batch-tracked, or its units carry serial numbers.',
            ]);
        }

        abort_unless(app(CurrentContext::class)->canAccessBranch($branchId), 403);

        // A blank box on a form arrives as '', which a date column would take as "now".
        $data = array_map(fn (mixed $value): mixed => $value === '' ? null : $value, $data);

        $forced = app(ProductTrackingSettings::class)->forcedFlags();
        $tracksExpiry = (bool) ($forced['is_expiry_tracked'] ?? $product->is_expiry_tracked);

        $clean = Validator::make($data, [
            'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999.99'],
            'sale_price' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'expiry_date' => [$tracksExpiry ? 'required' : 'nullable', 'date'],
            'manufacture_date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'quantity.required' => 'Enter how many units the new lot holds.',
            'quantity.gt' => 'The new lot needs a quantity above zero.',
            'sale_price.required' => 'Enter the selling price of the new lot.',
            'sale_price.min' => 'The selling price of the new lot must be above zero.',
            'expiry_date.required' => 'This product expires: enter the expiry date of the new lot.',
        ])->validate();

        $cost = app(CostTracking::class)->validateReceipt($data['batch_cost'] ?? null);
        $quantity = round((float) $clean['quantity'], 4);
        $salePrice = (float) $clean['sale_price'];

        // Stock added from here goes on sale under the limit the product already
        // has: pricing a new lot is not a way around it (same as the till's new batch).
        $limits = app(DiscountLimits::class);
        $limit = $limits->enabled() ? $limits->shelfLimit($product->id, $branchId) : null;
        $minimum = $limits->enabled() ? $limits->shelfMinimum($product->id, $branchId) : null;

        $reasonId = $data['adjustment_reason_id'] ?? null;
        if (blank($reasonId)) {
            $reasonId = AdjustmentReason::query()->where('code', AdjustmentReason::FOUND)->value('id')
                ?? AdjustmentReason::query()->orderBy('sort_order')->value('id');
        }

        return DB::transaction(function () use ($product, $branchId, $clean, $quantity, $salePrice, $cost, $limit, $minimum, $reasonId): StockAdjustment {
            $note = filled($clean['note'] ?? null) ? (string) $clean['note'] : 'New lot added';

            /** @var StockBatch $lot */
            $lot = $this->batches->createFromGrn([
                'branch_id' => $branchId,
                'product_id' => $product->id,
                'manufacture_date' => $clean['manufacture_date'] ?? null,
                'expiry_date' => $clean['expiry_date'] ?? null,
                'received_quantity' => 0,
                'batch_cost' => $cost,
                'sale_price' => $salePrice,
                'discount_limit_price' => $limit === null ? null : min($limit, $salePrice),
                'min_sale_price' => $minimum === null ? null : min($minimum, $salePrice),
                'grn_item_id' => null,
                'grn_id' => null,
                'notes' => $note,
            ]);

            $adjustment = StockAdjustment::create([
                'branch_id' => $branchId,
                'product_id' => $product->id,
                'adjustment_reason_id' => $reasonId,
                'stock_batch_id' => $lot->id,
                'before_stock' => 0,
                'new_stock' => $quantity,
                'diff' => $quantity,
                'note' => $note,
            ]);

            app(StockMovementService::class)->record(
                branchId: $branchId,
                productId: $product->id,
                movementTypeCode: MovementType::ADJUSTMENT,
                quantityChange: $quantity,
                unitCost: $cost,
                referenceType: $adjustment,
                note: $note,
                stockBatchId: $lot->id,
            );

            // The lot started at 0; the adjustment is what puts the stock in it.
            $this->batches->adjust($lot, $quantity);
            $lot->update(['received_quantity' => $quantity]);

            AuditLog::record('batch.added_by_adjustment', $lot, [
                'branch_id' => $branchId,
                'product' => $product->name,
                'new_lot' => $lot->internal_batch_number,
                'before_stock' => 0,
                'new_stock' => $quantity,
                'diff' => $quantity,
                'note' => $note,
            ]);

            return $adjustment;
        });
    }
}
