<?php

namespace App\Models\Inventory;

use App\Models\Branch;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use App\Models\Lookups\GrnStatus;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\Purchasing\Supplier;
use App\Models\Purchasing\SupplierPayment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Grn extends Model
{
    use Auditable, BelongsToTenant, BranchScoped;

    protected $fillable = [
        'grn_number', 'branch_id', 'supplier_document_id', 'supplier_id', 'purchase_order_id',
        'reference', 'grn_date', 'note', 'grn_status_id', 'confirmed_by', 'confirmed_at',
        'deleted_by', 'deleted_at',
        'discounts', 'expenses', 'gross_total', 'free_discount_total', 'line_discount_total',
        'bill_discount_total', 'expense_total', 'net_total', 'total_cost', 'free_goods_allocation',
        'payment_details', 'prn_credit_details',
        'supplier_adjustment_reason', 'supplier_adjustment_other_reason', 'supplier_adjustment_amount',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id')->withTrashed();
    }

    public function supplierDocument(): BelongsTo
    {
        return $this->belongsTo(SupplierDocument::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(GrnItem::class);
    }

    public function supplierPayments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function prnCredits(): HasMany
    {
        return $this->hasMany(GrnPrnCredit::class);
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function grnStatus(): BelongsTo
    {
        return $this->belongsTo(GrnStatus::class);
    }

    protected function casts(): array
    {
        return [
            'grn_status_id' => 'integer',
            'confirmed_at' => 'datetime',
            'grn_date' => 'date',
            'deleted_at' => 'datetime',
            'discounts' => 'array',
            'expenses' => 'array',
            'payment_details' => 'array',
            'prn_credit_details' => 'array',
            'gross_total' => 'decimal:2',
            'free_discount_total' => 'decimal:2',
            'line_discount_total' => 'decimal:2',
            'bill_discount_total' => 'decimal:2',
            'expense_total' => 'decimal:2',
            'net_total' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'supplier_adjustment_amount' => 'decimal:2',
        ];
    }

    public function isDraft(): bool
    {
        return $this->grn_status_id === GrnStatus::DRAFT;
    }

    public function isConfirmed(): bool
    {
        return $this->grn_status_id === GrnStatus::CONFIRMED;
    }

    public function isDeleted(): bool
    {
        return $this->grn_status_id === GrnStatus::DELETED;
    }

    public function supplierPayableCents(): int
    {
        $netTotalWithoutExpenses = max(0, (float) $this->net_total - (float) $this->expense_total);

        return max(0, (int) round($netTotalWithoutExpenses * 100) - (int) round((float) $this->supplier_adjustment_amount * 100));
    }
}
