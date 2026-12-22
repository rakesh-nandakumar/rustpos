<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Models\Sales\Invoice;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

/**
 * The terminal prices the cart in the browser, and an instant ("optimistic")
 * sale is posted later with the total the cashier saw (`expected_total`). Any
 * arithmetic the browser and InvoiceService disagree on would send every such
 * sale to manager review, so the basis of VAT is pinned here: VAT is charged
 * on the line AFTER its discounts (the money the shop actually receives), and
 * the terminal's getters have to mirror that, not compute it on the gross.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
    setTenantSettings(['invoice_vat_enabled' => true]);
});

it('charges VAT on the discounted line, not the gross', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10, vatRate: 10);

    // 2 x 100 = 200 gross, 10% line discount = 20 off, net 180, VAT 10% of 180 = 18.
    $line = spLine($product, qty: 2, price: 100, overrides: ['discount_type' => 'percentage', 'discount_value' => 10]);

    $result = spPos()->completeCheckout(spPayload([$line], cash: 198));

    expect($result['ok'])->toBeTrue();

    $invoice = Invoice::firstOrFail();
    expect((float) $invoice->vat_total)->toBe(18.0)
        ->and((float) $invoice->net_total)->toBe(198.0)
        ->and((float) $invoice->balance)->toBe(0.0);
});

it('refuses a cash tender computed from VAT on the gross line', function (): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    spOpenShift($branch);
    $product = spStockedProduct($branch, price: 100, qty: 10, vatRate: 10);

    $line = spLine($product, qty: 2, price: 100, overrides: ['discount_type' => 'percentage', 'discount_value' => 10]);

    // What the terminal used to show: 200 - 20 + 10% of 200 = 200. The invoice
    // only owes 198, so a 200 split is rejected as an overpayment.
    $result = spPos()->completeCheckout(spPayload([$line], cash: 200));

    expect($result['ok'])->toBeFalse()
        ->and(Invoice::count())->toBe(0);
});

/**
 * Carts priced by the terminal's own getters (pos.blade.php: lineGross /
 * lineDiscount / lineNet / vatTotal / invoiceDiscountAmount / netTotal), picked
 * from a few hundred random ones as the hardest: percentage discounts on
 * fractional quantities, VAT at mixed rates, several lines, and a cart-level
 * discount on top. `net` and `vat` are exactly what the terminal quoted.
 *
 * Before the terminal rounded the way InvoiceService does, about one cart in a
 * hundred drifted a cent, which is enough for the server to refuse the tender
 * and park a perfectly good sale for manager review. If the terminal's
 * arithmetic is ever changed on purpose, recompute these from its getters.
 *
 * @return array<string, array<string, mixed>>
 */
