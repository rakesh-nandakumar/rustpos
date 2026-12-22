<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

/**
 * Receipt pricing in document units. All money is rounded to cents per step.
 *
 * The order is always the same: Supplier Price, unit and line discounts, the
 * discounts on the whole bill — and only then the free goods, by spreading what
 * is left over every unit received, free ones included. That is the calculated
 * Cost Price; a Cost Price typed in on the line replaces it for stock, and never
 * changes what the supplier is owed.
 */
class GrnDiscountCalculator
{
    /** Each item's free units lower that item's own cost. */
    public const FREE_GOODS_ITEM = 'item';

    /** The net bill is shared over all units received on it, by value. */
    public const FREE_GOODS_BILL = 'bill';

    public static function freeGoodsMethod(mixed $method): string
    {
        return $method === self::FREE_GOODS_BILL ? self::FREE_GOODS_BILL : self::FREE_GOODS_ITEM;
    }

    public function calculate(array $lines, array $discounts = [], mixed $freeGoods = self::FREE_GOODS_ITEM, array $expenses = []): array
    {
        $method = self::freeGoodsMethod($freeGoods);
        $lines = array_values($lines);
        if ($lines === []) {
            $this->fail('items', 'Add at least one received item.');
        }

        $items = [];
        $weights = [];
        $quantity = 0.0;
        $complete = true;
        $hasFree = false;
        foreach ($lines as $index => $line) {
            $path = "items.{$index}";
            $qty = $this->number($line['quantity'] ?? null, "{$path}.quantity", 99999999.9999, 4);
            if ($qty <= 0) {
                $this->fail("{$path}.quantity", 'Received quantity must be greater than zero.');
            }
            $free = $this->number(($line['free_quantity'] ?? '') === '' ? 0 : $line['free_quantity'], "{$path}.free_quantity", $qty, 4);
            $prices = [];
            foreach (['unit_cost', 'batch_cost'] as $field) {
                $value = $line[$field] ?? null;
                $prices[$field] = $value === null || $value === '' ? null
                    : $this->number($value, "{$path}.{$field}", 9999999999.99, 2);
            }
            $override = ($line['cost_override'] ?? null) === null || $line['cost_override'] === '' ? null
                : $this->number($line['cost_override'], "{$path}.cost_override", 9999999999.99, 6);
            $supplierPrice = $prices['batch_cost'] ?? $prices['unit_cost'];
            // A Cost Price typed in on its own already covers every unit
            // received, free ones included.
            $entered = $supplierPrice === null && $override !== null;
            $cost = $entered ? $override : $supplierPrice;
            $rows = $this->rows($line['discounts'] ?? [], "{$path}.discounts", true);
            if ($supplierPrice === null && $rows !== []) {
                $this->fail("{$path}.unit_cost", 'Enter a supplier price before adding discounts.');
            }

            $gross = $cost === null ? null : round($qty * $cost, 2);
            if ($gross !== null && $gross > 9e15) {
                $this->fail("{$path}.unit_cost", 'The resulting receipt amount is too large.');
            }
            $freeAmount = $cost === null ? null : ($entered ? 0.0 : round($free * $cost, 2));
            $remaining = $gross === null ? null : round($gross - $freeAmount, 2);
            $before = $remaining;
            foreach ($rows as $key => &$row) {
                $amount = $row['type'] === 'percentage'
                    ? round($remaining * $row['value'] / 100, 2)
                    : round($row['value'] * ($row['scope'] === 'unit' ? $qty - $free : 1), 2);
                $this->checkAmount($amount, $remaining, "{$path}.discounts.{$key}.value");
                $row['basis'] = $remaining;
                $row['amount'] = $amount;
                $remaining = round($remaining - $amount, 2);
            }
            unset($row);
            $charged = $entered ? $qty : round($qty - $free, 4);
            // What every unit received is worth at the price after line
            // discounts: the line's weight when the whole bill is shared out.
            $weights[] = $remaining === null ? 0.0 : ($charged > 0 ? $remaining * $qty / $charged : $gross);
            $hasFree = $hasFree || (! $entered && $free > 0);
            $items[] = [
                'quantity' => $qty,
                'unit_cost' => $prices['unit_cost'],
                'batch_cost' => $prices['batch_cost'],
                'cost_override' => $override,
                'free_quantity' => $free,
                'discounts' => $rows,
                'gross_total' => $gross,
                'free_discount_total' => $freeAmount,
                'line_discount_total' => $before === null ? null : round($before - $remaining, 2),
                'bill_discount_total' => 0.0,
                'net_total' => $remaining,
            ];
            $quantity += $qty;
            $complete = $complete && $cost !== null;
        }

        $rows = $this->rows($discounts, 'discounts', false);
        if (! $complete && $rows !== []) {
            $this->fail('discounts', 'Enter supplier prices for every item before adding bill discounts.');
        }
        // Thresholds use the original subtotal AFTER free and line discounts,
        // and total RECEIVED quantity. Later discounts do not change eligibility.
        $subtotal = round(array_sum(array_column($items, 'net_total')), 2);
        if ($subtotal > 9e15) {
            $this->fail('items', 'The resulting receipt amount is too large.');
        }
        $remaining = $subtotal;
        foreach ($rows as $key => &$row) {
            $row['eligible'] = $subtotal >= ($row['minimum_amount'] ?? 0)
                && round($quantity, 4) >= ($row['minimum_quantity'] ?? 0);
            $amount = ! $row['eligible'] ? 0.0 : ($row['type'] === 'percentage'
                ? round($remaining * $row['value'] / 100, 2) : $row['value']);
            $this->checkAmount($amount, $remaining, "discounts.{$key}.value");
            $row['basis'] = $remaining;
            $row['amount'] = $amount;
            $shares = $this->allocate($amount, array_column($items, 'net_total'));
            foreach ($items as $index => &$item) {
                $item['bill_discount_total'] = round($item['bill_discount_total'] + $shares[$index], 2);
                $item['net_total'] = round($item['net_total'] - $shares[$index], 2);
            }
            unset($item);
            $remaining = round($remaining - $amount, 2);
        }
        unset($row);

        // Calculate expenses
        $expenseTotal = 0.0;
        foreach ($expenses as $index => $expense) {
            if (! isset($expense['amount']) || ! is_numeric($expense['amount'])) {
                $this->fail("expenses.{$index}.amount", 'Enter a valid expense amount.');
            }
            $amount = round((float) $expense['amount'], 2);
            if ($amount < 0) {
                $this->fail("expenses.{$index}.amount", 'Expense amount cannot be negative.');
            }
            $expenseTotal += $amount;
        }

        // Allocate expenses across lines based on their net_total share
        $expenseShares = $expenseTotal > 0 && $complete ? $this->allocate($expenseTotal, array_column($items, 'net_total')) : [];
        foreach ($items as $index => &$item) {
            $item['expense_total'] = isset($expenseShares[$index]) ? $expenseShares[$index] : 0.0;
            $item['net_total'] = round($item['net_total'] + $item['expense_total'], 2);
        }
        unset($item);

        // Free goods come last: only once every discount is off the bill is
        // what is left spread over the units received, free ones included.
        $shared = $method === self::FREE_GOODS_BILL && $complete && $hasFree && array_sum($weights) > 0
            ? $this->allocate($remaining, $weights) : null;
        foreach ($items as $index => &$item) {
            $total = $shared === null ? $item['net_total'] : $shared[$index];
            $item['calculated_unit_cost'] = $total === null ? null : round($total / $item['quantity'], 6);
            $item['cost_total'] = $item['cost_override'] !== null ? round($item['cost_override'] * $item['quantity'], 6) : $total;
            $item['effective_unit_cost'] = $item['cost_override'] ?? $item['calculated_unit_cost'];
        }
        unset($item);

        // Add expenses to net total
        $finalNetTotal = $complete ? round($remaining + $expenseTotal, 2) : null;

        return [
            'items' => $items,
            'header' => [
                'discounts' => $rows,
                'expenses' => $expenses,
                'gross_total' => $complete ? round(array_sum(array_column($items, 'gross_total')), 2) : null,
                'free_discount_total' => round(array_sum(array_column($items, 'free_discount_total')), 2),
                'line_discount_total' => round(array_sum(array_column($items, 'line_discount_total')), 2),
                'bill_discount_total' => round($subtotal - $remaining, 2),
                'expense_total' => $expenseTotal,
                'net_total' => $finalNetTotal,
                // Known amounts only; null net_total continues to mean incomplete costs.
                // Saved separately so deletion reverses exactly the posted supplier debit.
                // total_cost includes expenses since these are real costs to the business.
                'total_cost' => $finalNetTotal,
                'free_goods_allocation' => $method,
            ],
        ];
    }

