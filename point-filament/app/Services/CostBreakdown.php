<?php

namespace App\Services;

use App\Models\Catalog\Product;
use App\Models\Inventory\Grn;
use App\Models\Inventory\GrnItem;
use App\Models\Lookups\GrnStatus;
use App\Support\Pricing\PriceLevels;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Builder;

/**
 * How a received product's Cost Price was arrived at, step by step, from the
 * figures saved on its GRN line:
 *
 *   Supplier Price
 *     − unit and line discounts, in the order they were given
 *     − its share of the bill discounts
 *     = net price per unit paid for
 *     ÷ spread over every unit received, free goods included
 *     = Cost Price   (or the Cost Price entered, where the workspace allows it)
 *     + markup
 *     = Minimum Selling Price … Cashier Discount Limit … Selling Price
 *
 * Read-only: GrnDiscountCalculator is what works the figures out, and
 * resources/js/grn-editor.js shows the same steps live while a GRN is entered.
 */
class CostBreakdown
{
    public function __construct(
        private readonly UnitConversionService $units,
        private readonly PriceSettings $settings,
    ) {}

    /**
     * A product's latest confirmed receipts, newest first, each with its
     * breakdown — from the branches the viewer can see.
     *
     * @return list<array{grn_number: string, supplier: string|null, branch: string|null, date: string|null, quantity: string, breakdown: array<string, mixed>}>
     */
    public function recentFor(Product $product, int $limit = 5): array
    {
        return GrnItem::query()
            ->where('product_id', $product->id)
            ->whereHas('grn', fn (Builder $query) => $query->where('grn_status_id', GrnStatus::CONFIRMED))
            ->with(['grn.supplier:id,name', 'grn.branch:id,name', 'product', 'unit'])
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (GrnItem $item): array => [
                'grn_number' => (string) $item->grn?->grn_number,
                'supplier' => $item->grn?->supplier?->name,
                'branch' => $item->grn?->branch?->name,
                'date' => $item->grn?->confirmed_at?->format('d M Y'),
                'quantity' => Quantity::format($item->quantity, $item->unit),
                'breakdown' => $this->forItem($item),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{
     *   steps: list<array{label: string, detail: string|null, line: float|null, unit: float|null, kind: string}>,
     *   received: float, free: float, charged: float,
     *   cost: float|null, markup: float|null, minimum: float|null, minimum_entered: bool, limit: float|null, selling: float|null,
     *   margin: float|null, margin_percent: float|null
     * }
     */
    public function forItem(GrnItem $item): array
    {
        $received = (float) $item->quantity;
        $free = (float) $item->free_quantity;
        $entered = $item->batch_cost === null && $item->unit_cost === null && $item->cost_override !== null;
        // A Cost Price typed in on its own already covers every unit received.
        $charged = $entered ? $received : round($received - $free, 4);

        $steps = $entered ? $this->enteredSteps($item, $received) : $this->calculatedSteps($item, $received, $free, $charged);

        $cost = $this->baseCost($item);
        $markup = $item->markup_percentage ?? $item->product?->markup_percentage;
        $enteredMinimum = $item->min_sale_price_entered ? $item->min_sale_price : null;
        $levels = PriceLevels::resolve($item->sale_price, $cost, $markup, $item->discount_limit_price, $this->settings->cashierDiscountShare(), $enteredMinimum);
        $selling = $item->sale_price === null ? null : (float) $item->sale_price;

        return [
            'steps' => $steps,
            'received' => $received,
            'free' => $free,
            'charged' => $charged,
            'cost' => $cost,
            'markup' => $markup === null ? null : (float) $markup,
            'minimum' => $item->min_sale_price !== null ? (float) $item->min_sale_price : PriceLevels::minimumPrice($cost, $markup),
            'minimum_entered' => (bool) $item->min_sale_price_entered,
            'limit' => $levels->limit,
            'selling' => $selling,
            'margin' => $selling === null || $cost === null ? null : round($selling - $cost, 2),
            'margin_percent' => $selling === null || $selling <= 0 || $cost === null ? null : round(($selling - $cost) / $selling * 100, 2),
        ];
    }

    /** @return list<array{label: string, detail: string|null, line: float|null, unit: float|null, kind: string}> */
    private function enteredSteps(GrnItem $item, float $received): array
    {
        $override = (float) $item->cost_override;

        return [$this->step('Cost Price entered', 'No Supplier Price was given, so there was nothing to calculate.', $override * $received, $override, 'total')];
    }

    /** @return list<array{label: string, detail: string|null, line: float|null, unit: float|null, kind: string}> */
    private function calculatedSteps(GrnItem $item, float $received, float $free, float $charged): array
    {
        $price = $item->batch_cost ?? $item->unit_cost;

        if ($price === null) {
            return [];
        }

        $price = (float) $price;
        $each = fn (float $amount): ?float => $charged > 0 ? round($amount / $charged, 6) : null;

        $steps = [$this->step(
            'Supplier Price',
            $this->quantity($charged).' charged'.($free > 0 ? ' (plus '.$this->quantity($free).' free)' : ''),
            round($price * $charged, 2),
            $price,
            'start',
        )];

        foreach ($item->discounts ?? [] as $row) {
            $amount = (float) ($row['amount'] ?? 0);
            $steps[] = $this->step(
                ($row['scope'] ?? 'line') === 'unit' ? 'Unit discount' : 'Line discount',
                $this->discountDetail($row),
                -$amount,
                $each(-$amount),
                'minus',
            );
        }

        $billShare = (float) $item->bill_discount_total;

        if ($billShare > 0) {
            $steps[] = $this->step('Bill discounts', $this->billDetail($item->grn), -$billShare, $each(-$billShare), 'minus');
        }

        $expenseShare = (float) ($item->expense_total ?? 0);

        if ($expenseShare > 0) {
            $steps[] = $this->step('Expenses', $this->expenseDetail($item->grn), $expenseShare, $each($expenseShare), 'add');
        }

        if ($item->net_total === null) {
            return $steps;
        }

        $net = (float) $item->net_total;
        $calculated = $item->calculated_unit_cost !== null
            ? (float) $item->calculated_unit_cost
            : ($received > 0 ? round($net / $received, 6) : null);

        if ($charged > 0 && (count($steps) > 1 || $free > 0)) {
            $steps[] = $this->step('Net price', 'After every discount, per unit paid for', $net, $each($net), 'subtotal');
        }

        if ($calculated !== null && $this->sharesWholeBill($item)) {
            $share = round($calculated * $received, 2);
            $steps[] = $this->step(
                'Free goods across the bill',
                'The net bill is shared over every unit on it, free goods included',
                round($share - $net, 2),
                $charged > 0 ? round($calculated - $net / $charged, 6) : $calculated,
                'adjust',
            );
        } elseif ($calculated !== null && $free > 0) {
            $steps[] = $this->step(
                'Free goods',
                'Spread over '.$this->quantity($received).' received ('.$this->quantity($charged).' charged + '.$this->quantity($free).' free)',
                0.0,
                $charged > 0 ? round($calculated - $net / $charged, 6) : 0.0,
                'adjust',
            );
        }

        $steps[] = $this->step(
            $item->cost_override === null ? 'Cost Price' : 'Calculated cost',
            null,
            $calculated === null ? null : round($calculated * $received, 2),
            $calculated,
            $item->cost_override === null ? 'total' : 'subtotal',
        );

        if ($item->cost_override !== null) {
            $override = (float) $item->cost_override;
            $steps[] = $this->step('Cost Price entered', 'Entered on the GRN in place of the calculated cost', round($override * $received, 2), $override, 'total');
        }

        return $steps;
    }

    /** The line's final cost per base unit — what its stock is valued at. */
    private function baseCost(GrnItem $item): ?float
    {
        if ($item->effective_unit_cost === null) {
            return null;
        }

        $factor = $item->product && $item->unit_id
            ? $this->units->toBaseUnit($item->product, (int) $item->unit_id, 1.0)
            : 1.0;

        return $factor > 0 ? round((float) $item->effective_unit_cost / $factor, 6) : null;
    }

    private function sharesWholeBill(GrnItem $item): bool
    {
        return $item->grn?->free_goods_allocation === GrnDiscountCalculator::FREE_GOODS_BILL
            && $item->calculated_unit_cost !== null
            && $item->net_total !== null
            && abs(round((float) $item->calculated_unit_cost * (float) $item->quantity, 2) - (float) $item->net_total) >= 0.01;
    }

    /** @param  array<string, mixed>  $row */
    private function discountDetail(array $row): string
    {
        $value = $this->quantity((float) ($row['value'] ?? 0));
        $text = ($row['type'] ?? 'fixed') === 'percentage'
            ? $value.'% of '.number_format((float) ($row['basis'] ?? 0), 2)
            : number_format((float) ($row['value'] ?? 0), 2).(($row['scope'] ?? 'line') === 'unit' ? ' a unit' : ' off the line');

        return filled($row['label'] ?? null) ? $row['label'].' — '.$text : $text;
    }

    private function billDetail(?Grn $grn): string
    {
        $names = collect($grn?->discounts ?? [])
            ->filter(fn (array $row): bool => ($row['eligible'] ?? true) !== false)
            ->map(fn (array $row): string => filled($row['label'] ?? null) ? $row['label'] : 'Bill discount')
            ->unique()
            ->implode(', ');

        return $names === '' ? "This line's share" : "This line's share of: {$names}";
    }

    private function expenseDetail(?Grn $grn): string
    {
        $names = collect($grn?->expenses ?? [])
            ->map(fn (array $row): string => filled($row['name'] ?? null) ? $row['name'] : 'Expense')
            ->implode(', ');

        return $names === '' ? "This line's share" : "This line's share of: {$names}";
    }

    private function quantity(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ','), '0'), '.');
    }

    /** @return array{label: string, detail: string|null, line: float|null, unit: float|null, kind: string} */
    private function step(string $label, ?string $detail, ?float $line, ?float $unit, string $kind): array
    {
        return ['label' => $label, 'detail' => $detail, 'line' => $line, 'unit' => $unit, 'kind' => $kind];
    }
}
