<?php

namespace App\Services;

use App\Models\Inventory\Grn;
use App\Models\Lookups\PaymentMethod;
use App\Models\Purchasing\SupplierPayment;
use Illuminate\Validation\ValidationException;

class GrnPaymentService
{
    private const METHODS = [
        PaymentMethod::CASH,
        PaymentMethod::CARD,
        PaymentMethod::BANK_TRANSFER,
        PaymentMethod::CHEQUE,
    ];

    public function detailsFromForm(?int $supplierId, array $data): ?array
    {
        $type = $data['payment_type'] ?? null;
        if (! $supplierId || blank($type)) {
            return null;
        }

        if ($type === 'split') {
            return [
                'payment_type' => 'split',
                'payment_allocations' => array_values(array_map(
                    fn (array $allocation): array => array_intersect_key($allocation, array_flip([
                        'method', 'amount', 'reference', 'cheque_number', 'cheque_bank', 'cheque_date',
                    ])),
                    array_filter((array) ($data['payment_allocations'] ?? []), 'is_array'),
                )),
            ];
        }

        if (! in_array($type, self::METHODS, true)) {
            throw ValidationException::withMessages(['payment_type' => 'Choose a valid GRN payment method.']);
        }

        $details = ['payment_type' => $type];
        if ($type !== PaymentMethod::CHEQUE && filled($data['payment_reference'] ?? null)) {
            $details['payment_reference'] = trim((string) $data['payment_reference']);
        }
        if ($type === PaymentMethod::CHEQUE) {
            foreach (['cheque_number', 'cheque_bank', 'cheque_date'] as $field) {
                if (filled($data[$field] ?? null)) {
                    $details[$field] = $data[$field];
                }
            }
        }

        return $details;
    }

    public function formState(?array $details): array
    {
        return $details ?? ['payment_type' => null, 'payment_allocations' => []];
    }

    public function displayDetails(Grn $grn): array
    {
        if ($grn->confirmed_at !== null) {
            $payments = $grn->supplierPayments()->withTrashed()->with('paymentMethod')->orderBy('id')->get();

            return $payments->map(fn ($payment): array => [
                'method' => $payment->paymentMethod?->name ?? 'Unknown payment method',
                'amount' => $payment->amount,
                'reference' => $payment->reference,
                'cheque_number' => $payment->cheque_number,
                'cheque_bank' => $payment->cheque_bank,
                'cheque_date' => $payment->cheque_date?->toDateString(),
                'payment_number' => $payment->payment_number,
                'status' => $payment->trashed() ? 'Deleted' : (SupplierPayment::STATUSES[$payment->status] ?? $payment->status),
            ])->all();
        }

        $details = $grn->payment_details;
        if (blank($details['payment_type'] ?? null)) {
            return [];
        }

        $rows = $details['payment_type'] === 'split'
            ? ($details['payment_allocations'] ?? [])
            : [[
                'method' => $details['payment_type'],
                'amount' => $grn->net_total === null ? null : max(0, (float) $grn->net_total - array_sum(array_column($grn->prn_credit_details ?? [], 'amount'))),
                'reference' => $details['payment_reference'] ?? null,
                'cheque_number' => $details['cheque_number'] ?? null,
                'cheque_bank' => $details['cheque_bank'] ?? null,
                'cheque_date' => $details['cheque_date'] ?? null,
            ]];

        return array_map(fn (array $row): array => [
            'method' => match ($row['method'] ?? null) {
                PaymentMethod::CASH => 'Cash',
                PaymentMethod::CARD => 'Card',
                PaymentMethod::BANK_TRANSFER => 'Bank transfer',
                PaymentMethod::CHEQUE => 'Cheque',
                default => 'Unknown payment method',
            },
            'amount' => $row['amount'] ?? null,
            'reference' => $row['reference'] ?? null,
            'cheque_number' => $row['cheque_number'] ?? null,
            'cheque_bank' => $row['cheque_bank'] ?? null,
            'cheque_date' => $row['cheque_date'] ?? null,
            'payment_number' => null,
            'status' => 'Not posted',
        ], $rows);
    }

