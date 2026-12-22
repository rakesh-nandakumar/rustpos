<?php

namespace App\Models\Purchasing;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use App\Models\Inventory\Grn;
use App\Models\Lookups\PaymentMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class SupplierPayment extends Model
{
    use Auditable, BelongsToTenant, BranchScoped, SoftDeletes;

    public const MODULE = 'isms_supplier_payments';

    public const STATUSES = [
        'pending' => 'Pending / cheque issued',
        'paid' => 'Paid / cleared',
        'bounced' => 'Bounced',
        'cancelled' => 'Cancelled / stopped',
    ];

    protected $guarded = ['id', 'tenant_id', 'created_by', 'updated_by', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date',
            'settled_date' => 'date',
            'cheque_date' => 'date',
            'custom_fields' => 'array',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function grn(): BelongsTo
    {
        return $this->belongsTo(Grn::class);
    }

    public function isCheque(): bool
    {
        return $this->paymentMethod?->code === PaymentMethod::CHEQUE || (bool) $this->paymentMethod?->requires_cheque_fields;
    }
}
