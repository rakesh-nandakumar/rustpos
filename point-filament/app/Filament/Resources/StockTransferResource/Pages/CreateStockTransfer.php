<?php

namespace App\Filament\Resources\StockTransferResource\Pages;

use App\Exceptions\InsufficientStockException;
use App\Filament\Resources\Concerns\ReportsStockShortfall;
use App\Filament\Resources\StockTransferResource;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductUnit;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Inventory\StockTransfer;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Scopes\BranchScope;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use App\Services\DocumentNumberService;
use App\Services\Inventory\BatchService;
use App\Services\Inventory\SerialService;
use App\Services\StockMovementService;
use App\Support\SerialInput;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Renderless;

class CreateStockTransfer extends CreateRecord
{
    use ReportsStockShortfall;

    protected static string $resource = StockTransferResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function handleRecordCreation(array $data): StockTransfer
    {
        $direction = $data['direction'] ?? 'outward';

        abort_unless(StockTransferResource::canTransfer($direction, $data['transfer_type'] ?? 'internal'), 403);

        if ($direction === 'inward') {
            return $this->handleInwardTransfer($data);
        }

        // Outward transfer (existing logic)
        // If tenant has only one branch and from_branch_id is not provided, use the single branch
        if (empty($data['from_branch_id']) && app(CurrentContext::class)->branches()->count() === 1) {
            $data['from_branch_id'] = app(CurrentContext::class)->branches()->first()->id;
        }

        StockTransferResource::assertSourceBranchAccessible((int) $data['from_branch_id']);
        if (($data['items'] ?? []) === [] && ! blank($data['product_id'] ?? null)) {
            $data['items'] = [[
                'product_id' => $data['product_id'],
                'stock_batch_id' => $data['stock_batch_id'] ?? null,
                'serial_ids' => $data['serial_ids'] ?? [],
                'quantity' => $data['quantity'] ?? null,
            ]];
        }
        $items = array_values((array) ($data['items'] ?? []));
        $this->validateTransferItems($data, $items);

        try {
            $transfers = StockTransferResource::applyMany($data);
        } catch (InsufficientStockException $e) {
            throw static::stockShortfall($e, 'data.items');
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['data.items' => $e->getMessage()]);
        }

        foreach ($transfers as $transfer) {
            AuditLog::record('stock_transfer.created', $transfer, [
                'direction' => $transfer->direction,
                'transfer_type' => $transfer->transfer_type,
                'from' => $transfer->fromBranch?->name,
                'to' => $transfer->isInternal() ? $transfer->toBranch?->name : $transfer->to_external_name,
                'product' => $transfer->product?->name,
                'quantity' => $transfer->quantity,
                'note' => $transfer->note,
            ]);
        }

