<?php

use App\Models\Central\CustomInvoiceTemplate;
use App\Support\Invoice\InvoiceBusiness;
use App\Support\Invoice\InvoiceDocument;
use App\Support\Invoice\InvoiceDocumentLine;
use App\Support\Invoice\SampleInvoice;

$business = new InvoiceBusiness(
    name: 'Ravi\'s "Best" Tools & <Spares>',
    logo: 'https://files.example/logo.png?a=1&b=2',
    address: "12/3, Temple Road,\nBadulla",
    phone: '055 222 3344',
    email: 'sales@example.test',
    website: 'example.test',
    registrationNo: 'PV 12345',
    taxRegistrationNo: '100200300-7000',
    tin: '100200300',
    description: 'Hardware, paints & more',
    branches: [['label' => 'badulla main ', 'address' => '12/3 Temple Rd <Badulla>', 'phone' => '055 111']],
    vatEnabled: true,
    footerNote: "Thank you!\n<b>Come again</b>",
);

/** A copy of a document with other values. */
$change = function (InvoiceDocument|InvoiceDocumentLine $of, array $values): object {
    return new ($of::class)(...[...get_object_vars($of), ...$values]);
};

$line = fn (string $name, float $quantity, float $price, array $values = []) => new InvoiceDocumentLine(...[
    'name' => $name, 'sku' => null, 'quantity' => $quantity, 'unit' => null, 'unitPrice' => $price, 'grossTotal' => round($quantity * $price, 2),
    'discountType' => null, 'discountValue' => 0.0, 'discountAmount' => 0.0, 'lineTotal' => round($quantity * $price, 2), 'vatRate' => 0.0, 'vatAmount' => 0.0,
    ...$values,
]);

$sample = fn () => $change(SampleInvoice::build($business), ['meta' => [
    'branch' => 'Badulla Main', 'branchAddress' => 'No 1', 'branchPhone' => null, 'channel' => 'till', 'till' => 'Counter <02>', 'rep' => "M. O'Neil",
]]);

// A walk-in's small bill: no VAT, no customer, no note, nothing discounted.
$small = fn () => $change(SampleInvoice::build(new InvoiceBusiness), [
    'physicalReference' => null, 'customer' => ['name' => 'Walk-in', 'phone' => null, 'email' => null, 'nic' => null, 'address' => null, 'deliveryAddress' => null, 'isRegistered' => false],
    'meta' => [], 'lines' => [$line('Nails 2"', 0.25, 480.0, ['unit' => 'KG'])], 'vatBreakdown' => [], 'discountBreakdown' => [],
    'payments' => [['method' => 'Cash', 'reference' => null, 'amount' => 500.0, 'status' => null, 'pending' => false]],
    'grossSubtotal' => 120.0, 'lineDiscountTotal' => 0.0, 'invoiceDiscountTotal' => 0.0, 'vatTotal' => 0.0, 'netTotal' => 120.0, 'paidAmount' => 120.0,
    'balance' => 0.0, 'tenderedAmount' => 500.0, 'changeAmount' => 380.0, 'note' => null, 'isSample' => false, 'paymentStatus' => 'Paid', 'orderStatus' => null, 'amendedFrom' => null,
]);

$empty = fn () => $change($small(), ['number' => '', 'lines' => [], 'payments' => [], 'grossSubtotal' => 0.0, 'netTotal' => 0.0, 'paidAmount' => 0.0,
    'tenderedAmount' => null, 'changeAmount' => null, 'paymentStatus' => null, 'currencySymbol' => '$']);

// Thirty lines over several pages, a bundle, an exchange, loyalty points and employees.
$long = function () use ($sample, $change, $line) {
    $lines = [];
    for ($i = 1; $i <= 30; $i++) {
        $discount = $i % 3 === 0 ? round($i * 1.115, 2) : 0.0;
        $lines[] = $line("Item {$i} — ".str_repeat('රතු "long" name ', $i % 5), $i / 4, 99.995 * $i, [
            'sku' => "SKU-{$i}", 'unit' => $i % 2 ? 'EACH' : null, 'discountType' => $i % 2 ? 'percentage' : 'fixed', 'discountValue' => $i * 1.25, 'discountAmount' => $discount,
            'serialNumber' => $i % 7 ? null : "SN<{$i}>", 'batchNumber' => $i % 4 ? null : "B{$i}", 'batchExpiry' => $i % 8 ? null : '01 Jan 2027',
            'bundleName' => $i > 20 ? 'Starter & kit' : null, 'bundleGroupKey' => $i > 20 ? 'g1' : null, 'dealDiscountAmount' => $i === 9 ? 1.0 : 0.0,
        ]);
    }
    $sum = fn (string $name) => round(array_sum(array_map(fn ($line) => $line->$name, $lines)), 2);

    return $change($sample(), [
        'lines' => $lines, 'grossSubtotal' => $sum('grossTotal'), 'lineDiscountTotal' => $sum('discountAmount'), 'netTotal' => 1234567.89, 'paidAmount' => 1234567.89, 'balance' => 0.0,
        'isSample' => false, 'paymentStatus' => 'Paid', 'loyalty' => ['earned' => 12.5, 'balance' => 1200.0, 'tier' => 'Gold <1>', 'expires_at' => new Illuminate\Support\Carbon('2027-01-31 00:00:00')],
        'employees' => [['name' => 'Nimal & Co', 'id' => 4], ['name' => 'Kamala', 'id' => 5]],
        'exchange' => ['originalInvoice' => 'I260001', 'returnNumber' => 'R-7', 'returned' => [['name' => 'Old "drill"', 'quantity' => 1.5]], 'replacement' => [['name' => 'New drill', 'quantity' => 2.0]],
            'amount' => 1500.0, 'replacementTotal' => 1200.5, 'payable' => 0.0, 'cashBack' => 299.5],
    ]);
};
$quantities = fn (InvoiceDocument $doc) => ['@json' => $doc->exchange === null ? [] : [
    'doc.exchange.returned.0.invoice_document_quantity_text' => InvoiceDocument::quantityText($doc->exchange['returned'][0]['quantity']),
    'doc.exchange.replacement.0.invoice_document_quantity_text' => InvoiceDocument::quantityText($doc->exchange['replacement'][0]['quantity']),
]];

