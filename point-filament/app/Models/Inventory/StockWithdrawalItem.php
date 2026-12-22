<?php

namespace App\Models\Inventory;

use App\Models\Catalog\Product;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockWithdrawalItem extends Model
{
    use BelongsToTenant;

    protected $fillable = ['stock_withdrawal_id', 'product_id', 'product_name', 'stock_batch_id', 'product_serial_id', 'quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id')->withTrashed();
    }

    public function serial(): BelongsTo
    {
        // A withdrawn serial no longer belongs to a branch, but its number
        // must remain visible on the immutable withdrawal history.
        return $this->belongsTo(ProductSerial::class, 'product_serial_id')
            ->withoutGlobalScope(BranchScope::class)->withTrashed();
    }
}