        return $transfers[0];
    }

    /**
     * Handle inward transfer creation.
     *
     * @param  array<string, mixed>  $data
     */
    private function handleInwardTransfer(array $data): StockTransfer
    {
        $transferType = $data['transfer_type'] ?? 'internal';

        if ($transferType === 'internal') {
            return $this->handleInwardInternal($data);
        }

        return $this->handleInwardExternal($data);
    }

    /**
     * Handle inward internal transfer (receive from another branch).
     *
     * @param  array<string, mixed>  $data
     */
    private function handleInwardInternal(array $data): StockTransfer
    {
        StockTransferResource::assertSourceBranchAccessible((int) $data['from_branch_id']);

        if (($data['items'] ?? []) === [] && ! blank($data['product_id'] ?? null)) {
            $data['items'] = [[
                'product_id' => $data['product_id'],
                'stock_batch_id' => $data['stock_batch_id'] ?? null,
                'serial_ids' => $data['serial_ids'] ?? [],
                'quantity' => $data['quantity'] ?? null,
            ]];
        }
        $items = array_values((array) ($data['items'] ?? []));
        $this->validateTransferItems($data, $items);

        return DB::transaction(function () use ($data, $items) {
            $toBranchId = (int) ($data['to_branch_id'] ?? app(CurrentContext::class)->branchId());
            $fromBranchId = (int) $data['from_branch_id'];

            $transfers = [];
            foreach ($items as $item) {
                $serialIds = SerialInput::ids($item['serial_ids'] ?? []);
                $quantity = $serialIds !== [] ? (float) count($serialIds) : (float) ($item['quantity'] ?? 0);
                $stockBatchId = isset($item['stock_batch_id']) ? (int) $item['stock_batch_id'] : null;

                $transfer = StockTransfer::create([
                    'direction' => 'inward',
                    'transfer_type' => 'internal',
                    'from_branch_id' => $fromBranchId,
                    'to_branch_id' => $toBranchId,
                    'product_id' => (int) ($item['product_id'] ?? 0),
                    'unit_id' => null,
                    'reason_id' => $data['reason_id'] ?? null,
                    'quantity' => $quantity,
                    'stock_batch_id' => $stockBatchId,
                    'serial_ids' => $serialIds ?: null,
                    'note' => $data['note'] ?? null,
                    'received_at' => now(),
                    'received_by' => auth()->id(),
                ]);

                $transferNumber = 'TRF-'.date('Y').'-'.str_pad((string) $transfer->id, 5, '0', STR_PAD_LEFT);

                // Transfer lot portion if batch exists - create new lot for inward transfers
                $newBatchId = null;
                if ($stockBatchId) {
                    $sourceBatch = StockBatch::withoutGlobalScope(BranchScope::class)
                        ->find($stockBatchId);

                    if ($sourceBatch) {
                        // Reduce source batch quantity
                        app(BatchService::class)->consume($sourceBatch, $quantity);

                        // Create new lot at destination
                        $newBatch = StockBatch::create([
                            'branch_id' => $toBranchId,
                            'product_id' => $sourceBatch->product_id,
                            'internal_batch_number' => app(DocumentNumberService::class)->next('batch'),
                            'manufacture_date' => $sourceBatch->manufacture_date,
                            'expiry_date' => $sourceBatch->expiry_date,
                            'received_quantity' => $quantity,
                            'available_quantity' => $quantity,
                            'reserved_quantity' => 0,
                            'damaged_quantity' => 0,
                            'batch_cost' => $sourceBatch->batch_cost,
                            'sale_price' => $sourceBatch->sale_price,
                            'discount_limit_price' => $sourceBatch->discount_limit_price,
                            'min_sale_price' => $sourceBatch->min_sale_price,
                            'grn_item_id' => $sourceBatch->grn_item_id,
                            'grn_id' => $sourceBatch->grn_id,
                            'status_id' => $sourceBatch->status_id,
                            'notes' => 'Received via inward transfer',
                            'created_by' => auth()->id(),
                        ]);
                        $newBatchId = $newBatch->id;
                    }
                }
                $transfer->update(['destination_stock_batch_id' => $newBatchId]);

                // Record TRANSFER_IN at current branch (stock increases)
                app(StockMovementService::class)->record(
                    branchId: $toBranchId,
                    productId: (int) ($item['product_id'] ?? 0),
                    movementTypeCode: MovementType::TRANSFER_IN,
                    quantityChange: $quantity,
                    referenceType: $transfer,
                    referenceNumber: $transferNumber,
                    note: $data['note'] ?? null,
                    stockBatchId: $newBatchId ?? $stockBatchId,
                );

                // Record TRANSFER_OUT at source branch (stock decreases)
                app(StockMovementService::class)->record(
                    branchId: $fromBranchId,
                    productId: (int) ($item['product_id'] ?? 0),
                    movementTypeCode: MovementType::TRANSFER_OUT,
                    quantityChange: -$quantity,
                    referenceType: $transfer,
                    referenceNumber: $transferNumber,
                    note: $data['note'] ?? null,
                    stockBatchId: $stockBatchId,
                );

                // Transfer serials if any
                if ($serialIds) {
                    app(SerialService::class)->transfer($serialIds, $toBranchId);
                }

                AuditLog::record('stock_transfer.inward_internal', $transfer, [
                    'from' => $fromBranchId,
                    'to' => $toBranchId,
                    'product' => $item['product_id'],
                    'quantity' => $quantity,
                    'note' => $data['note'] ?? null,
                ]);

                $transfers[] = $transfer;
            }

            return $transfers[0];
        });
    }

    /**
     * Handle inward external transfer (receive from external source).
     *
     * @param  array<string, mixed>  $data
     */
    private function handleInwardExternal(array $data): StockTransfer
    {
        $toBranchId = (int) ($data['to_branch_id'] ?? app(CurrentContext::class)->branchId());
        StockTransferResource::assertSourceBranchAccessible($toBranchId);

        if (($data['items'] ?? []) === [] && ! blank($data['product_id'] ?? null)) {
            $data['items'] = [[
                'product_id' => $data['product_id'],
                'stock_batch_id' => $data['stock_batch_id'] ?? null,
                'serial_ids' => $data['serial_ids'] ?? [],
                'quantity' => $data['quantity'] ?? null,
            ]];
        }
        $items = array_values((array) ($data['items'] ?? []));
        $this->validateTransferItems($data, $items);

        try {
            $transfers = StockTransferResource::applyInwardExternal($data);
        } catch (InsufficientStockException $e) {
            throw static::stockShortfall($e, 'data.items');
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['data.items' => $e->getMessage()]);
        }

        foreach ($transfers as $transfer) {
            AuditLog::record('stock_transfer.inward_external', $transfer, [
                'from' => $transfer->from_external_name,
                'to' => $transfer->toBranch?->name,
                'product' => $transfer->product?->name,
                'quantity' => $transfer->quantity,
                'note' => $transfer->note,
            ]);
        }

        return $transfers[0];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $items
     */
    private function validateTransferItems(array $data, array $items): void
    {
        if ($items === []) {
            throw ValidationException::withMessages(['data.items' => 'Add at least one product to the stock transfer.']);
        }

        $productIds = array_map(fn (array $item): int => (int) ($item['product_id'] ?? 0), $items);
        if (count(array_unique(array_filter($productIds))) !== count(array_filter($productIds))) {
            throw ValidationException::withMessages(['data.items' => 'Add each product only once. Change its quantity or serial selection instead.']);
        }

        foreach ($items as $index => $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $product = Product::where('is_active', true)->find($productId);
            if (! $product) {
                throw ValidationException::withMessages(["data.items.$index.product_id" => 'Choose an active product.']);
            }

            $serialIds = SerialInput::ids($item['serial_ids'] ?? []);
            if (($data['direction'] ?? 'outward') === 'inward' && ($data['transfer_type'] ?? 'internal') === 'external' && $product->is_serial_tracked) {
                $numbers = collect(preg_split('/[\r\n,]+/', (string) ($item['serial_numbers'] ?? '')) ?: [])
                    ->map(fn ($number) => trim($number))->filter()->values();
                if ($numbers->isEmpty() || $numbers->unique()->count() !== $numbers->count()) {
                    throw ValidationException::withMessages(["data.items.$index.serial_numbers" => 'Enter a unique serial number for each received unit.']);
                }
                if (ProductSerial::where('product_id', $productId)->whereIn('serial_number', $numbers)->exists()) {
                    throw ValidationException::withMessages(["data.items.$index.serial_numbers" => 'A serial number already exists for this product.']);
                }
                continue;
            }
            if ($serialIds !== []) {
                $available = ProductSerial::withoutGlobalScope(BranchScope::class)
                    ->where('product_id', $productId)
                    ->where('branch_id', (int) ($data['from_branch_id'] ?? app(CurrentContext::class)->branchId()))
                    ->whereIn('id', $serialIds)
                    ->where('status_id', Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE))
                    ->count();
                if ($available !== count($serialIds)) {
                    throw ValidationException::withMessages(["data.items.$index.serial_ids" => 'Every picked serial must be available at the source branch.']);
                }
            } else {
                $quantity = (float) ($item['quantity'] ?? 0);
                $batchId = (int) ($item['stock_batch_id'] ?? 0);
                $batch = StockBatch::withoutGlobalScope(BranchScope::class)
                    ->notDeactivated()
                    ->whereKey($batchId)
                    ->where('product_id', $productId)
                    ->where('branch_id', (int) ($data['from_branch_id'] ?? app(CurrentContext::class)->branchId()))
                    ->first();
                if (! $batch) {
                    throw ValidationException::withMessages(["data.items.$index.stock_batch_id" => 'Choose an active lot at the source branch.']);
                }
                if ($quantity < 0.01 || $quantity > 1000000) {
                    throw ValidationException::withMessages(["data.items.$index.quantity" => 'Quantity must be between 0.01 and 1,000,000.']);
                }
            }
        }
    }

    #[Renderless]
    public function stockTransferCatalogue(?int $branchId = null): array
    {
        if (! StockTransferResource::canCreate()) {
            abort(403);
        }

        $units = UnitOfMeasure::query()->get(['id', 'name', 'code']);
        $rows = Product::query()->with('baseUnit')->where('is_active', true)->orderBy('name')->get();

        $codes = [];
        foreach (array_chunk($rows->pluck('id')->all(), 1000) as $chunk) {
            ProductUnit::query()->whereIn('product_id', $chunk)->whereNotNull('barcode')->where('conversion_factor', '>', 0)
                ->get(['product_id', 'barcode', 'conversion_factor', 'unit_id'])
                ->each(function (object $unit) use (&$codes) {
                    $codes[(int) $unit->product_id][] = [
                        'code' => (string) $unit->barcode,
                        'factor' => (float) $unit->conversion_factor,
                    ];
                });
        }

        return $rows->map(fn (Product $product): array => [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'codes' => $codes[$product->id] ?? [],
        ])->values()->all();
    }

    #[Renderless]
    public function stockTransferProducts(array $ids, ?int $branchId = null): array
    {
        if (! StockTransferResource::canCreate()) {
            abort(403);
        }
        if ($branchId) {
            StockTransferResource::assertSourceBranchAccessible($branchId);
        }

        $ids = array_slice(array_values(array_unique(array_map('intval', $ids))), 0, 500);

        return Product::query()->with('baseUnit')->whereIn('id', $ids)->orderBy('name')->get()
            ->map(function (Product $product) use ($branchId): array {
                $lots = [];
                $serials = [];
                $targetBranchId = $branchId ?? app(CurrentContext::class)->branchId();

                $lots = StockBatch::withoutGlobalScope(BranchScope::class)
                    ->notDeactivated()
                    ->where('product_id', $product->id)
                    ->where('branch_id', $targetBranchId)
                    ->orderByDesc('created_at')
                    ->get(['id', 'internal_batch_number', 'available_quantity', 'expiry_date'])
                    ->map(fn (StockBatch $lot): array => [
                        'id' => $lot->id,
                        'label' => $lot->internal_batch_number.' — '.number_format((float) $lot->available_quantity, 4),
                    ])->values()->all();

                $serials = ProductSerial::withoutGlobalScope(BranchScope::class)
                    ->where('product_id', $product->id)
                    ->where('branch_id', $targetBranchId)
                    ->where('status_id', Status::idOf(Status::CTX_PRODUCT_SERIAL, Status::SERIAL_AVAILABLE))
                    ->orderBy('serial_number')
                    ->get(['id', 'serial_number'])
                    ->map(fn (ProductSerial $serial): array => ['id' => $serial->id, 'serial_number' => $serial->serial_number])
                    ->values()->all();

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'serial_tracked' => (bool) $product->is_serial_tracked,
                    'lots' => $lots,
                    'serials' => $serials,
                ];
            })->values()->all();
    }

    #[Renderless]
    public function stockTransferScan(string $code, ?int $branchId = null): array
    {
        if (! StockTransferResource::canCreate()) {
            abort(403);
        }
        $code = mb_substr(trim($code), 0, 100);
        $quantity = 1.0;
        $product = $code === '' ? null
            : (Product::where('barcode', $code)->first() ?? Product::where('sku', $code)->first());
        if (! $product && $code !== '') {
            $packed = ProductUnit::with('unit')->where('barcode', $code)->whereHas('product')->first();
            if ($packed) {
                $product = $packed->product;
                $quantity = (float) $packed->conversion_factor;
            }
        }
        if (! $product) {
            return ['ok' => false, 'message' => "No product has the barcode or code \"{$code}\"."];
        }
        if (! $product->is_active) {
            return ['ok' => false, 'message' => "{$product->name} is switched off and cannot be transferred."];
        }

        return ['ok' => true, 'product_id' => $product->id, 'quantity' => $quantity];
    }

    /**
     * A serial transfer hides the quantity input — the count comes from the
     * picked serials — so the message has to land on whichever field is
     * actually on screen, or it would be reported against nothing.
     *
     * @param  array<string, mixed>  $data
     */
    private static function shortfallField(array $data): string
    {
        return SerialInput::ids($data['serial_ids'] ?? []) !== []
            ? 'data.serial_ids'
            : 'data.quantity';
    }
}