    private function rows(mixed $rows, string $path, bool $line): array
    {
        if (! is_array($rows)) {
            $this->fail($path, 'Discounts must be a list.');
        }
        $result = [];
        foreach (array_values($rows) as $index => $row) {
            $key = "{$path}.{$index}";
            if (! is_array($row) || ! in_array($row['type'] ?? null, ['fixed', 'percentage'], true)) {
                $this->fail("{$key}.type", 'Choose a fixed amount or a percentage.');
            }
            $label = $row['label'] ?? '';
            if (! is_string($label) || mb_strlen($label) > 100) {
                $this->fail("{$key}.label", 'Discount description must be at most 100 characters.');
            }
            $entry = [
                'label' => trim($label),
                'type' => $row['type'],
                'value' => $this->number($row['value'] ?? null, "{$key}.value", $row['type'] === 'percentage' ? 100 : 9e15, $row['type'] === 'percentage' ? 4 : 2),
            ];
            if ($line) {
                if (! in_array($row['scope'] ?? null, ['unit', 'line'], true)) {
                    $this->fail("{$key}.scope", 'Choose per charged unit or whole line.');
                }
                $entry['scope'] = $row['scope'];
            } else {
                foreach (['minimum_amount', 'minimum_quantity'] as $field) {
                    $entry[$field] = ($row[$field] ?? '') === '' || $row[$field] === null ? null
                        : $this->number($row[$field], "{$key}.{$field}", 9e15, $field === 'minimum_quantity' ? 4 : 2);
                }
            }
            $result[] = $entry;
        }

        return $result;
    }

