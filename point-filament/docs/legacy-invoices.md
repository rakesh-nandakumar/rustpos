# Legacy invoices

For paper invoices from before the system. Open **Sales → Invoices → Add legacy invoice** (the same page, `CreateLegacyInvoice`, serves the TA invoice list at `create-legacy`). It needs `isms_invoices.create`. A legacy invoice never touches stock, loyalty or the till: goods left long before the system.

## The page

Two full-width cards, one above the other.

**Invoice details** - customer (required), branch, the original invoice number, the invoice date, an optional time and a note. Enter moves to the next box.

- The **original invoice number is optional.** Left blank, the system numbers the invoice like any other (`I2612000001`). A number that is typed must be unique across invoices.
- The **invoice date is required** and cannot be in the future.
- The **time is optional.** With a time the invoice is stored to the minute; without one it sits at the start of that day, and the printed invoice and the paid seal show the date alone. A time later than now on today's date is refused.

**Products** - a keyboard desk like the GRN and the POS keyboard bill. Scan a barcode or type a name, SKU or code in the entry box and press Enter; the row opens at its quantity. Enter walks quantity, price, discount and back to the entry box. A new row starts from the branch's current price: type the price that was on the paper. A product with no price on file asks for one. Real products only; a switched-off product is refused. Scanning the same product again adds one more of it.

| Key | Does |
| --- | --- |
| `Enter` / `Shift+Enter` | next / previous box |
| `↑` `↓` `←` `→` | between rows and boxes |
| `Esc` | undo what was typed in the box |
| `6*` then a code | six of that product |
| `+` / `-` on an empty entry box | one more / one fewer of the last row |
| `%` in a row | a percentage discount on that line |
| `F2` | the entry box |
| `F6` | add a bill discount |
| `F8` | the "Already paid" box |
| `Ctrl+Del`, `Ctrl+Z` | remove the row, bring it back |
| `Ctrl+S` | save (Filament's own create shortcut) |

## Discounts

Shown only to users with `isms_invoices.discount`; the server refuses a discount from anyone else, however it is sent.

- **Per line:** a percentage of the line, or an amount off *each unit* (an amount of 5 on 4 units is 20 off). A line cannot go below zero.
- **On the bill:** as many named discounts as the paper shows (a trade discount, a cash discount...), each an amount or a percentage, taken off in the order entered, each from what is left after the one before. A percentage is of what is left, not of the goods. A discount that is more than what is left is refused, not trimmed.
- With no items, the invoice total is typed in and the bill discounts come off it.

The summary beside the grid shows goods, line discounts, each bill discount, the invoice total, the amount already paid and the balance still due. The browser's sums are the server's: `LegacyInvoiceTotals` (PHP) and `legacy-invoice-editor.js` are tested against each other.

## What is stored

Same shape as a POS invoice: `subtotal` is the goods before any discount, `discount` is every discount together (lines and bill), `net_total` is what is payable. Each item keeps its gross, discount type, value, amount and net. The invoice itself keeps only the bill discounts' total; the **audit log** entry `invoice.legacy_created` keeps each one's label, type, value and amount.

**Already paid** records an opening settlement dated the invoice date (`PaymentService::recordLegacyOpeningSettlement`); it cannot be more than the net total.

## Not covered

The regular **Create Invoice** and **Edit Invoice** forms (`InvoiceResource::form()`) still use the older layout.

## Tests

- `php vendor/bin/pest tests/Unit/LegacyInvoiceTotalsTest.php`
- `node --test tests/JavaScript/legacy-invoice-editor.test.mjs` (includes a parity run against the PHP calculator)
- `php vendor/bin/pest tests/Feature/Filament/InvoiceResourceTest.php --filter=legacy` (and the other legacy-named tests in that file)
