<?php

namespace App\Models\Purchasing;

use App\Models\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierInvoice extends Model
{
    use BelongsToTenant;

    protected $fillable = ['supplier_id', 'invoice_date', 'invoice_number', 'total_value', 'created_by'];

    protected function casts(): array
    {
        return ['invoice_date' => 'date', 'total_value' => 'decimal:2'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
