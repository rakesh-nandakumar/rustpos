<?php

namespace App\Models\Returns;

use App\Models\Branch;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use App\Models\Customers\Customer;
use App\Models\Lookups\Status;
use App\Models\Sales\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ReturnDoc extends Model
{
    use Auditable, BelongsToTenant, BranchScoped, SoftDeletes;

    protected $table = 'returns';

    protected $fillable = [
        'return_number', 'customer_id', 'branch_id',
        'status_id', 'total', 'refund_method_id', 'card_machine_id', 'refund_amount', 'note',
        'request_key', 'request_hash', 'exchange_invoice_id', 'exchange_cash_back',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'refund_amount' => 'decimal:2',
            'exchange_cash_back' => 'decimal:2',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id')->withTrashed();
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(Status::class);
    }

    public function refundMethod(): BelongsTo
    {
        return $this->belongsTo(RefundMethod::class);
    }

    /** The card machine a card refund was given back through. */
    public function cardMachine(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Sales\CardMachine::class)->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReturnItem::class, 'return_id');
    }

    /** The replacement sale an exchange return paid towards (PosExchange). */
    public function exchangeInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'exchange_invoice_id')->withTrashed();
    }
}
