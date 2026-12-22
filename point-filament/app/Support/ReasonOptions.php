<?php

namespace App\Support;

/**
 * Preset reason dropdowns for every place in the system that asks the
 * operator "why" — till open/close variances, voids, cancellations,
 * write-offs, recalls and supplier returns.
 *
 * Pattern (applied everywhere): a Select of obvious preset reasons plus an
 * "Other" option. When "Other" is picked the form reveals a textbox where
 * the operator types the actual reason, and that detail becomes mandatory.
 * The chosen preset + detail are combined into the single existing
 * note/reason string column via ::combine(), so no schema change is needed
 * and older plain-text values keep reading fine.
 */
class ReasonOptions
{
    public const OTHER = 'other';

    /**
     * Till open / close variance reasons — covers shortages, overages and
     * the usual float adjustments, including the cases reported from the
     * shop floor (owner withdrawal, cash missing, counting difference,
     * petty cash expense).
     *
     * @return array<string, string>
     */
    public static function tillVariance(): array
    {
        return [
            'cash_shortage' => 'Cash Missing / Shortage',
            'cash_overage' => 'Cash Overage / Extra Cash',
            'counting_difference' => 'Counting Difference',
            'owner_withdrawal' => 'Owner / Cash Withdrawal',
            'owner_deposit' => 'Owner Deposit / Float Top-Up',
            'petty_cash' => 'Petty Cash Expense',
            'banking' => 'Banked / Deposited Difference',
            'float_correction' => 'Opening Float Correction',
            self::OTHER => 'Other (specify)',
        ];
    }

    /**
     * Why a card machine's settlement does not match what the ledger expected
     * (App\Services\CardMachineService::settle()) — the usual card-terminal
     * reconciliation breaks.
     *
     * @return array<string, string>
     */
    public static function cardMachineVariance(): array
    {
        return [
            'batch_cutoff' => 'Batch Cut-Off / Timing Difference',
            'voided_on_terminal' => 'Voided or Reversed on the Terminal',
            'not_rung_through_pos' => 'Card Sale Not Rung Through the POS',
            'wrong_machine' => 'Paid on Another Card Machine',
            'declined_after_sale' => 'Declined / Failed After the Sale Was Saved',
            'bank_adjustment' => 'Bank Adjustment',
            self::OTHER => 'Other (specify)',
        ];
    }

    /**
     * Why a card machine's balance is corrected by hand
     * (App\Services\CardMachineService::adjust()).
     *
     * @return array<string, string>
     */
    public static function cardMachineAdjustment(): array
    {
        return [
            'not_rung_through_pos' => 'Card Sale Not Rung Through the POS',
            'voided_on_terminal' => 'Voided or Reversed on the Terminal',
            'wrong_machine' => 'Recorded on the Wrong Card Machine',
            'duplicate_entry' => 'Duplicate Entry',
            'opening_balance' => 'Unsettled Balance When the Machine Was Set Up',
            self::OTHER => 'Other (specify)',
        ];
    }

    /** @return array<string, string> */
    public static function creditNoteVoid(): array
    {
        return [
            'issued_in_error' => 'Issued in Error',
            'duplicate' => 'Duplicate Credit Note',
            'customer_request' => 'Customer Request',
            'order_cancelled' => 'Order Cancelled',
            self::OTHER => 'Other (specify)',
        ];
    }

    /** @return array<string, string> */
    public static function purchaseOrderCancel(): array
    {
        return [
            'supplier_cancelled' => 'Supplier Cancelled',
            'duplicate' => 'Duplicate Order',
            'pricing_issue' => 'Pricing Issue',
            'no_longer_needed' => 'No Longer Needed',
            'supplier_delay' => 'Supplier Delay',
            self::OTHER => 'Other (specify)',
        ];
    }