$template = fn (array $values) => (new CustomInvoiceTemplate)->forceFill(['paper_size' => 'a4', 'item_columns' => CustomInvoiceTemplate::defaultItemColumns(), ...$values]);
$design = [
    ['id' => 'a', 'type' => 'text', 'content' => 'Hello <b>"you"</b>', 'x' => 1.5, 'y' => 2],
    ['id' => 'b', 'type' => 'image', 'variable' => 'logo', 'x' => 0, 'y' => 10, 'width' => 30.25, 'height' => 12],
    ['id' => 'c', 'type' => 'divider', 'y' => 20], ['id' => 'd', 'type' => 'spacer'],
    ['id' => 'e', 'type' => 'items_table', 'style' => ['fontFamily' => 'Arial', 'fontSize' => 12, 'textAlign' => 'right', 'color' => '#123456', 'fontWeight' => 'bold']],
    ...array_map(fn ($name) => ['id' => $name, 'type' => 'variable', 'variable' => $name], ['business_name', 'invoice_number', 'invoice_date', 'invoice_title', 'customer_name', 'customer_phone',
        'branch', 'rep', 'subtotal', 'line_discount', 'invoice_discount', 'vat', 'total', 'paid', 'balance', 'tendered', 'change', 'logo', 'something_else']),
];

$cases = fn (array $more = []) => [
    'sample' => fn () => ['doc' => $sample(), ...$more],
    'preview of an empty letterhead' => fn () => ['doc' => SampleInvoice::build(new InvoiceBusiness), 'preview' => true, ...$more],
    'preview' => fn () => ['doc' => $sample(), 'preview' => true, ...$more],
    'small' => fn () => ['doc' => $small(), ...$more],
    'empty' => fn () => ['doc' => $empty(), ...$more],
    'long' => fn () => ['doc' => $doc = $long(), 'showDiscountDetails' => true, ...$more, ...$quantities($doc)],
];

$document = fn (InvoiceDocument $doc, array $values) => fn () => ['doc' => $doc, 'paper' => 'a4', 'invoiceKey' => 7, 'template' => 'default', 'customTemplate' => null,
    'showDiscountDetails' => false, 'embed' => false, ...$values,
    '@json' => ['invoices_print_url' => route('invoices.print', ['invoice' => 7, 'paper' => ($values['paper'] ?? 'a4') === 'a4' ? 'thermal80' : 'a4', 'preview' => ($values['embed'] ?? false) ? 1 : null]), ...$values['@json'] ?? []]];

return [
    'invoices.print.a4' => $cases(),
    'invoices.print.thermal80' => $cases(),
    'invoices.print.template2.a4' => $cases(),
    'invoices.print.template2.thermal80' => $cases(),
    'invoices.print.template3.a4' => $cases(),
    'invoices.print.template3.thermal80' => $cases(),
    'invoices.print.custom.layout' => [
        'a4' => fn () => ['doc' => $long(), 'template' => $template(['layout' => $design])],
        'thermal, all columns' => fn () => ['doc' => $small(), 'template' => $template(['layout' => $design, 'paper_size' => 'thermal80',
            'item_columns' => array_map(fn ($column) => [...$column, 'visible' => true], CustomInvoiceTemplate::defaultItemColumns())])],
        'no columns, no logo' => fn () => ['doc' => $empty(), 'template' => $template(['layout' => $design, 'item_columns' => null])],
    ],
    'invoices.print.document' => [
        'a4' => $document($sample(), []),
        'thermal, embedded' => $document($small(), ['paper' => 'thermal80', 'embed' => true]),
        'template 2 with discounts' => $document($long(), ['template' => 'template2', 'showDiscountDetails' => true, ...$quantities($long())]),
        'template 3 thermal' => $document($sample(), ['template' => 'template3', 'paper' => 'thermal80']),
        'own design' => $document($small(), ['template' => '12', 'customTemplate' => $template(['layout' => $design])]),
    ],
    'invoices.print.partials.paid-seal' => [
        'dated' => fn () => ['sealDate' => '14/08/2026 14:32 pm'],
        'undated' => fn () => [],
        'odd' => fn () => ['sealDate' => 'é <1>'],
    ],
    'invoices.print.partials.thermal80-style' => ['plain' => fn () => []],
    'invoices.print.partials.exchange' => [
        'none' => fn () => ['doc' => $small()],
        'narrow' => fn () => ['doc' => $doc = $long(), ...$quantities($doc)],
        'wide' => fn () => ['doc' => $doc = $long(), 'wide' => true, 'showReplacementItems' => false, 'deductionFirst' => true, ...$quantities($doc)],
        'no cash back' => fn () => ['doc' => $doc = $change($long(), ['exchange' => [...$long()->exchange, 'originalInvoice' => null, 'cashBack' => 0.0, 'payable' => 0.5]]), ...$quantities($doc)],
    ],
];
