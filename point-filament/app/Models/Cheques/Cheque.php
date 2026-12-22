<?php

namespace App\Models\Cheques;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One cheque leaf written from the Cheque Writer. Written through
 * App\Services\ChequeService and never edited afterwards: a mistake is
 * cancelled and written again.
 */
class Cheque extends Model
{
    use Auditable, BelongsToTenant;

    public const MODULE = 'cheque_writer';

    public const ISSUED = 'issued';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::ISSUED => 'Issued', self::CANCELLED => 'Cancelled'];

    protected $guarded = ['id', 'tenant_id', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return [
            'cheque_date' => 'date',
            'amount' => 'decimal:2',
            'is_account_payee' => 'boolean',
            'is_crossed' => 'boolean',
            'has_company_seal' => 'boolean',
            'four_digit_year' => 'boolean',
            'cancelled_at' => 'datetime',
            'last_printed_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChequeAccount::class, 'cheque_account_id');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isCancelled(): bool
    {
        return $this->status === self::CANCELLED;
    }

    /**
     * What goes on the leaf, in the shape resources/js/cheque-writer.js draws.
     *
     * @return array<string, mixed>
     */
    public function forBrowser(): array
    {
        return [
            'date' => $this->cheque_date->format('Y-m-d'),
            'payee' => $this->payee,
            'amount' => (string) $this->amount,
            'words' => $this->amount_in_words,
            'account_payee' => $this->is_account_payee,
            'crossed' => $this->is_crossed,
            'seal' => $this->has_company_seal ? $this->account->sealText() : '',
            'four_digit_year' => $this->four_digit_year,
        ];
    }
}
