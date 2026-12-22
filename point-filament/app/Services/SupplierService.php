<?php

namespace App\Services;

use App\Models\Lookups\LedgerEntryType;
use App\Models\Lookups\Status;
use App\Models\Purchasing\Supplier;
use App\Models\Purchasing\SupplierLedger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The only path that mutates suppliers.outstanding_balance.
 *
 * `debit()`   increases what we owe the supplier (a GRN was received on credit).
 * `credit()`  decreases it (a payment was made to the supplier).
 */
class SupplierService
{
    public function debit(Supplier $supplier, float $amount, ?Model $reference = null, ?string $note = null): SupplierLedger
    {
        if ($amount <= 0) {
            throw new RuntimeException('Debit amount must be positive.');
        }

        return DB::transaction(function () use ($supplier, $amount, $reference, $note) {
            $row = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->first();
            $newBalance = (float) $row->outstanding_balance + $amount;
            $row->update(['outstanding_balance' => $newBalance]);

            return SupplierLedger::create([
                'supplier_id' => $supplier->id,
                'ledger_entry_type_id' => LedgerEntryType::idOf(LedgerEntryType::DEBIT),
                'amount' => $amount,
                'reference_type' => $reference ? $reference::class : null,
                'reference_id' => $reference?->getKey(),
                'reference_number' => $reference?->getAttribute('grn_number') ?? $reference?->getAttribute('po_number') ?? $reference?->getAttribute('return_grn_number') ?? $reference?->getAttribute('invoice_number'),
                'balance_after' => $newBalance,
                'note' => $note,
                'created_by' => Auth::id(),
                'created_at' => now(),
            ]);
        });
    }

    public function credit(Supplier $supplier, float $amount, ?Model $reference = null, ?string $note = null): SupplierLedger
    {
        if ($amount <= 0) {
            throw new RuntimeException('Credit amount must be positive.');
        }

        return DB::transaction(function () use ($supplier, $amount, $reference, $note) {
            $row = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->first();
            $newBalance = (float) $row->outstanding_balance - $amount;
            $row->update(['outstanding_balance' => $newBalance]);

            return SupplierLedger::create([
                'supplier_id' => $supplier->id,
                'ledger_entry_type_id' => LedgerEntryType::idOf(LedgerEntryType::CREDIT),
                'amount' => $amount,
                'reference_type' => $reference ? $reference::class : null,
                'reference_id' => $reference?->getKey(),
                'balance_after' => $newBalance,
                'note' => $note,
                'created_by' => Auth::id(),
                'created_at' => now(),
            ]);
        });
    }

    /** Record a reasoned credit that reduces what is owed without changing a GRN. */
    public function reduceOwing(Supplier $supplier, float $amount, string $reason, ?string $otherReason = null): SupplierLedger
    {
        if (! is_finite($amount) || $amount <= 0 || abs($amount - round($amount, 2)) > 0.00001) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount greater than zero with no more than two decimal places.']);
        }

        if (! in_array($reason, ['shortage', 'return', 'damage', 'other'], true)) {
            throw ValidationException::withMessages(['reason' => 'Choose a reason for the supplier adjustment.']);
        }

        $reasonText = $reason === 'other' ? trim((string) $otherReason) : ucfirst($reason);
        if ($reasonText === '') {
            throw ValidationException::withMessages(['other_reason' => 'Specify the adjustment reason.']);
        }

        $ledger = DB::transaction(function () use ($supplier, $amount, $reasonText): SupplierLedger {
            $row = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();
            $balance = (float) $row->outstanding_balance;

            if ($balance <= 0 || $amount > $balance + 0.001) {
                throw ValidationException::withMessages([
                    'amount' => 'The adjustment cannot exceed the amount currently owed to this supplier (Rs. '.number_format(max(0, $balance), 2).').',
                ]);
            }

            $newBalance = round($balance - $amount, 2);
            $row->update(['outstanding_balance' => $newBalance]);

            return SupplierLedger::create([
                'supplier_id' => $row->id,
                'reference_number' => 'SUPPLIER-ADJ',
                'ledger_entry_type_id' => LedgerEntryType::idOf(LedgerEntryType::CREDIT),
                'amount' => $amount,
                'balance_after' => $newBalance,
                'note' => 'Supplier adjustment — '.$reasonText,
                'created_by' => Auth::id(),
                'created_at' => now(),
            ]);
        });

        AuditLog::record('supplier.balance_adjusted', $supplier, [
            'amount' => $amount,
            'reason' => $reasonText,
            'balance_after' => $ledger->balance_after,
        ], description: 'Reduced the amount owed to '.$supplier->name.' by Rs. '.number_format($amount, 2).' ('.$reasonText.').');

        return $ledger;
    }

    public function setOpeningBalance(Supplier $supplier, float $amount, string $type = 'debit'): void
    {
        DB::transaction(function () use ($supplier, $amount, $type) {
            $row = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->first();

            if ($type === 'credit') {
                // Credit: supplier owes us, so balance is negative
                $row->update(['outstanding_balance' => -$amount]);

                if ($amount > 0) {
                    SupplierLedger::create([
                        'supplier_id' => $supplier->id,
                        'ledger_entry_type_id' => LedgerEntryType::idOf(LedgerEntryType::CREDIT),
                        'amount' => $amount,
                        'reference_type' => null,
                        'reference_id' => null,
                        'reference_number' => 'OPENING',
                        'balance_after' => -$amount,
                        'note' => 'Opening balance (credit)',
                        'created_by' => Auth::id(),
                        'created_at' => now(),
                    ]);
                }
            } else {
                // Debit: we owe supplier, so balance is positive
                $row->update(['outstanding_balance' => $amount]);

                if ($amount > 0) {
                    SupplierLedger::create([
                        'supplier_id' => $supplier->id,
                        'ledger_entry_type_id' => LedgerEntryType::idOf(LedgerEntryType::DEBIT),
                        'amount' => $amount,
                        'reference_type' => null,
                        'reference_id' => null,
                        'reference_number' => 'OPENING',
                        'balance_after' => $amount,
                        'note' => 'Opening balance (debit)',
                        'created_by' => Auth::id(),
                        'created_at' => now(),
                    ]);
                }
            }
        });
    }

    public function isOverLimit(Supplier $supplier, float $additionalAmount): bool
    {
        if ((float) $supplier->credit_limit <= 0) {
            return false;
        }

        return (float) $supplier->outstanding_balance + $additionalAmount > (float) $supplier->credit_limit;
    }

    public function blacklist(Supplier $supplier, string $reason): void
    {
        $supplier->update([
            'is_blacklisted' => true,
            'blacklisted_reason' => $reason,
            'blacklisted_at' => now(),
            'blacklisted_by' => Auth::id(),
            'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_BLACKLISTED),
        ]);

        AuditLog::record('supplier.blacklisted', $supplier, ['reason' => $reason]);
    }

    public function unblacklist(Supplier $supplier): void
    {
        $supplier->update([
            'is_blacklisted' => false,
            'blacklisted_reason' => null,
            'blacklisted_at' => null,
            'blacklisted_by' => null,
            'status_id' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
        ]);

        AuditLog::record('supplier.unblacklisted', $supplier);
    }
}
