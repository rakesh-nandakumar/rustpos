<?php

namespace App\Services;

use App\Models\BranchStock;
use App\Models\Catalog\Product;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Inventory\StockWithdrawal;
use App\Models\Inventory\StockWithdrawalItem;
use App\Models\Lookups\MovementType;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockWithdrawalService
{
    public const REASONS = [
        'personal_use' => 'Personal use',
        'internal_consumption' => 'Internal consumption',
        'staff_use' => 'Staff use',
        'donation' => 'Donation',
        'promotional_giveaway' => 'Promotional giveaway',
    ];

    /** @param array<int, array{product_id:mixed, stock_batch_id:mixed, quantity:mixed, product_serial_id?:mixed}> $items */
    public function create(int $branchId, int $recipientUserId, string $reason, array $items, ?string $note = null): StockWithdrawal
    {
        abort_unless(Auth::user()?->hasPermissionTo('pos.stock_withdrawal'), 403);
        abort_unless(app(CurrentContext::class)->canAccessBranch($branchId), 403);

        if (! isset(self::REASONS[$reason]) || $items === []) {
            throw ValidationException::withMessages(['data.items' => 'Select a reason and at least one product.']);
        }

        $recipient = User::query()->whereKey($recipientUserId)->where('status', User::STATUS_ACTIVE)->first();
        if (! $recipient) {
            throw ValidationException::withMessages(['data.recipient_user_id' => 'Select an active recipient.']);
        }

        return DB::transaction(function () use ($branchId, $recipient, $reason, $items, $note): StockWithdrawal {
            $withdrawal = StockWithdrawal::create([
                'branch_id' => $branchId,
                'recipient_user_id' => $recipient->id,
                'recipient_name' => $recipient->name,
                'reason' => $reason,
                'note' => $note,
                'created_by' => Auth::id(),
                'performed_by_name' => Auth::user()->name,
            ]);

            foreach ($items as $index => $line) {
                $product = Product::query()->whereKey((int) ($line['product_id'] ?? 0))->where('is_active', true)->first();
                $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_FLOAT);
                $batchId = (int) ($line['stock_batch_id'] ?? 0);
                if (! $product || $quantity === false || ! is_finite((float) $quantity) || $quantity <= 0 || $batchId <= 0) {
                    throw ValidationException::withMessages(["data.items.{$index}" => 'Select an active product, lot and a positive quantity.']);
                }
                if (round((float) $quantity, 4) !== (float) $quantity) {
                    throw ValidationException::withMessages(["data.items.{$index}.quantity" => 'Use at most four decimal places.']);
                }

                // Keep the same lock order as invoice posting: branch total, then lot.
                BranchStock::query()->withoutGlobalScope(BranchScope::class)
                    ->where('branch_id', $branchId)->where('product_id', $product->id)->lockForUpdate()->first();
                $batch = StockBatch::query()->withoutGlobalScope(BranchScope::class)
                    ->whereKey($batchId)->lockForUpdate()->first();
                if (! $batch || (int) $batch->branch_id !== $branchId || (int) $batch->product_id !== $product->id || ! $batch->isActive()) {
                    throw ValidationException::withMessages(["data.items.{$index}.stock_batch_id" => 'Select an active lot at this branch for this product.']);
                }
                if ((float) $batch->available_quantity + 0.00001 < (float) $quantity) {
                    throw ValidationException::withMessages(["data.items.{$index}.quantity" => 'The selected lot does not have enough available stock.']);
                }

                $serialId = (int) ($line['product_serial_id'] ?? 0);
                $serial = null;
                if ($product->is_serial_tracked) {
                    if ($quantity != 1 || $serialId <= 0) {
                        throw ValidationException::withMessages(["data.items.{$index}.product_serial_id" => 'Select one serial per line with quantity 1.']);
                    }
                    $serial = ProductSerial::query()->withoutGlobalScope(BranchScope::class)
                        ->whereKey($serialId)->lockForUpdate()->first();
                    if (! $serial || ! $serial->isAvailable() || (int) $serial->branch_id !== $branchId || (int) $serial->product_id !== $product->id || (int) $serial->stock_batch_id !== $batchId) {
                        throw ValidationException::withMessages(["data.items.{$index}.product_serial_id" => 'Select an available serial from this lot and branch.']);
                    }
                } elseif ($serialId > 0) {
                    throw ValidationException::withMessages(["data.items.{$index}.product_serial_id" => 'This product does not use serial numbers.']);
                }

                StockWithdrawalItem::create([
                    'stock_withdrawal_id' => $withdrawal->id,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'stock_batch_id' => $batch->id,
                    'product_serial_id' => $serial?->id,
                    'quantity' => $quantity,
                ]);
                $movement = app(StockMovementService::class)->record(
                    branchId: $branchId,
                    productId: $product->id,
                    movementTypeCode: MovementType::STOCK_WITHDRAWAL,
                    quantityChange: -(float) $quantity,
                    referenceType: $withdrawal,
                    referenceNumber: 'SW-'.str_pad((string) $withdrawal->id, 6, '0', STR_PAD_LEFT),
                    note: self::REASONS[$reason].' — '.$recipient->name,
                    stockBatchId: $batch->id,
                );
                app(BatchService::class)->consume($batch, (float) $quantity);
                if ($serial) {
                    app(SerialService::class)->linkToMovement($movement, [$serial->id]);
                    app(SerialService::class)->writeOff($serial, 'Stock withdrawal #'.$withdrawal->id.' for '.$recipient->name);
                }
            }

            AuditLog::record('stock_withdrawal.created', $withdrawal, [
                'branch_id' => $branchId,
                'recipient' => $recipient->name,
                'reason' => $reason,
                'items' => $withdrawal->items()->get(['product_name', 'quantity', 'stock_batch_id', 'product_serial_id'])->toArray(),
            ]);

            return $withdrawal->load('items');
        });
    }
}
