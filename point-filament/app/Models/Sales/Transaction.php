<?php

namespace App\Models\Sales;

use App\Models\Branch;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\BranchScoped;
use App\Models\Customers\Customer;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Services\CardMachineService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Transaction extends Model
{
    use Auditable, BelongsToTenant, BranchScoped, SoftDeletes;

    protected $fillable = [
        'transaction_number', 'customer_id', 'branch_id', 'pos_session_id',
        'payment_method_id', 'card_machine_id', 'status_id', 'amount', 'used_amount',
        'usable_amount', 'usable_pending', 'reference', 'note',
        'taken_on', 'cheque_number', 'cheque_bank', 'cheque_branch_code',
        'cheque_date', 'cheque_reminder_sent_at', 'custom_fields',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'used_amount' => 'decimal:2',
            'usable_amount' => 'decimal:2',
            'usable_pending' => 'decimal:2',
            'taken_on' => 'datetime',
            'cheque_date' => 'date',
            'cheque_reminder_sent_at' => 'datetime',
            'custom_fields' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // A card payment leaves its card machine's ledger the moment the
        // payment itself goes — whichever path removed it (a payment voided or
        // corrected at the till, an invoice deleted, Transactions) — and comes
        // back if it is restored. See CardMachineService.
        static::deleted(function (Transaction $transaction): void {
            if ($transaction->card_machine_id) {
                app(CardMachineService::class)->reverseTransaction($transaction);
            }
        });

        static::restored(function (Transaction $transaction): void {
            if ($transaction->card_machine_id) {
                app(CardMachineService::class)->restoreTransaction($transaction);
            }
        });

        // A card payment edited after it was taken (Transactions → Edit: its
        // amount, its method or its machine) moves its machine's balance with it.
        static::updated(function (Transaction $transaction): void {
            if (! $transaction->wasChanged(['amount', 'payment_method_id', 'card_machine_id'])) {
                return;
            }

            if ($transaction->card_machine_id || $transaction->getOriginal('card_machine_id')) {
                app(CardMachineService::class)->syncTransaction($transaction);
            }
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /** The card machine a card payment was taken on, when it names one. */
    public function cardMachine(): BelongsTo
    {
        return $this->belongsTo(CardMachine::class)->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id')->withTrashed();
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(Status::class);
    }

    public function paymentStatus(): BelongsTo
    {
        return $this->belongsTo(Status::class, 'status_id');
    }

    public function claims(): HasMany
    {
        return $this->hasMany(TransactionClaim::class);
    }

    public function posSession(): BelongsTo
    {
        return $this->belongsTo(PosSession::class, 'pos_session_id');
    }
}
