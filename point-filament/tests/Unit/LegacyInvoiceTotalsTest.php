<?php

use App\Support\Invoice\LegacyInvoiceTotals;

/**
 * What a legacy invoice comes to. tests/JavaScript/legacy-invoice-editor.test.mjs
 * holds the browser editor's live sums to this calculator.
 */
function legacyLine(float $quantity, float $price, ?string $type = null, float $value = 0): array
{
    return ['quantity' => $quantity, 'unit_price' => $price, 'discount_type' => $type, 'discount_value' => $value];
}

it('adds up lines with no discount', function (): void {
    $totals = LegacyInvoiceTotals::calculate([legacyLine(2, 150), legacyLine(1, 49.5)]);

    expect($totals['subtotal'])->toBe(349.5)
        ->and($totals['discount'])->toBe(0.0)
        ->and($totals['net_total'])->toBe(349.5)
        ->and($totals['lines'][0])->toMatchArray(['gross_total' => 300.0, 'discount_amount' => 0.0, 'line_total' => 300.0, 'discount_type' => null]);
});

it('takes a percentage off the line, or an amount off each unit', function (): void {
    $totals = LegacyInvoiceTotals::calculate([
        legacyLine(3, 100, 'percentage', 10),  // 10% of 300
        legacyLine(4, 50, 'fixed', 5),         // 5 off each of 4
    ]);

    expect($totals['lines'][0])->toMatchArray(['gross_total' => 300.0, 'discount_amount' => 30.0, 'line_total' => 270.0, 'discount_type' => 'percentage'])
        ->and($totals['lines'][1])->toMatchArray(['gross_total' => 200.0, 'discount_amount' => 20.0, 'line_total' => 180.0, 'discount_type' => 'fixed'])
        ->and($totals['subtotal'])->toBe(500.0)
        ->and($totals['line_discount_total'])->toBe(50.0)
        ->and($totals['discount'])->toBe(50.0)
        ->and($totals['net_total'])->toBe(450.0);
});

it('counts an amount typed with no kind as an amount off each unit', function (): void {
    $totals = LegacyInvoiceTotals::calculate([legacyLine(2, 100, null, 15)]);

    expect($totals['lines'][0])->toMatchArray(['discount_type' => 'fixed', 'discount_amount' => 30.0, 'line_total' => 170.0]);
});

it('never takes a line below nothing', function (): void {
    $totals = LegacyInvoiceTotals::calculate([legacyLine(2, 10, 'fixed', 15), legacyLine(1, 80, 'percentage', 150)]);

    expect($totals['lines'][0]['line_total'])->toBe(0.0)
        ->and($totals['lines'][0]['discount_amount'])->toBe(20.0)
        ->and($totals['lines'][1]['line_total'])->toBe(0.0)
        ->and($totals['net_total'])->toBe(0.0);
});

it('takes the bill discounts off in order, each from what the ones above it leave', function (): void {
    $totals = LegacyInvoiceTotals::calculate(
        [legacyLine(10, 100)],
        [
            ['label' => 'Trade', 'type' => 'percentage', 'value' => 10], // 10% of 1000 = 100
            ['label' => 'Cash', 'type' => 'fixed', 'value' => 50],       // 50
            ['label' => '', 'type' => 'percentage', 'value' => 10],      // 10% of 850 = 85
        ],
    );

    expect(array_column($totals['bill_discounts'], 'amount'))->toBe([100.0, 50.0, 85.0])
        ->and($totals['bill_discounts'][0])->toMatchArray(['index' => 0, 'label' => 'Trade', 'type' => 'percentage', 'value' => 10.0])
        ->and($totals['bill_discount_total'])->toBe(235.0)
        ->and($totals['discount'])->toBe(235.0)
        ->and($totals['net_total'])->toBe(765.0);
});

it('takes bill discounts off what the line discounts leave', function (): void {
    $totals = LegacyInvoiceTotals::calculate(
        [legacyLine(10, 100, 'percentage', 20)],            // 1000 - 200 = 800
        [['type' => 'percentage', 'value' => 10]],          // 10% of 800
    );

    expect($totals['line_discount_total'])->toBe(200.0)
        ->and($totals['bill_discount_total'])->toBe(80.0)
        ->and($totals['discount'])->toBe(280.0)
        ->and($totals['net_total'])->toBe(720.0);
});

it('skips a bill discount row with no amount and reports the others by their place', function (): void {
    $totals = LegacyInvoiceTotals::calculate(
        [legacyLine(1, 200)],
        [['type' => 'fixed', 'value' => ''], ['label' => ' Loyal customer ', 'type' => 'fixed', 'value' => 20]],
    );

    expect($totals['bill_discounts'])->toHaveCount(1)
        ->and($totals['bill_discounts'][0])->toMatchArray(['index' => 1, 'label' => 'Loyal customer', 'amount' => 20.0]);
});

it('never takes a bill discount past what is left', function (): void {
    $totals = LegacyInvoiceTotals::calculate([legacyLine(1, 100)], [['type' => 'fixed', 'value' => 80], ['type' => 'fixed', 'value' => 80]]);

    expect(array_column($totals['bill_discounts'], 'amount'))->toBe([80.0, 20.0])
        ->and($totals['net_total'])->toBe(0.0);
});

it('lets an entered total stand alone when there are no lines', function (): void {
    $totals = LegacyInvoiceTotals::calculate([], [['label' => 'Settlement', 'type' => 'percentage', 'value' => 5]], 5000);

    expect($totals['lines'])->toBe([])
        ->and($totals['subtotal'])->toBe(5000.0)
        ->and($totals['bill_discount_total'])->toBe(250.0)
        ->and($totals['net_total'])->toBe(4750.0);
});

it('ignores the entered total once there are lines', function (): void {
    $totals = LegacyInvoiceTotals::calculate([legacyLine(1, 100)], [], 9999);

    expect($totals['subtotal'])->toBe(100.0)->and($totals['net_total'])->toBe(100.0);
});

it('rounds each step to two decimals, half up', function (): void {
    $totals = LegacyInvoiceTotals::calculate(
        [legacyLine(3, 33.33, 'percentage', 7.5), legacyLine(2.5, 19.99)],
        [['type' => 'fixed', 'value' => 1.01]],
    );

    // 99.99 less 7.499... = 7.50; 2.5 x 19.99 = 49.975 -> 49.98.
    expect($totals['lines'][0])->toMatchArray(['gross_total' => 99.99, 'discount_amount' => 7.5, 'line_total' => 92.49])
        ->and($totals['lines'][1]['gross_total'])->toBe(49.98)
        ->and($totals['subtotal'])->toBe(149.97)
        ->and($totals['net_total'])->toBe(round(149.97 - 7.5 - 1.01, 2));
});