    /**
     * @return array<int, array{method: string, method_id: int, amount: string, reference: ?string, cheque_number: ?string, cheque_bank: ?string, cheque_date: ?string}>
     */
    public function allocationsForConfirmation(Grn $grn, int $creditCents = 0): array
    {
        $details = $grn->payment_details;
        if (! $details || blank($details['payment_type'] ?? null)) {
            return [];
        }
        if (! $grn->supplier_id) {
            throw ValidationException::withMessages(['payment_type' => 'A supplier is required to record GRN payments.']);
        }

        $type = $details['payment_type'];
        if ($type !== 'split' && ! in_array($type, self::METHODS, true)) {
            throw ValidationException::withMessages(['payment_type' => 'Choose a valid GRN payment method.']);
        }
        $totalCents = $grn->supplierPayableCents() - $creditCents;
        if ($totalCents === 0) {
            if ($type === 'split' && ! empty($details['payment_allocations'])) {
                throw ValidationException::withMessages(['payment_allocations' => 'No payment is needed when PRN credits cover the GRN total.']);
            }

            return [];
        }
        if ($totalCents < 1) {
            throw ValidationException::withMessages(['payment_type' => 'The GRN must have a positive net purchase total before recording a payment.']);
        }

        if ($type === 'split') {
            $rows = $details['payment_allocations'] ?? [];
            if (! is_array($rows) || $rows === []) {
                throw ValidationException::withMessages(['payment_allocations' => 'Add at least one payment allocation.']);
            }
        } elseif (in_array($type, self::METHODS, true)) {
            $rows = [[
                'method' => $type,
                'amount' => number_format($totalCents / 100, 2, '.', ''),
                'reference' => $details['payment_reference'] ?? null,
                'cheque_number' => $details['cheque_number'] ?? null,
                'cheque_bank' => $details['cheque_bank'] ?? null,
                'cheque_date' => $details['cheque_date'] ?? null,
            ]];
        } else {
            throw ValidationException::withMessages(['payment_type' => 'Choose a valid GRN payment method.']);
        }

        $allocatedCents = 0;
        $allocations = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! in_array($row['method'] ?? null, self::METHODS, true)) {
                throw ValidationException::withMessages(['payment_allocations' => 'Each payment allocation needs a valid payment method.']);
            }
            if (! is_numeric($row['amount'] ?? null) || (float) $row['amount'] <= 0) {
                throw ValidationException::withMessages(['payment_allocations' => 'Each payment allocation must have a positive amount.']);
            }

            $amountCents = (int) round((float) $row['amount'] * 100);
            if (abs(((float) $row['amount'] * 100) - $amountCents) > 0.0001) {
                throw ValidationException::withMessages(['payment_allocations' => 'Payment allocations can have no more than two decimal places.']);
            }

            $method = PaymentMethod::query()
                ->where('code', $row['method'])
                ->where('is_active', true)
                ->first();
            if (! $method) {
                throw ValidationException::withMessages(['payment_allocations' => 'A selected payment method is no longer enabled.']);
            }

            $reference = filled($row['reference'] ?? null) ? trim((string) $row['reference']) : null;
            if ($method->requires_reference && blank($reference)) {
                throw ValidationException::withMessages(['payment_allocations' => 'A transaction reference is required for this payment method.']);
            }

            $allocations[] = [
                'method' => $method->code,
                'method_id' => (int) $method->id,
                'amount' => number_format($amountCents / 100, 2, '.', ''),
                'reference' => $reference,
                'cheque_number' => filled($row['cheque_number'] ?? null) ? trim((string) $row['cheque_number']) : null,
                'cheque_bank' => filled($row['cheque_bank'] ?? null) ? trim((string) $row['cheque_bank']) : null,
                'cheque_date' => filled($row['cheque_date'] ?? null) ? (string) $row['cheque_date'] : null,
            ];
            $allocatedCents += $amountCents;
        }

        if ($allocatedCents !== $totalCents) {
            throw ValidationException::withMessages(['payment_allocations' => 'Payment amounts must exactly equal the GRN total after PRN credits.']);
        }

        return $allocations;
    }

    public function settledAmount(array $allocations): float
    {
        $cents = array_sum(array_map(
            fn (array $allocation): int => $allocation['method'] === PaymentMethod::CHEQUE
                ? 0
                : (int) round((float) $allocation['amount'] * 100),
            $allocations,
        ));

        return $cents / 100;
    }

    public function createForConfirmedGrn(Grn $grn, array $allocations): void
    {
        if ($allocations === []) {
            return;
        }
        if (! $grn->isConfirmed() || ! $grn->supplier_id) {
            throw ValidationException::withMessages(['payment_allocations' => 'Payments can only be recorded for a confirmed GRN with a supplier.']);
        }

        $paymentDate = $grn->grn_date->toDateString();
        foreach ($allocations as $allocation) {
            $isCheque = $allocation['method'] === PaymentMethod::CHEQUE;
            app(SupplierPaymentService::class)->createFromGrn($grn, [
                'supplier_id' => (int) $grn->supplier_id,
                'branch_id' => (int) $grn->branch_id,
                'payment_method_id' => $allocation['method_id'],
                'amount' => $allocation['amount'],
                'payment_date' => $paymentDate,
                'status' => $isCheque ? 'pending' : 'paid',
                'settled_date' => $isCheque ? null : $paymentDate,
                'reference' => $allocation['reference'],
                'invoice_reference' => $grn->grn_number,
                'cheque_number' => $allocation['cheque_number'],
                'cheque_bank' => $allocation['cheque_bank'],
                'cheque_date' => $allocation['cheque_date'],
                'notes' => 'Recorded from GRN '.$grn->grn_number.'.',
            ]);
        }
    }
}