    /** Largest remainder allocation reconciles every bill discount to the cent. */
    private function allocate(float $amount, array $balances): array
    {
        $total = array_sum($balances);
        $shares = array_fill(0, count($balances), 0.0);
        if ($amount <= 0 || $total <= 0) {
            return $shares;
        }
        $cents = (int) round($amount * 100);
        $fractions = [];
        $allocated = 0;
        foreach ($balances as $key => $balance) {
            $exact = $cents * $balance / $total;
            $whole = (int) floor($exact);
            $shares[$key] = (float) ($whole / 100);
            $allocated += $whole;
            $fractions[$key] = $exact - $whole;
        }
        arsort($fractions, SORT_NUMERIC);
        foreach (array_keys($fractions) as $key) {
            if ($allocated >= $cents) {
                break;
            }
            $shares[$key] = round($shares[$key] + 0.01, 2);
            $allocated++;
        }

        return $shares;
    }

    private function number(mixed $value, string $path, float $max, int $precision): float
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0 || (float) $value > $max) {
            $this->fail($path, "Enter a number between 0 and {$max}.");
        }

        return round((float) $value, $precision);
    }

    private function checkAmount(float $amount, float $remaining, string $path): void
    {
        if ($amount > $remaining) {
            $this->fail($path, 'Discount cannot exceed the remaining amount.');
        }
    }

    private function fail(string $path, string $message): never
    {
        throw ValidationException::withMessages([$path => $message]);
    }
}