    /** @return array<string, string> */
    public static function salesOrderCancel(): array
    {
        return [
            'customer_request' => 'Customer Request',
            'duplicate' => 'Duplicate Order',
            'out_of_stock' => 'Out of Stock',
            'payment_issue' => 'Payment Issue',
            'no_longer_needed' => 'No Longer Needed',
            self::OTHER => 'Other (specify)',
        ];
    }

    /** @return array<string, string> */
    public static function batchDeactivate(): array
    {
        return [
            'quality_hold' => 'Quality Hold',
            'expired' => 'Expired Stock',
            'pending_check' => 'Pending Verification',
            'supplier_issue' => 'Supplier Issue',
            self::OTHER => 'Other (specify)',
        ];
    }

    /** @return array<string, string> */
    public static function batchRecall(): array
    {
        return [
            'supplier_alert' => 'Supplier Alert',
            'customer_complaint' => 'Customer Complaint',
            'quality_issue' => 'Quality Issue',
            'expired' => 'Expired Stock',
            'wrong_labelling' => 'Wrong Labelling / Packing',
            self::OTHER => 'Other (specify)',
        ];
    }

    /** @return array<string, string> */
    public static function serialWriteOff(): array
    {
        return [
            'damaged' => 'Damaged',
            'expired' => 'Expired',
            'lost' => 'Lost',
            'stolen' => 'Stolen',
            'faulty' => 'Faulty / Defective',
            self::OTHER => 'Other (specify)',
        ];
    }

    /** @return array<string, string> */
    public static function voucherVoid(): array
    {
        return [
            'issued_in_error' => 'Issued in Error',
            'duplicate' => 'Duplicate Voucher',
            'customer_request' => 'Customer Request',
            'fraud_suspected' => 'Fraud Suspected',
            self::OTHER => 'Other (specify)',
        ];
    }

    /** @return array<string, string> */
    public static function supplierReturn(): array
    {
        return [
            'defective' => 'Defective Batch',
            'wrong_items' => 'Wrong Items Delivered',
            'excess_stock' => 'Excess Stock',
            'expired' => 'Expired Goods',
            'damaged_transit' => 'Damaged in Transit',
            self::OTHER => 'Other (specify)',
        ];
    }

    public static function isOther(?string $reason): bool
    {
        return $reason === self::OTHER;
    }

    /**
     * Combine the dropdown pick with the free-text detail into the single
     * stored string. Preset picks store as their label; "Other" stores the
     * typed detail (prefixed so it stays identifiable); legacy plain notes
     * without a pick pass through untouched.
     */
    public static function combine(?string $reason, ?string $detail, array $options = []): ?string
    {
        $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
        $detail = $detail !== null && trim($detail) !== '' ? trim($detail) : null;

        if ($reason === null) {
            return $detail;
        }

        if (self::isOther($reason)) {
            return $detail !== null ? 'Other: '.$detail : 'Other';
        }

        $label = $options[$reason] ?? $reason;

        return $detail !== null ? $label.' — '.$detail : $label;
    }

    /**
     * Split a stored combined string back into [reasonKey, detail] for
     * edit forms. Best-effort: matches the label prefix, otherwise treats
     * the whole value as a legacy free-text detail under "Other".
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function split(?string $stored, array $options = []): array
    {
        if ($stored === null || trim($stored) === '') {
            return [null, null];
        }

        $stored = trim($stored);

        foreach ($options as $key => $label) {
            if ($key === self::OTHER) {
                continue;
            }

            if ($stored === $label || str_starts_with($stored, $label.' — ')) {
                $detail = $stored === $label ? null : trim(substr($stored, strlen($label.' — ')));

                return [$key, $detail !== '' ? $detail : null];
            }
        }

        if ($stored === 'Other' || str_starts_with($stored, 'Other: ')) {
            $detail = $stored === 'Other' ? null : trim(substr($stored, strlen('Other: ')));

            return [self::OTHER, $detail !== '' ? $detail : null];
        }

        // Legacy plain-text note with no dropdown pick.
        return [null, $stored];
    }
}
