<?php

namespace App\Services;

use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Master Control stock-seeding action: gives every product that already has
 * a priced, active lot ~100 more units at that same
 * price, without a real GRN receipt. Test/demo tooling only — the resulting
 * stock movement is tagged `adjustment` so it reads clearly on the Bin Card,
 * and serial-tracked products get one freshly minted ProductSerial per unit
 * so the lot stays internally consistent.
 */
class StockSeederService
{
    public function __construct(
        private readonly BatchService $batches,
        private readonly SerialService $serials,
        private readonly StockMovementService $movements,
    ) {}

    /**
     * @return array{products: int, units: int}
     */
    public function seedPricedBatches(int $unitsPerProduct = 100): array
    {
        return DB::transaction(function () use ($unitsPerProduct): array {
            $productsTouched = 0;
            $unitsAdded = 0;

            Product::query()
                ->whereHas('lots', fn ($q) => $q->active()->whereNotNull('sale_price')->where('sale_price', '>', 0))
                ->chunkById(100, function ($products) use ($unitsPerProduct, &$productsTouched, &$unitsAdded): void {
                    foreach ($products as $product) {
                        $batch = $product->lots()
                            ->active()
                            ->whereNotNull('sale_price')
                            ->where('sale_price', '>', 0)
                            ->latest('created_at')
                            ->first();

                        if (! $batch) {
                            continue;
                        }

                        $this->seedBatch($product, $batch, $unitsPerProduct);

                        $productsTouched++;
                        $unitsAdded += $unitsPerProduct;
                    }
                });

            return ['products' => $productsTouched, 'units' => $unitsAdded];
        });
    }

    private function seedBatch(Product $product, StockBatch $batch, int $units): void
    {
        $this->batches->receiveMore($batch, $units);

        $movement = $this->movements->record(
            branchId: $batch->branch_id,
            productId: $product->id,
            movementTypeCode: MovementType::ADJUSTMENT,
            quantityChange: (float) $units,
            unitCost: $batch->batch_cost !== null ? (float) $batch->batch_cost : null,
            referenceNumber: 'SEED-'.now()->format('YmdHis'),
            note: sprintf('Seeded %d stock units via Master Control at the lot\'s existing price (Rs. %s).', $units, $batch->sale_price),
            productName: $product->name,
            stockBatchId: $batch->id,
        );

        if (! $product->is_serial_tracked) {
            return;
        }

        $serialNumbers = [];
        for ($i = 1; $i <= $units; $i++) {
            $serialNumbers[] = 'SEED-'.$product->sku.'-'.Str::upper(Str::random(6));
        }

        $created = $this->serials->createFromGrn(
            productId: $product->id,
            stockBatchId: $batch->id,
            branchId: $batch->branch_id,
            serialNumbers: $serialNumbers,
        );

        $this->serials->linkToMovement($movement, array_map(fn ($serial) => $serial->id, $created));
    }
}