dataset('terminal carts', [
    'cart of 6 lines with a percentage cart discount (total 17503.80)' => [
        'lines' => [
            ['qty' => 1, 'price' => 3618.38, 'vat' => 8, 'type' => 'percentage', 'value' => 38.49],
            ['qty' => 7.316, 'price' => 1185.07, 'vat' => 8, 'type' => 'percentage', 'value' => 38.84],
            ['qty' => 3.909, 'price' => 2853.62, 'vat' => 18, 'type' => 'fixed', 'value' => 1485.44],
            ['qty' => 0.311, 'price' => 2034.77, 'vat' => 15, 'type' => 'percentage', 'value' => 7.45],
            ['qty' => 0.251, 'price' => 786.88, 'vat' => 18, 'type' => 'percentage', 'value' => 24.68],
            ['qty' => 1, 'price' => 2907.44, 'vat' => 8, 'type' => null, 'value' => 0],
        ],
        'discount' => 926.68,
        'net' => 17503.8,
        'vat' => 1912.16,
    ],
    'cart of 6 lines with a fixed cart discount (total 68992.39)' => [
        'lines' => [
            ['qty' => 4.976, 'price' => 1363.72, 'vat' => 0, 'type' => 'fixed', 'value' => 163.11],
            ['qty' => 4.242, 'price' => 1047.79, 'vat' => 0, 'type' => 'percentage', 'value' => 25.53],
            ['qty' => 11, 'price' => 2122.01, 'vat' => 8, 'type' => 'percentage', 'value' => 49.24],
            ['qty' => 7.858, 'price' => 3803.61, 'vat' => 15, 'type' => 'fixed', 'value' => 1231.34],
            ['qty' => 4.729, 'price' => 3068.37, 'vat' => 5, 'type' => null, 'value' => 0],
            ['qty' => 6.256, 'price' => 1276.51, 'vat' => 12, 'type' => 'fixed', 'value' => 53.81],
        ],
        'discount' => 135.97,
        'net' => 68992.39,
        'vat' => 5623.25,
    ],
    'cart of 6 lines with a fixed cart discount (total 51085.17)' => [
        'lines' => [
            ['qty' => 5.958, 'price' => 2483.29, 'vat' => 15, 'type' => 'fixed', 'value' => 1127.69],
            ['qty' => 6, 'price' => 3179.74, 'vat' => 8, 'type' => null, 'value' => 0],
            ['qty' => 2.5, 'price' => 1684.82, 'vat' => 5, 'type' => 'percentage', 'value' => 51.41],
            ['qty' => 5, 'price' => 2398.09, 'vat' => 12, 'type' => 'percentage', 'value' => 15.05],
            ['qty' => 3.03, 'price' => 1259.23, 'vat' => 0, 'type' => null, 'value' => 0],
            ['qty' => 4.899, 'price' => 683.12, 'vat' => 18, 'type' => null, 'value' => 0],
        ],
        'discount' => 129.34,
        'net' => 51085.17,
        'vat' => 4664.81,
    ],
    'cart of 6 lines with a fixed cart discount (total 81935.64)' => [
        'lines' => [
            ['qty' => 8, 'price' => 3948.21, 'vat' => 0, 'type' => null, 'value' => 0],
            ['qty' => 0.155, 'price' => 2712.48, 'vat' => 12, 'type' => 'percentage', 'value' => 43.53],
            ['qty' => 2.549, 'price' => 2688.93, 'vat' => 5, 'type' => 'percentage', 'value' => 1.1],
            ['qty' => 3, 'price' => 2902.17, 'vat' => 18, 'type' => null, 'value' => 0],
            ['qty' => 12, 'price' => 3477.62, 'vat' => 8, 'type' => 'percentage', 'value' => 38.09],
            ['qty' => 7.282, 'price' => 769.97, 'vat' => 5, 'type' => 'fixed', 'value' => 139.89],
        ],
        'discount' => 27.69,
        'net' => 81935.64,
        'vat' => 4230.87,
    ],
    'cart of 6 lines with a percentage cart discount (total 30045.91)' => [
        'lines' => [
            ['qty' => 3.776, 'price' => 1680.79, 'vat' => 0, 'type' => null, 'value' => 0],
            ['qty' => 1.424, 'price' => 3547.55, 'vat' => 5, 'type' => 'percentage', 'value' => 20.91],
            ['qty' => 3, 'price' => 2107.43, 'vat' => 0, 'type' => 'fixed', 'value' => 380.67],
            ['qty' => 8.293, 'price' => 451.78, 'vat' => 8, 'type' => null, 'value' => 0],
            ['qty' => 8, 'price' => 2287.24, 'vat' => 5, 'type' => 'percentage', 'value' => 21.22],
            ['qty' => 6, 'price' => 55.27, 'vat' => 8, 'type' => 'percentage', 'value' => 50.2],
        ],
        'discount' => 5036.76,
        'net' => 30045.91,
        'vat' => 1233.47,
    ],
    'cart of 6 lines with a percentage cart discount (total 56086.39)' => [
        'lines' => [
            ['qty' => 6, 'price' => 98.64, 'vat' => 18, 'type' => 'fixed', 'value' => 32.78],
            ['qty' => 1.388, 'price' => 2966.06, 'vat' => 18, 'type' => null, 'value' => 0],
            ['qty' => 6, 'price' => 1270.77, 'vat' => 0, 'type' => 'percentage', 'value' => 6.39],
            ['qty' => 7.808, 'price' => 3927.87, 'vat' => 8, 'type' => 'fixed', 'value' => 211.42],
            ['qty' => 2.609, 'price' => 3676.1, 'vat' => 5, 'type' => 'fixed', 'value' => 1261.23],
            ['qty' => 6, 'price' => 2625.1, 'vat' => 5, 'type' => 'fixed', 'value' => 727.56],
        ],
        'discount' => 6284.63,
        'net' => 56086.39,
        'vat' => 4017.89,
    ],
]);

it('posts a terminal-priced cart at exactly the total the terminal quoted', function (array $lines, float $discount, float $net, float $vat): void {
    $branch = testBranch();
    $this->actingAs(spCashier($branch));
    $session = spOpenShift($branch);

    $items = [];
    foreach ($lines as $l) {
        $product = spStockedProduct($branch, price: $l['price'], qty: 100_000, vatRate: $l['vat']);

        $items[] = spLine($product, qty: $l['qty'], price: $l['price'], overrides: [
            'discount_type' => $l['type'],
            'discount_value' => $l['value'],
            'vat_rate' => $l['vat'],
        ]);
    }

    $payload = [
        'items' => $items,
        'payments' => [['method' => 'cash', 'amount' => $net]],
        'discount' => $discount,
    ];

    $response = $this->postJson(tenantUrl('pos/sales'), spEnvelope($session, [], $net, ['payload' => $payload]))->assertOk();

    // Posted, not parked — and to the cent, not merely "within tolerance".
    expect($response->json('status'))->toBe('posted');

    $invoice = Invoice::firstOrFail();
    expect(round((float) $invoice->net_total, 2))->toBe(round($net, 2))
        ->and(round((float) $invoice->vat_total, 2))->toBe(round($vat, 2))
        ->and((float) $invoice->balance)->toBe(0.0);
})->with('terminal carts');
