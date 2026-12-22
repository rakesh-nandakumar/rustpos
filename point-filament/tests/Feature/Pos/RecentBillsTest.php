<?php

require_once __DIR__.'/SyncHelpers.php';

use App\Filament\Pages\Pos;
use App\Filament\Resources\ReturnResource;
use App\Models\Sales\Invoice;
use App\Services\Pos\PosSaleResponse;
use App\Services\Returns\ReturnableSale;
use App\Support\Invoice\InvoiceCode;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The till's bills for F2 (the last bill) and F3 (reprint a bill):
 * Pos::recentBills().
 */
beforeEach(function (): void {
    $this->seed([MenuSeeder::class, PermissionsAndRolesSeeder::class, LookupSeeder::class]);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $this->branch = testBranch();
    $this->actingAs(spCashier($this->branch, 'pos.access', 'pos.checkout'));
    $this->shift = spOpenShift($this->branch);
    $this->product = spStockedProduct($this->branch, price: 100, qty: 50);
});

/** Rings up a cash sale of $qty at 100 each, and returns its invoice. */
function rbSale($test, float $qty = 1): Invoice
{
    $result = spPos()->completeCheckout(spPayload([spLine($test->product, $qty, 100)], cash: 100 * $qty));
    expect($result['ok'] ?? false)->toBeTrue();

    return Invoice::findOrFail($result['invoice_id']);
}

it('lists this shift\'s bills newest first, with what the last bill and the reprint list show', function (): void {
    $first = rbSale($this);
    $second = rbSale($this, 2);

    $result = spPos()->recentBills();
    expect($result['ok'])->toBeTrue()
        ->and(array_column($result['bills'], 'id'))->toBe([$second->id, $first->id])
        ->and($result['bills'][0])->toMatchArray([
            'invoice_number' => $second->invoice_number, 'this_shift' => true, 'total' => 200.0, 'paid' => 200.0,
            'items' => 1, 'customer' => null, 'can_print' => true,
        ])
        // F2: just the last one.
        ->and(array_column(spPos()->recentBills(null, 1)['bills'], 'id'))->toBe([$second->id]);
});

it('finds any shift\'s bill by its number, and leaves voided sales out', function (): void {
    $earlier = rbSale($this);
    // A later shift at another till of the branch.
    $this->shift = spOpenShift($this->branch);
    $now = rbSale($this);

    expect(array_column(spPos()->recentBills()['bills'], 'id'))->toBe([$now->id]);

    $found = spPos()->recentBills($earlier->invoice_number)['bills'];
    expect(array_column($found, 'id'))->toBe([$earlier->id])
        ->and($found[0]['this_shift'])->toBeFalse()
        // Wildcards in what is typed are matched as themselves.
        ->and(spPos()->recentBills('%')['bills'])->toBe([]);

    // A sale taken back (voided) is not a bill to print any more.
    $now->delete();
    expect(spPos()->recentBills()['bills'])->toBe([]);
});

it('answers only a cashier at an open till', function (): void {
    $this->actingAs(userWithPermissions('dashboard.access'));
    expect(fn () => (new Pos)->recentBills())->toThrow(HttpException::class);

    $this->actingAs(spCashier($this->branch, 'pos.access'));
    session()->forget('pos_till_id');
    expect((new Pos)->recentBills())->toMatchArray(['ok' => false, 'message' => 'Open the till to see its bills.']);
});

it('renders the reprint dialog and the new keys on the till', function (): void {
    $this->get(tenantUrl('/app/pos'))
        ->assertOk()
        ->assertSee('Reprint a bill')
        ->assertSee('Bill number, or scan the receipt')
        ->assertSee("Search or scan barcode… (F1)", false)
        ->assertSee('Clear Cart')
        ->assertSee('(F6)', false);
});

it('prints the invoice barcode as digits only, and finds a sale from either number scanned that way', function (): void {
    expect(InvoiceCode::barcode('I2611000123'))->toBe('2611000123')
        ->and(InvoiceCode::barcode('T3261100041'))->toBe('3261100041')
        ->and(InvoiceCode::barcode('INV-0007'))->toBe('INV-0007')
        // 10 digits: an invoice number first; longer: a bill number (a two-digit till) first.
        ->and(InvoiceCode::candidates('2611000123'))->toBe([
            ['invoice_number', '2611000123'], ['offline_reference', '2611000123'],
            ['invoice_number', 'I2611000123'], ['offline_reference', 'T2611000123'],
        ])
        ->and(array_slice(InvoiceCode::candidates('12261100041'), 2))->toBe([['offline_reference', 'T12261100041'], ['invoice_number', 'I12261100041']]);

    $invoiceSale = rbSale($this);
    $billSale = rbSale($this);
    $invoiceSale->forceFill(['invoice_number' => 'I2611000123', 'offline_reference' => null])->save();
    // A one-digit till's bill number is 10 digits too: whichever exists is the sale.
    $billSale->forceFill(['invoice_number' => 'I2611000124', 'offline_reference' => 'T3261100041'])->save();
    $twoDigitTill = rbSale($this);
    $twoDigitTill->forceFill(['invoice_number' => 'I2611000125', 'offline_reference' => 'T12261100007'])->save();

    expect(ReturnableSale::byCode('2611000123')?->id)->toBe($invoiceSale->id)
        ->and(ReturnableSale::byCode('3261100041')?->id)->toBe($billSale->id)
        ->and(ReturnableSale::byCode('12261100007')?->id)->toBe($twoDigitTill->id)
        // Typed in full, with its letter, it still works.
        ->and(ReturnableSale::byCode('I2611000124')?->id)->toBe($billSale->id)
        ->and(ReturnableSale::byCode('t3261100041')?->id)->toBe($billSale->id)
        ->and(ReturnableSale::byCode('9999999999'))->toBeNull();

    // The Returns invoice search and the till's reprint list find it the same way.
    expect(array_keys(ReturnResource::invoiceOptionsFor(null, null, '3261100041')))->toContain($billSale->id);
    $found = spPos()->recentBills('3261100041')['bills'];
    expect(array_column($found, 'id'))->toBe([$billSale->id])
        ->and($found[0]['codes'])->toContain('3261100041');

    // The receipt's barcode carries the digits, not the letter.
    $html = PosSaleResponse::receiptHtml($invoiceSale->id, 'thermal80');
    $digits = (new Picqer\Barcode\BarcodeGeneratorSVG)->getBarcode('2611000123', Picqer\Barcode\BarcodeGeneratorSVG::TYPE_CODE_128, 6, 80);
    expect($html)->toContain('I2611000123')
        ->and(substr_count($html, '<rect'))->toBe(substr_count($digits, '<rect'));
});
