<?php

namespace App\Services;

use App\Exceptions\CreditLimitExceededException;
use App\Exceptions\StockReferenceException;
use App\Models\BranchStock;
use App\Models\Catalog\Product;
use App\Models\Inventory\Grn;
use App\Models\Inventory\GrnItem;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\GrnStatus;
use App\Models\Lookups\MovementType;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\Purchasing\Supplier;
use App\Models\Scopes\BranchScope;
use App\Support\Pricing\PriceLevels;
use App\Support\SerialInput;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock-in via GRN. Each line writes a `purchase` movement through the
 * StockMovementService (single source of truth).
 */
class GrnService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly StockMovementService $stock,
        private readonly UnitConversionService $units,
        private readonly BatchService $batches,
        private readonly SerialService $serials,
        private readonly SupplierService $suppliers,
        private readonly PurchaseOrderService $purchaseOrders,
        private readonly GrnDiscountCalculator $discounts,
        private readonly PriceSettings $priceSettings,
    ) {}

    /**
     * @param  array{branch_id:int,supplier_document_id?:int,supplier_id?:int,purchase_order_id?:int,reference?:string,grn_date?:string,note?:string,discounts?:array<int,array<string,mixed>>,free_goods_allocation?:string|null,expenses?:array,payment_details?:array<string,mixed>|null}  $header
     * @param  array<int,array{product_id:int,quantity:float,unit_cost:float|null,sale_price:float|null,cost_override?:float|null,discount_limit_price?:float|null}>  $lines
     */
    public function create(array $header, array $lines): Grn
    {
        return DB::transaction(function () use ($header, $lines) {
            $this->assertSupplierProducts(isset($header['supplier_id']) ? (int) $header['supplier_id'] : null, $lines);
            $pricing = $this->price($header, $lines);
            $reference = $this->grnNumber($header['reference'] ?? null);
            $grnDate = $this->grnDate($header['grn_date'] ?? null);

            $grn = Grn::create(array_merge([
                'grn_number' => $this->numbers->next('grn'),
                'branch_id' => $header['branch_id'],
                'supplier_document_id' => $header['supplier_document_id'] ?? null,
                'supplier_id' => $header['supplier_id'] ?? null,
                'purchase_order_id' => $header['purchase_order_id'] ?? null,
                'reference' => $reference,
                'grn_date' => $grnDate,
                'note' => $header['note'] ?? null,
                'grn_status_id' => GrnStatus::DRAFT,
                'expenses' => $header['expenses'] ?? [],
                'payment_details' => $header['payment_details'] ?? null,
                'prn_credit_details' => $header['prn_credit_details'] ?? [],
                'supplier_adjustment_reason' => $header['supplier_adjustment_reason'] ?? null,
                'supplier_adjustment_other_reason' => ($header['supplier_adjustment_reason'] ?? null) === 'other' ? ($header['supplier_adjustment_other_reason'] ?? null) : null,
                'supplier_adjustment_amount' => $this->supplierAdjustmentAmount($header, $pricing['header']['net_total'] ?? null),
            ], $pricing['header']));

            // When GRN is in Draft status, create placeholder batches with 0 quantity
            // so products show in POS with their prices before the GRN is confirmed
            $allowNegativeStock = $grn->grn_status_id === GrnStatus::DRAFT || app(PosSettings::class)->allowNegativeStock();

            foreach (array_values($lines) as $index => $line) {
                // A line carries no batch number of its own. The lot's
                // internal BATCH-{seq} identifier (DocumentNumberService) is
                // generated once, at confirm, and is the sole identifier a
                // received consignment ever gets.
                $grnItem = GrnItem::create(array_merge([
                    'grn_id' => $grn->id,
                    'product_id' => $line['product_id'],
                    'unit_id' => $line['unit_id'] ?? null,
                    'expiry_date' => $line['expiry_date'] ?? null,
                    'manufacture_date' => $line['manufacture_date'] ?? null,
                    'batch_cost' => $line['batch_cost'] ?? null,
                    'serial_numbers' => $line['serial_numbers'] ?? null,
                    'quantity' => $line['quantity'],
                    'unit_cost' => $line['unit_cost'] ?? null,
                    'sale_price' => $line['sale_price'] ?? null,
                    'discount_limit_price' => $this->blankToNull($line['discount_limit_price'] ?? null),
                ], $pricing['items'][$index]));

                // Create placeholder batch when allowNegativeStock is enabled
                if ($allowNegativeStock && ($line['sale_price'] ?? null) !== null) {
                    $product = $grnItem->product;
                    $baseQty = $product && ($line['unit_id'] ?? null)
                        ? $this->units->toBaseUnit($product, (int) $line['unit_id'], (float) $line['quantity'])
                        : (float) $line['quantity'];

                    $baseCost = $pricing['items'][$index]['cost_total'] !== null && $baseQty > 0
                        ? round((float) $pricing['items'][$index]['cost_total'] / $baseQty, 6) : null;
                    $discountLimit = $this->blankToNull($line['discount_limit_price'] ?? null);
                    $minimum = ($line['min_sale_price'] ?? null) !== null ? (float) $line['min_sale_price'] : null;

                    if ($product->is_batch_tracked) {
                        $batch = $this->batches->createFromGrn([
                            'branch_id' => $grn->branch_id,
                            'product_id' => $line['product_id'],
                            'manufacture_date' => $line['manufacture_date'] ?? null,
                            'expiry_date' => $line['expiry_date'] ?? null,
                            'received_quantity' => 0, // Placeholder: 0 quantity until confirmed
                            'batch_cost' => $baseCost,
                            'sale_price' => (float) $line['sale_price'],
                            'discount_limit_price' => $discountLimit,
                            'min_sale_price' => $minimum,
                            'grn_item_id' => $grnItem->id,
                            'grn_id' => $grn->id,
                            'notes' => 'Draft GRN - quantity not yet confirmed',
                        ]);
                    } else {
                        $batch = $this->batches->upsertUnifiedFromGrn([
                            'branch_id' => $grn->branch_id,
                            'product_id' => $line['product_id'],
                            'received_quantity' => 0, // Placeholder: 0 quantity until confirmed
                            'batch_cost' => $baseCost,
                            'sale_price' => (float) $line['sale_price'],
                            'discount_limit_price' => $discountLimit,
                            'min_sale_price' => $minimum,
                            'grn_item_id' => $grnItem->id,
                            'grn_id' => $grn->id,
                        ]);
                    }

                    $grnItem->update(['stock_batch_id' => $batch->id]);
                }
            }

            $grn->load('branch:id,name');

            AuditLog::record('grn.created', $grn, [
                'grn_number' => $grn->grn_number,
                'branch' => $grn->branch?->name,
                'reference' => $reference,
                'items_count' => count($lines),
                'note' => $header['note'] ?? null,
                'status' => 'draft',
            ]);

            return $grn;
        });
    }

    /** Update the receipt only while it is still a draft, without posting stock. */
    public function updateDraft(Grn $grn, array $header, array $lines, array $expenses = []): Grn
    {
        return DB::transaction(function () use ($grn, $header, $lines, $expenses): Grn {
            $grn = Grn::query()->lockForUpdate()->findOrFail($grn->id);
            if (! $grn->isDraft()) {
                throw new \InvalidArgumentException('Only draft GRNs can be edited.');
            }

            $supplierId = array_key_exists('supplier_id', $header) ? $header['supplier_id'] : $grn->supplier_id;
            $this->assertSupplierProducts($supplierId ? (int) $supplierId : null, $lines);

            $pricing = $this->price(array_merge([
                'discounts' => $grn->discounts ?? [],
                'free_goods_allocation' => $grn->free_goods_allocation,
                'expenses' => $expenses,
            ], $header), $lines);
            $changes = collect($header)->only(['branch_id', 'supplier_id', 'purchase_order_id', 'note', 'supplier_adjustment_reason'])->all();
            $changes['supplier_adjustment_other_reason'] = ($header['supplier_adjustment_reason'] ?? null) === 'other'
                ? ($header['supplier_adjustment_other_reason'] ?? null) : null;
            $changes['supplier_adjustment_amount'] = $this->supplierAdjustmentAmount($header, $pricing['header']['net_total'] ?? null);
            // A GRN always has a number: cleared, it keeps the one it has.
            if (array_key_exists('reference', $header) && filled(trim((string) $header['reference']))) {
                $changes['reference'] = $this->grnNumber($header['reference'], $grn->id);
            }
            if (array_key_exists('grn_date', $header)) {
                $changes['grn_date'] = $this->grnDate($header['grn_date']);
            }
            if (array_key_exists('payment_details', $header)) {
                $changes['payment_details'] = $header['payment_details'];
            }
            if (array_key_exists('prn_credit_details', $header)) {
                $changes['prn_credit_details'] = $header['prn_credit_details'];
            } elseif ((int) $supplierId !== (int) $grn->supplier_id || (int) ($header['branch_id'] ?? $grn->branch_id) !== (int) $grn->branch_id) {
                $changes['prn_credit_details'] = [];
            }
            $grn->update(array_merge($changes, $pricing['header'], ['expenses' => $expenses]));
            // Preserve an existing line's unit only for the same product on
            // this GRN. New or changed products use their own base unit.
            $originalItems = $grn->items()->get()->keyBy('id');
            $keptIds = [];
            foreach (array_values($lines) as $index => $line) {
                $original = $originalItems->get($line['source_item_id'] ?? null);
                $line['unit_id'] = $original && (int) $original->product_id === (int) $line['product_id']
                    ? $original->unit_id : null;
                foreach (['unit_id', 'unit_cost', 'sale_price', 'discount_limit_price', 'min_sale_price', 'batch_cost', 'expiry_date', 'manufacture_date'] as $key) {
                    if (($line[$key] ?? null) === '') {
                        $line[$key] = null;
                    }
                }
                $attributes = array_merge(collect($line)->only([
                    'product_id', 'unit_id', 'expiry_date', 'manufacture_date',
                    'batch_cost', 'serial_numbers', 'quantity', 'unit_cost', 'sale_price', 'discount_limit_price',
                ])->all(), $pricing['items'][$index]);
                if ($original && (int) $original->product_id === (int) $line['product_id']) {
                    $original->update($attributes);
                    $keptIds[] = $original->id;
                } else {
                    $keptIds[] = $grn->items()->create($attributes)->id;
                }
            }
            $grn->items()->whereNotIn('id', $keptIds)->delete();

            // Create/update placeholder batches for draft GRNs
            foreach ($grn->items as $grnItem) {
                $product = $grnItem->product;
                if (! $product || $grnItem->sale_price === null) {
                    continue;
                }

                $baseQty = $product && $grnItem->unit_id
                    ? $this->units->toBaseUnit($product, (int) $grnItem->unit_id, (float) $grnItem->quantity)
                    : (float) $grnItem->quantity;

                $baseCost = $grnItem->batch_cost !== null && $baseQty > 0
                    ? round((float) $grnItem->batch_cost / $baseQty, 6) : null;
                $discountLimit = $grnItem->discount_limit_price;
                $minimum = $grnItem->min_sale_price_entered ? $grnItem->min_sale_price : null;

                // Check if this item already has a placeholder batch
                $existingBatch = $grnItem->stock_batch_id ? StockBatch::find($grnItem->stock_batch_id) : null;

                if ($product->is_batch_tracked) {
                    if ($existingBatch && $existingBatch->notes === 'Draft GRN - quantity not yet confirmed') {
                        // Update existing placeholder batch
                        $this->batches->updateFromGrn($existingBatch, [
                            'received_quantity' => 0,
                            'batch_cost' => $baseCost,
                            'sale_price' => (float) $grnItem->sale_price,
                            'discount_limit_price' => $discountLimit,
                            'min_sale_price' => $minimum,
                            'manufacture_date' => $grnItem->manufacture_date?->toDateString(),
                            'expiry_date' => $grnItem->expiry_date?->toDateString(),
                            'notes' => 'Draft GRN - quantity not yet confirmed',
                        ]);
                    } else {
                        // Create new placeholder batch
                        $batch = $this->batches->createFromGrn([
                            'branch_id' => $grn->branch_id,
                            'product_id' => $grnItem->product_id,
                            'manufacture_date' => $grnItem->manufacture_date?->toDateString(),
                            'expiry_date' => $grnItem->expiry_date?->toDateString(),
                            'received_quantity' => 0,
                            'batch_cost' => $baseCost,
                            'sale_price' => (float) $grnItem->sale_price,
                            'discount_limit_price' => $discountLimit,
                            'min_sale_price' => $minimum,
                            'grn_item_id' => $grnItem->id,
                            'grn_id' => $grn->id,
                            'notes' => 'Draft GRN - quantity not yet confirmed',
                        ]);
                        $grnItem->update(['stock_batch_id' => $batch->id]);
                    }
                } else {
                    // Non-batch tracked products
                    if ($existingBatch && $existingBatch->notes === 'Draft GRN - quantity not yet confirmed') {
                        $this->batches->updateFromGrn($existingBatch, [
                            'received_quantity' => 0,
                            'batch_cost' => $baseCost,
                            'sale_price' => (float) $grnItem->sale_price,
                            'discount_limit_price' => $discountLimit,
                            'min_sale_price' => $minimum,
                            'notes' => 'Draft GRN - quantity not yet confirmed',
                        ]);
                    } else {
                        $batch = $this->batches->upsertUnifiedFromGrn([
                            'branch_id' => $grn->branch_id,
                            'product_id' => $grnItem->product_id,
                            'received_quantity' => 0,
                            'batch_cost' => $baseCost,
                            'sale_price' => (float) $grnItem->sale_price,
                            'discount_limit_price' => $discountLimit,
                            'min_sale_price' => $minimum,
                            'grn_item_id' => $grnItem->id,
                            'grn_id' => $grn->id,
                            'notes' => 'Draft GRN - quantity not yet confirmed',
                        ]);
                        $grnItem->update(['stock_batch_id' => $batch->id]);
                    }
                }
            }

            AuditLog::record('grn.updated', $grn, [
                'grn_number' => $grn->grn_number,
                'items_count' => count($lines),
            ]);

            return $grn->fresh();
        });
    }

    /**
     * Confirm a draft GRN: records all stock movements and creates the lots
     * that now own the received stock's pricing.
     *
     * Every confirmed line creates one lot — serials on the line or not —
     * and the lot carries the price we intend to sell at (`sale_price`),
     * how low a cashier may go on their own (`discount_limit_price`)
     * and what a unit of it really cost (`cost_total`, per base unit). A line without a
     * `sale_price` is rejected: the lot, not the product, is the source of
     * truth for what a consignment sells at, and an unpriced lot is
     * unsellable at the POS until a later receipt prices it.
     */
    public function confirm(Grn $grn, int $confirmedByUserId): Grn
    {
        return DB::transaction(function () use ($grn, $confirmedByUserId) {
            $locked = Grn::query()->lockForUpdate()->findOrFail($grn->id);
            $grn->setRawAttributes($locked->getAttributes(), true)->unsetRelations();
            if (! $grn->isDraft()) {
                throw new \InvalidArgumentException('Only draft GRNs can be confirmed.');
            }
            // A GRN against a purchase order can only post its receipt once that
            // order has itself been confirmed (PurchaseOrderService::confirm()) —
            // a still-draft PO may hold nothing but unreviewed Vellix AI
            // quantities, and a cancelled one is dead. See PurchaseOrder::isReceivable().
            if ($grn->purchase_order_id) {
                $po = PurchaseOrder::find($grn->purchase_order_id);
                if ($po && ! $po->isReceivable()) {
                    throw new \InvalidArgumentException(
                        "Purchase order {$po->po_number} is {$po->status?->name} and cannot be received — only a confirmed, sent or partially received order can be received via GRN."
                    );
                }
            }

            $grn->load([
                'items.product:id,name,sku,base_unit_id,is_batch_tracked,is_serial_tracked,is_expiry_tracked,markup_percentage',
                'branch:id,name',
            ]);

            // Recompute on confirm; saved draft totals or client-supplied amounts
            // never determine the ledger or inventory valuation. A Cost Price
            // typed in while the workspace allowed it still stands: it is what
            // the draft has shown ever since.
            $pricing = $this->price(array_merge($grn->toArray(), ['expenses' => $grn->expenses ?? []]), $grn->items->toArray());
            $grn->fill($pricing['header']);
            foreach ($grn->items as $index => $item) {
                $item->fill($pricing['items'][$index]);
            }

            $itemSummaries = [];
            $totalCost = (float) $grn->total_cost;
            $this->supplierAdjustmentAmount([
                'supplier_adjustment_amount' => $grn->supplier_adjustment_amount,
                'supplier_adjustment_reason' => $grn->supplier_adjustment_reason,
                'supplier_adjustment_other_reason' => $grn->supplier_adjustment_other_reason,
            ], $grn->total_cost);
            $supplierPayable = $grn->supplierPayableCents() / 100;
            $creditCents = app(GrnPrnCreditService::class)->apply($grn);
            $grnPayments = app(GrnPaymentService::class)->allocationsForConfirmation($grn, $creditCents);
            $settledAtReceipt = app(GrnPaymentService::class)->settledAmount($grnPayments);
            $receivedByProductId = [];

            foreach ($grn->items as $item) {
                BranchStock::withoutGlobalScope(BranchScope::class)
                    ->where('branch_id', $grn->branch_id)->where('product_id', $item->product_id)
                    ->lockForUpdate()->first();
                $productName = $item->product?->name ?? "Product#{$item->product_id}";
                $product = $item->product;

                $baseQty = $product && $item->unit_id
                    ? $this->units->toBaseUnit($product, (int) $item->unit_id, (float) $item->quantity)
                    : (float) $item->quantity;

                $purchaseCost = app(CostTracking::class)->validateReceipt($item->batch_cost ?? $item->unit_cost ?? $item->cost_override);
                $baseCost = $purchaseCost !== null && $baseQty > 0
                    ? round((float) $item->cost_total / $baseQty, 6) : null;
                $discountLimit = $item->discount_limit_price === null ? null : (float) $item->discount_limit_price;
                // Only a minimum entered goes on the lot; one worked out from
                // the cost is worked out again there, from its cost now.
                $minimum = $item->min_sale_price_entered && $item->min_sale_price !== null ? (float) $item->min_sale_price : null;

                // The lot, not the product, is the price source of truth: a
                // lot with no sale price on file is unsellable at the POS
                // until a later receipt prices it. Refuse to create one — the
                // operator must price the line before the GRN can be
                // confirmed.
                if ($item->sale_price === null || (float) $item->sale_price <= 0) {
                    throw StockReferenceException::lot(
                        $item->product_id,
                        "Product {$productName}: no sale price on file — set a selling price on this GRN line before confirming.",
                    );
                }

                $isBatchTracked = (bool) ($product?->is_batch_tracked ?? false);

                // Check if this item already has a placeholder batch from draft
                $existingBatch = $item->stock_batch_id ? StockBatch::find($item->stock_batch_id) : null;

                // Batch-tracked products keep per-receipt lots with individual
                // manufacture/expiry dates and pricing; non-batch products are a
                // single unified pool — upsert one lot and overwrite its price.
                if ($isBatchTracked) {
                    // Update existing placeholder batch or create new one
                    if ($existingBatch && $existingBatch->notes === 'Draft GRN - quantity not yet confirmed') {
                        $batch = $this->batches->updateFromGrn($existingBatch, [
                            'received_quantity' => $baseQty,
                            'batch_cost' => $baseCost,
                            'sale_price' => isset($item->sale_price) ? (float) $item->sale_price : null,
                            'discount_limit_price' => $discountLimit,
                            'min_sale_price' => $minimum,
                            'manufacture_date' => $item->manufacture_date?->toDateString(),
                            'expiry_date' => $item->expiry_date?->toDateString(),
                            'notes' => null,
                        ]);
                    } else {
                        $batch = $this->batches->createFromGrn([
                            'branch_id' => $grn->branch_id,
                            'product_id' => $item->product_id,
                            'manufacture_date' => $item->manufacture_date?->toDateString(),
                            'expiry_date' => $item->expiry_date?->toDateString(),
                            'received_quantity' => $baseQty,
                            'batch_cost' => $baseCost,
                            'sale_price' => isset($item->sale_price) ? (float) $item->sale_price : null,
                            'discount_limit_price' => $discountLimit,
                            'min_sale_price' => $minimum,
                            'grn_item_id' => $item->id,
                            'grn_id' => $grn->id,
                            'notes' => null,
                        ]);
                    }
                } else {
                    // Update existing placeholder batch or create new one
                    if ($existingBatch && $existingBatch->notes === 'Draft GRN - quantity not yet confirmed') {
                        $batch = $this->batches->updateFromGrn($existingBatch, [
                            'received_quantity' => $baseQty,
                            'batch_cost' => $baseCost,
                            'sale_price' => isset($item->sale_price) ? (float) $item->sale_price : null,
                            'discount_limit_price' => $discountLimit,
                            'min_sale_price' => $minimum,
                            'notes' => null,
                        ]);
                    } else {
                        $batch = $this->batches->upsertUnifiedFromGrn([
                            'branch_id' => $grn->branch_id,
                            'product_id' => $item->product_id,
                            'received_quantity' => $baseQty,
                            'batch_cost' => $baseCost,
                            'sale_price' => isset($item->sale_price) ? (float) $item->sale_price : null,
                            'discount_limit_price' => $discountLimit,
                            'min_sale_price' => $minimum,
                            'grn_item_id' => $item->id,
                            'grn_id' => $grn->id,
                        ]);
                    }
                }

                $stockBatchId = $batch->id;
                $item->update(['stock_batch_id' => $stockBatchId]);

                // A line that actually carries serial numbers must carry one
                // per unit — each unit is a discrete serial. Blank means this
                // consignment simply isn't serialized (data-driven, no mode) —
                // EXCEPT for products flagged serial-tracked, where every
                // unit must be named: the flag declares the intent to capture
                // serials, so a receipt without them is refused.
                $serialNumbers = SerialInput::numbers($item->serial_numbers);
                $createdSerialIds = null;
                if ($serialNumbers !== []) {
                    $serialCount = count($serialNumbers);
                    if (abs($serialCount - $baseQty) > 0.0001) {
                        throw StockReferenceException::serial(
                            $item->product_id,
                            "Product {$productName}: expected {$baseQty} serial number(s) but received {$serialCount}",
                        );
                    }

                    $createdSerials = $this->serials->createFromGrn(
                        productId: $item->product_id,
                        stockBatchId: $stockBatchId,
                        branchId: $grn->branch_id,
                        serialNumbers: $serialNumbers,
                    );
                    $createdSerialIds = array_map(fn ($s) => $s->id, $createdSerials);
                } elseif ($product?->is_serial_tracked) {
                    throw StockReferenceException::serial(
                        $item->product_id,
                        "Product {$productName}: expected {$baseQty} serial number(s) but received 0",
                    );
                }

                // The same strict rule for expiry: a batch-tracked, expiry-tracked
                // product declares that FEFO picking needs a date on every receipt,
                // so a line without one is refused. Non-batch or non-expiry products
                // have no expiry field at all and sell from the unified pool / FIFO.
                if ($product?->is_batch_tracked && $product?->is_expiry_tracked && ! $item->expiry_date) {
                    throw StockReferenceException::expiry(
                        $item->product_id,
                        "Product {$productName}: expected an expiry date but received none — set the expiry date on this GRN line before confirming.",
                    );
                }

                $movement = $this->stock->record(
                    branchId: $grn->branch_id,
                    productId: $item->product_id,
                    movementTypeCode: MovementType::PURCHASE,
                    quantityChange: $baseQty,
                    unitCost: $baseCost,
                    referenceType: $grn,
                    referenceNumber: $grn->grn_number,
                    productName: $productName,
                    branchName: $grn->branch?->name,
                    stockBatchId: $stockBatchId,
                );

                if ($createdSerialIds) {
                    $this->serials->linkToMovement($movement, $createdSerialIds);
                }

                $receivedByProductId[$item->product_id] = ($receivedByProductId[$item->product_id] ?? 0) + $baseQty;

                $summary = [
                    'product' => $productName,
                    'qty' => (float) $item->quantity,
                    'batch' => $batch->internal_batch_number,
                    'sale_price' => isset($item->sale_price) ? (float) $item->sale_price : null,
                    'free_quantity' => (float) $item->free_quantity,
                    'discounts' => $item->discounts,
                    'net_total' => $item->net_total,
                    'bill_discount_total' => $item->bill_discount_total,
                    'cost_price' => $item->effective_unit_cost,
                    'cost_price_entered' => $item->cost_override !== null,
                    'min_sale_price' => $item->min_sale_price,
                    'min_sale_price_entered' => (bool) $item->min_sale_price_entered,
                    'discount_limit_price' => $item->discount_limit_price,
                ];

                $itemSummaries[] = $summary;

                // What this receipt charged and sells for is where the next GRN
                // for the product starts from. The Max. Discount stays as the
                // product form set it.
                if ($this->priceSettings->costCalculated()) {
                    app(SupplierPricing::class)->recordReceipt((int) $item->product_id, $item->batch_cost ?? $item->unit_cost, $item->sale_price);
                }
            }

            if ($grn->supplier_id && $supplierPayable > 0) {
                $supplier = Supplier::findOrFail($grn->supplier_id);

                // Paid tenders reduce the exposure at receipt; an issued
                // cheque remains outstanding until it is cleared.
                $newExposure = $supplierPayable - $settledAtReceipt;
                if ($this->suppliers->isOverLimit($supplier, $newExposure)) {
                    throw new CreditLimitExceededException(sprintf(
                        'Receiving this GRN would take %s to Rs. %s owed, over their credit limit of Rs. %s.',
                        $supplier->name,
                        number_format((float) $supplier->outstanding_balance + $newExposure, 2),
                        number_format((float) $supplier->credit_limit, 2),
                    ));
                }

                $this->suppliers->debit($supplier, $supplierPayable, $grn, "GRN {$grn->grn_number} received");
            }

            if ($grn->purchase_order_id) {
                $this->purchaseOrders->applyGrnReceipt(PurchaseOrder::findOrFail($grn->purchase_order_id), $receivedByProductId);
            }

            $grn->update([
                'grn_status_id' => GrnStatus::CONFIRMED,
                'confirmed_by' => $confirmedByUserId,
                'confirmed_at' => now(),
            ]);
            app(GrnPaymentService::class)->createForConfirmedGrn($grn, $grnPayments);

            AuditLog::record('grn.confirmed', $grn, [
                'grn_number' => $grn->grn_number,
                'branch' => $grn->branch?->name,
                'items_count' => $grn->items->count(),
                'items' => $itemSummaries,
                'discounts' => $grn->discounts,
                'expenses' => $grn->expenses,
                'free_goods_allocation' => $grn->free_goods_allocation,
                'net_total' => $grn->net_total,
                'supplier_debit' => $supplierPayable,
                'supplier_adjustment_reason' => $grn->supplier_adjustment_reason,
                'supplier_adjustment_other_reason' => $grn->supplier_adjustment_other_reason,
                'supplier_adjustment_amount' => $grn->supplier_adjustment_amount,
                'supplier_payable' => $supplierPayable,
            ]);

            return $grn;
        });
    }

    /**
     * Delete a GRN (admin-only).
     * Reverses stock if the GRN was confirmed; always sets status to Deleted.
     * Does not physically remove the record — the row remains visible in the table.
     */
    public function delete(Grn $grn, int $deletedByUserId): void
    {
        DB::transaction(function () use ($grn, $deletedByUserId) {
            $locked = Grn::query()->lockForUpdate()->findOrFail($grn->id);
            $grn->setRawAttributes($locked->getAttributes(), true)->unsetRelations();
            if ($grn->isDeleted()) {
                throw new \InvalidArgumentException('GRN is already deleted.');
            }

            $stockReversed = $grn->isConfirmed();

            if ($stockReversed) {
                app(GrnPrnCreditService::class)->release($grn);
                $grn->load([
                    'items.product:id,name,base_unit_id',
                    'items.stockBatch',
                    'branch:id,name',
                ]);

                // Older confirmed GRNs have no pricing snapshot. Preserve their
                // original debit; new receipts reverse the exact discounted debit.
                $totalCost = $grn->total_cost !== null ? $grn->supplierPayableCents() / 100 : 0.0;

                foreach ($grn->items as $item) {
                    $baseQty = $item->product && $item->unit_id
                        ? $this->units->toBaseUnit($item->product, (int) $item->unit_id, (float) $item->quantity)
                        : (float) $item->quantity;

                    // What the line put into stock. Receipts from before it
                    // was kept apart were always worth what was owed for them.
                    $stockValue = $item->cost_total ?? $item->net_total;

                    // Reverse batch available_quantity when batch-tracked.
                    if ($item->stockBatch) {
                        if ($grn->total_cost !== null) {
                            $this->batches->reverseReceipt($item->stockBatch, $baseQty,
                                $stockValue === null ? null : (float) $stockValue);
                        } else {
                            $this->batches->consume($item->stockBatch, $baseQty);
                        }
                    }

                    $this->stock->record(
                        branchId: $grn->branch_id,
                        productId: $item->product_id,
                        movementTypeCode: MovementType::GRN_REVERSAL,
                        quantityChange: -$baseQty,
                        unitCost: $item->bill_discount_total !== null
                            ? ($stockValue === null ? null : round((float) $stockValue / $baseQty, 6))
                            : (isset($item->unit_cost) ? (float) $item->unit_cost : null),
                        referenceType: $grn,
                        referenceNumber: $grn->grn_number,
                        note: "Admin deletion reversal of GRN {$grn->grn_number}",
                        productName: $item->product?->name ?? "Product#{$item->product_id}",
                        branchName: $grn->branch?->name,
                        stockBatchId: $item->stock_batch_id,
                    );

                    if ($grn->total_cost === null && isset($item->unit_cost) && $item->unit_cost !== null) {
                        $totalCost += (float) $item->unit_cost * (float) $item->quantity;
                    }
                }

                if ($grn->supplier_id && $totalCost > 0) {
                    $this->suppliers->credit(
                        Supplier::findOrFail($grn->supplier_id),
                        $totalCost,
                        $grn,
                        "Reversal of GRN {$grn->grn_number} deletion",
                    );
                }
            } else {
                $grn->load('branch:id,name');
            }

            AuditLog::record('grn.deleted', $grn, [
                'grn_number' => $grn->grn_number,
                'branch' => $grn->branch?->name,
                'previous_status' => $grn->grnStatus?->name ?? 'unknown',
                'items_count' => $grn->items->count(),
                'stock_reversed' => $stockReversed,
            ], $deletedByUserId);

            // Set status to Deleted and stamp the deletion audit columns.
            // The record is NOT physically removed — it stays visible in the table.
            $grn->grn_status_id = GrnStatus::DELETED;
            $grn->deleted_by = $deletedByUserId;
            $grn->deleted_at = now();
            $grn->saveQuietly();
        });
    }

    /** Why a product cannot be received from a supplier; $owner is null when it has none. */
    public static function wrongSupplierMessage(string $product, ?string $owner, string $supplier): string
    {
        return $owner === null
            ? sprintf('"%s" has no supplier set, so it cannot be received from %s. Add it under Suppliers → %s → Add products first.', $product, $supplier, $supplier)
            : sprintf('"%s" is bought from %s, not %s. Choose %s for this GRN, or add the goods from %s as a separate product.', $product, $owner, $supplier, $owner, $supplier);
    }

    /**
     * A product has one supplier: a receipt from a supplier never takes
     * another supplier's. The same goods from this supplier are a separate
     * product. With $ownOnly — what the GRN screen asks — a product with no
     * supplier is refused too.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function assertSupplierProducts(?int $supplierId, array $lines, bool $ownOnly = false): void
    {
        $productIds = array_values(array_unique(array_filter(array_map(fn (array $line): int => (int) ($line['product_id'] ?? 0), array_values($lines)))));

        if (! $supplierId || $productIds === []) {
            return;
        }

        $others = Product::withTrashed()
            ->whereKey($productIds)
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->whereNotNull('supplier_id')->where('supplier_id', '!=', $supplierId))
                ->when($ownOnly, fn ($q) => $q->orWhereNull('supplier_id')))
            ->with('supplier:id,name')
            ->get(['id', 'name', 'supplier_id']);

        if ($others->isEmpty()) {
            return;
        }

        $supplier = Supplier::withTrashed()->whereKey($supplierId)->value('name');
        $first = $others->first();
        $index = array_search((int) $first->id, array_map(fn (array $line): int => (int) ($line['product_id'] ?? 0), array_values($lines)), true);

        $owner = $first->supplier_id ? $first->supplier?->name ?? 'another supplier' : null;

        throw ValidationException::withMessages(["items.{$index}.product_id" => self::wrongSupplierMessage($first->name, $owner, (string) $supplier)
            .($others->count() > 1 ? ' '.($others->count() - 1).' more line(s) have the same problem.' : '')]);
    }

    /**
     * The price levels typed on a receipt's lines must be in order before
     * anything is saved: Minimum Selling Price <= Cashier Discount Limit <=
     * Selling Price. A minimum worked out from the cost is checked as well, by
     * {@see price()}, once the cost is known.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function assertPriceLevels(array $lines): void
    {
        foreach (array_values($lines) as $index => $line) {
            $row = 'Line '.($index + 1);
            $limit = $this->blankToNull($line['discount_limit_price'] ?? null);
            $minimum = $this->enteredMinimum($line);
            $selling = $this->blankToNull($line['sale_price'] ?? null);
            $selling = is_numeric($selling) ? (float) $selling : null;

            foreach (['discount_limit_price' => [$limit, 'cashier discount limit'], 'min_sale_price' => [$minimum, 'minimum selling price']] as $field => [$value, $name]) {
                if ($value !== null && (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0 || (float) $value > 9999999999.99)) {
                    throw ValidationException::withMessages(["items.{$index}.{$field}" => "{$row}: the {$name} must be a valid amount."]);
                }
            }

            if ($limit !== null && $selling !== null && (float) $limit > $selling + 0.0001) {
                throw ValidationException::withMessages(["items.{$index}.discount_limit_price" => "{$row}: the cashier discount limit cannot be above the selling price."]);
            }

            if ($minimum !== null && $selling !== null && (float) $minimum > $selling + 0.0001) {
                throw ValidationException::withMessages(["items.{$index}.min_sale_price" => "{$row}: the minimum selling price cannot be above the selling price."]);
            }

            if ($minimum !== null && $limit !== null && (float) $limit < (float) $minimum - 0.0001) {
                throw ValidationException::withMessages(["items.{$index}.discount_limit_price" => "{$row}: the cashier discount limit cannot be below the minimum selling price."]);
            }
        }
    }

    /**
     * Prices a receipt's lines without saving anything, refusing what saving
     * them would refuse: a form calls this to show the problem on the form.
     *
     * @param  array<string, mixed>  $header
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function assertPricing(array $header, array $lines): void
    {
        $this->price($header, $lines);
    }

    /**
     * The Minimum Selling Price entered on a line, if any. A saved line says
     * whether its minimum was entered or worked out from its cost; a submitted
     * line only has one when it was entered.
     *
     * @param  array<string, mixed>  $line
     */
    private function enteredMinimum(array $line): mixed
    {
        if (array_key_exists('min_sale_price_entered', $line) && ! $line['min_sale_price_entered']) {
            return null;
        }

        return $this->blankToNull($line['min_sale_price'] ?? null);
    }

    private function price(array $header, array $lines): array
    {
        // Entered costs: the receipt as it was before calculated costs - free
        // goods stay on their own item and no price levels come with it.
        $calculated = $this->priceSettings->costCalculated();
        if (! $calculated) {
            $header['free_goods_allocation'] = GrnDiscountCalculator::FREE_GOODS_ITEM;
        }

        $lines = array_values($lines);
        // Entered costs keep a Last Price where they have one (PriceSettings::lastPrices()).
        $lastPrices = ! $calculated && $this->priceSettings->lastPrices();
        if ($calculated || $lastPrices) {
            $this->assertPriceLevels($lines);
        }

        if (! app(CostTracking::class)->enabled()) {
            if (! empty($header['discounts']) || collect($lines)->contains(fn (array $line): bool => ! empty($line['discounts']))) {
                throw ValidationException::withMessages([
                    'discounts' => 'Supplier discounts require purchase cost tracking to be enabled.',
                ]);
            }
            foreach ($lines as &$line) {
                $line['unit_cost'] = null;
                $line['batch_cost'] = null;
                $line['cost_override'] = null;
            }
            unset($line);
        } else {
            // A Cost Price is never typed over the calculated one.
            foreach ($lines as &$line) {
                $line['cost_override'] = null;
            }
            unset($line);
        }

        $pricing = $this->discounts->calculate($lines, $header['discounts'] ?? [], $header['free_goods_allocation'] ?? null, $header['expenses'] ?? []);

        $products = Product::withTrashed()
            ->whereKey(array_filter(array_column($lines, 'product_id')))
            ->get(['id', 'base_unit_id', 'markup_percentage'])
            ->keyBy('id');

        foreach ($pricing['items'] as $index => &$item) {
            $product = $products->get((int) ($lines[$index]['product_id'] ?? 0));
            $unitId = $lines[$index]['unit_id'] ?? null;
            // Selling prices are per base unit, whatever unit the goods came in.
            $factor = $product && $unitId ? $this->units->toBaseUnit($product, (int) $unitId, 1.0) : 1.0;
            $cost = $item['effective_unit_cost'] === null || $factor <= 0 ? null : $item['effective_unit_cost'] / $factor;

            if (! $calculated) {
                $item['markup_percentage'] = null;
                $item['min_sale_price'] = null;
                $item['min_sale_price_entered'] = false;
                // The Last Price, as entered: none is the Selling Price at the till.
                $limit = $lastPrices ? $this->blankToNull($lines[$index]['discount_limit_price'] ?? null) : null;
                $item['discount_limit_price'] = is_numeric($limit) ? round((float) $limit, 2) : null;

                continue;
            }

            $entered = $this->enteredMinimum($lines[$index]);
            $item['markup_percentage'] = $product?->markup_percentage;
            $item['min_sale_price_entered'] = $entered !== null;
            $item['min_sale_price'] = $entered !== null
                ? round((float) $entered, 2)
                : PriceLevels::minimumPrice($cost, $product?->markup_percentage);
            $this->assertLevelsInOrder($index, $lines[$index], $item['min_sale_price'], match (true) {
                $entered !== null => '',
                $product?->markup_percentage === null => ' (the Cost Price: the product has no markup)',
                default => ' (Cost Price + '.rtrim(rtrim(number_format((float) $product->markup_percentage, 2, '.', ''), '0'), '.').'% markup)',
            });
        }
        unset($item);

        return $pricing;
    }

    private function supplierAdjustmentAmount(array $header, mixed $netTotal): float
    {
        $value = $header['supplier_adjustment_amount'] ?? 0;
        if (! is_numeric($value) || (float) $value < 0 || abs((float) $value * 100 - round((float) $value * 100)) > 0.0001) {
            throw ValidationException::withMessages(['supplier_adjustment_amount' => 'Enter a valid adjustment amount with no more than two decimal places.']);
        }
        $amount = round((float) $value, 2);
        $reason = $header['supplier_adjustment_reason'] ?? null;
        if ($amount > 0 && ! in_array($reason, ['shortage', 'return', 'damage', 'other'], true)) {
            throw ValidationException::withMessages(['supplier_adjustment_reason' => 'Choose a reason for the supplier adjustment.']);
        }
        if ($amount > 0 && $reason === 'other' && blank($header['supplier_adjustment_other_reason'] ?? null)) {
            throw ValidationException::withMessages(['supplier_adjustment_other_reason' => 'Specify the other adjustment reason.']);
        }
        if ($amount > 0 && blank($header['supplier_id'] ?? null)) {
            throw ValidationException::withMessages(['supplier_adjustment_amount' => 'Choose a supplier before adding an adjustment.']);
        }
        if ($netTotal !== null && $amount > (float) $netTotal) {
            throw ValidationException::withMessages(['supplier_adjustment_amount' => 'The supplier adjustment cannot exceed the GRN amount.']);
        }

        return $amount;
    }

    /**
     * Minimum Selling Price <= Cashier Discount Limit <= Selling Price, with the
     * minimum the line will have: entered, or worked out from its cost.
     *
     * A product with no markup counts as 0%: its minimum is the Cost Price.
     *
     * @param  array<string, mixed>  $line
     * @param  string  $source  how the minimum was worked out, for the message; '' when it was entered
     */
    private function assertLevelsInOrder(int $index, array $line, ?float $minimum, string $source): void
    {
        $selling = $this->blankToNull($line['sale_price'] ?? null);
        if ($minimum === null || ! is_numeric($selling)) {
            return;
        }

        $row = 'Line '.($index + 1);
        $money = fn (float $value): string => number_format($value, 2);

        if ((float) $selling < $minimum - 0.0001) {
            throw ValidationException::withMessages(["items.{$index}.sale_price" => "{$row}: the selling price of {$money((float) $selling)} is below the minimum selling price of {$money($minimum)}{$source}. Raise the selling price, or enter a lower minimum selling price."]);
        }

        $limit = $this->blankToNull($line['discount_limit_price'] ?? null);
        if (is_numeric($limit) && (float) $limit < $minimum - 0.0001) {
            throw ValidationException::withMessages(["items.{$index}.discount_limit_price" => "{$row}: the cashier discount limit of {$money((float) $limit)} is below the minimum selling price of {$money($minimum)}{$source}."]);
        }
    }

    /**
     * The GRN Number: as typed (trimmed), else the next one issued. Unique in
     * the workspace, deleted GRNs included: stock and ledger lines still cite them.
     */
    private function grnNumber(mixed $typed, ?int $exceptId = null): string
    {
        $number = trim((string) $typed);
        $issued = $number === '';
        // Deleted GRNs stay on file (deleted_at), so a plain query covers them.
        $taken = fn (string $candidate): bool => Grn::query()->withoutGlobalScope(BranchScope::class)
            ->where('reference', $candidate)
            ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();

        if ($issued) {
            do {
                $number = $this->numbers->next('grn_reference');
            } while ($taken($number));

            return $number;
        }

        if (mb_strlen($number) > 100) {
            throw ValidationException::withMessages(['reference' => 'The GRN number can be at most 100 characters.']);
        }
        if ($taken($number)) {
            throw ValidationException::withMessages(['reference' => "GRN number {$number} is already used by another GRN. Leave it blank for the next free number."]);
        }

        return $number;
    }

    /** The day the goods were received: today unless given, never later than today. */
    private function grnDate(mixed $date): string
    {
        if (blank($date)) {
            return now()->toDateString();
        }

        try {
            $day = Carbon::parse((string) $date)->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['grn_date' => 'The GRN date is not a valid date.']);
        }
        if ($day->isAfter(now()->startOfDay())) {
            throw ValidationException::withMessages(['grn_date' => 'The GRN date cannot be in the future: use today or an earlier day.']);
        }

        return $day->toDateString();
    }

    private function blankToNull(mixed $value): mixed
    {
        return is_string($value) && trim($value) === '' ? null : $value;
    }
}
