<?php

namespace App\Support\Invoice;

/**
 * What a legacy (pre-system) invoice comes to, worked out one way for the
 * form's checks and for InvoiceService::createLegacy(). The browser editor
 * (resources/js/legacy-invoice-editor.js) does the same sums live as the
 * invoice is keyed in; tests/JavaScript/legacy-invoice-editor.test.mjs holds
 * it to the cases in tests/Unit/LegacyInvoiceTotalsTest.php, so what the
 * screen shows is what is saved.
 *
 * The rules are the till's own (InvoiceService::computeLineDiscount()):
 *  - a line is quantity × unit price, before any discount (its gross);
 *  - a line discount is a percentage of that gross, or a rupee amount off
 *    EACH unit, and never takes the line below zero;
 *  - bill discounts come off what the lines leave, in the order given: a
 *    percentage is a share of what is still left after the ones above it,
 *    an amount is taken as it is, and neither can take the bill below zero;
 *  - every step rounds to two decimals.
 *
 * With no lines the entered total stands alone (a paper invoice nobody
 * itemised), and only bill discounts can apply to it.
 */
final class LegacyInvoiceTotals
{
    public const FIXED = 'fixed';

    public const PERCENTAGE = 'percentage';

    /**
     * @param  array<int, array<string, mixed>>  $lines  quantity, unit_price, discount_type?, discount_value?
     * @param  array<int, array<string, mixed>>  $billDiscounts  label?, type, value; `index` in the result is a row's place here
     * @return array{
     *   lines: list<array{gross_total: float, discount_type: ?string, discount_value: float, discount_amount: float, line_total: float}>,
     *   subtotal: float,
     *   line_discount_total: float,
     *   bill_discounts: list<array{index: int, label: string, type: string, value: float, amount: float}>,
     *   bill_discount_total: float,
     *   discount: float,
     *   net_total: float,
     * }
     */
    public static function calculate(array $lines, array $billDiscounts = [], float $lumpTotal = 0.0): array
    {
        $rows = [];
        $subtotal = 0.0;
        $lineDiscountTotal = 0.0;
        $afterLines = 0.0;

        foreach (array_values($lines) as $line) {
            $quantity = (float) ($line['quantity'] ?? 0);
            $gross = round($quantity * (float) ($line['unit_price'] ?? 0), 2);
            $value = max(0.0, (float) ($line['discount_value'] ?? 0));
            // A number typed with no kind is an amount off each unit, as at the till.
            $type = self::typeOf($line['discount_type'] ?? null) ?? ($value > 0 ? self::FIXED : null);
            $discount = self::lineDiscount($gross, $quantity, $type, $value);

            $rows[] = [
                'gross_total' => $gross,
                'discount_type' => $discount > 0 ? $type : null,
                'discount_value' => $discount > 0 ? round($value, 2) : 0.0,
                'discount_amount' => $discount,
                'line_total' => round($gross - $discount, 2),
            ];
            $subtotal += $gross;
            $lineDiscountTotal += $discount;
            $afterLines += $gross - $discount;
        }

        if ($rows === []) {
            $subtotal = $afterLines = round(max(0.0, $lumpTotal), 2);
        }

        $subtotal = round($subtotal, 2);
        $lineDiscountTotal = round($lineDiscountTotal, 2);
        $remaining = round($afterLines, 2);
        $bill = [];
        $billTotal = 0.0;

        foreach (array_values($billDiscounts) as $index => $discount) {
            $type = self::typeOf($discount['type'] ?? null);
            $value = max(0.0, (float) ($discount['value'] ?? 0));
            if ($type === null || $value <= 0) {
                continue; // a row left empty
            }

            $amount = $type === self::PERCENTAGE ? round($remaining * $value / 100, 2) : round($value, 2);
            $amount = round(min($amount, $remaining), 2);
            $remaining = round($remaining - $amount, 2);
            $billTotal += $amount;

            $bill[] = [
                'index' => $index,
                'label' => trim((string) ($discount['label'] ?? '')),
                'type' => $type,
                'value' => round($value, 2),
                'amount' => $amount,
            ];
        }

        $billTotal = round($billTotal, 2);

        return [
            'lines' => $rows,
            'subtotal' => $subtotal,
            'line_discount_total' => $lineDiscountTotal,
            'bill_discounts' => $bill,
            'bill_discount_total' => $billTotal,
            'discount' => round($lineDiscountTotal + $billTotal, 2),
            'net_total' => max(0.0, round($subtotal - $lineDiscountTotal - $billTotal, 2)),
        ];
    }

    private static function typeOf(mixed $type): ?string
    {
        return in_array($type, [self::FIXED, self::PERCENTAGE], true) ? $type : null;
    }

    private static function lineDiscount(float $gross, float $quantity, ?string $type, float $value): float
    {
        if ($type === null || $value <= 0 || $gross <= 0) {
            return 0.0;
        }

        $discount = $type === self::PERCENTAGE ? $gross * ($value / 100) : $value * $quantity;

        return round(min(max($discount, 0), $gross), 2);
    }
}
