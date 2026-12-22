<?php

namespace App\Models\Sales;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Returns\ReturnDoc;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a card machine's ledger. Rows are only ever added: a payment
 * taken off a machine is a `reversal` row, never a deleted `sale` row, so the
 * machine's statement always shows what happened and when.
 */
class CardMachineMovement extends Model
{
    use BelongsToTenant;

    public const IN = 'in';

    public const OUT = 'out';

    /** A card payment taken on the machine. */
    public const SOURCE_SALE = 'sale';

    /** A card payment taken off again (payment voided, sale deleted). */
    public const SOURCE_REVERSAL = 'reversal';

    /** Money given back to a customer's card through the machine. */
    public const SOURCE_REFUND = 'refund';

    /** A correction by hand, with a reason. */
    public const SOURCE_ADJUSTMENT = 'adjustment';

    /** A batch settled / money withdrawn to the bank. */
    public const SOURCE_SETTLEMENT = 'settlement';

    /** The difference between expected and settled, written off at settling. */
    public const SOURCE_VARIANCE = 'variance';

    public const SOURCE_LABELS = [
        self::SOURCE_SALE => 'Card sale',
        self::SOURCE_REVERSAL => 'Payment reversed',
        self::SOURCE_REFUND => 'Card refund',
        self::SOURCE_ADJUSTMENT => 'Adjustment',
        self::SOURCE_SETTLEMENT => 'Settlement',
        self::SOURCE_VARIANCE => 'Settlement variance',
    ];

    public $timestamps = false;

    protected $fillable = [
        'card_machine_id', 'type', 'source', 'amount',
        'transaction_id', 'invoice_id', 'return_id', 'settlement_id', 'pos_session_id',
        'reason', 'reference', 'note', 'created_by', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function cardMachine(): BelongsTo
    {
        return $this->belongsTo(CardMachine::class)->withTrashed();
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class)->withTrashed();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withTrashed();
    }

    public function returnDoc(): BelongsTo
    {
        return $this->belongsTo(ReturnDoc::class, 'return_id')->withTrashed();
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(CardMachineSettlement::class, 'settlement_id');
    }

    public function posSession(): BelongsTo
    {
        return $this->belongsTo(PosSession::class, 'pos_session_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The movement's effect on the balance: + in, - out. */
    public function signedAmount(): float
    {
        return $this->type === self::IN ? (float) $this->amount : -(float) $this->amount;
    }
}
