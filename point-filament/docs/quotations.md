# Bulk sales quotations

Open **Sales → Quotations**. Choose a branch and, optionally, a customer: a quotation without one is for a walk-in customer. Add products with the single **Add products** box, as on the POS and GRN screens: type a name, SKU or barcode and pick a suggestion, or scan a barcode anywhere on the form. Scanning a product already on the quotation adds one more of it; a carton's own barcode adds the carton's size in base units. There are no category filters on the form.

The newest recorded stock-lot selling price at the selected branch fills the unit price, including when stock has sold out. Out-of-stock products can be quoted: the editor shows the stock on hand and warns when the sale will take it below zero. Prices can be edited, including to zero; a product with no recorded price needs an explicit price. Quantities use the product's base unit. Quotations do not reserve stock or take money.

Where unlisted items are enabled (Master Control → POS), **+ Unlisted item** adds a line for something not in the product list: a name, an optional unit, a quantity and a price. It carries no VAT and no stock, as at the till.

Each catalogue line stores the product identity, quantity, original reference price, agreed unit price and VAT snapshot. Totals are calculated on the server.

## Approval and expiry

- Draft quotations can be edited and printed.
- Confirmation requires `isms_quotations.confirm` and an explicit native confirmation dialog.
- An empty expiry means no expiry. At the exact expiry timestamp a quotation can no longer be sent to the POS. Edit the date/time or clear it; any edit returns the quotation to Draft and clears approval, so it must be confirmed again.

## Completing a quotation at the POS

A quotation is never invoiced from the Quotations screen. **Send to POS** (permission `isms_quotations.invoice`, on a confirmed quotation) parks it at its branch's till as a held sale, at the quoted prices, and marks it **Sent to POS**. A user who can use the POS is taken straight there with it in the cart; otherwise any cashier at that branch resumes it from **Held sales**, where it is labelled with the quotation number.

The dialog lists cost warnings first (out-of-stock or short products, unknown costs, prices below cost) and asks for them to be approved. Sending again replaces the held sale still waiting at the till. Editing the quotation takes it off the till and returns it to Draft.

At the till the cashier can review and change the sale as any other: change quantities, add or remove items, add a discount or edit a price. Each quoted line sells at its quoted price whatever its lot's price is now, with no automatic deal; the sale gets no "Spend & Save" cart discount; and the quoted price counts as approved for the cashier discount limits (a discount added on top of it does not). A price the cashier edits replaces the quoted price and is saved to the lot, as any POS price edit is. The quotation's sale is posted to the server while the cashier waits (never as an offline sale).

A quotation's sale may take stock negative whatever the workspace's own negative-stock setting is: shortages never block it. A product never received at the branch goes on sale at its supplier Selling Price, or at the quoted price when it has none, opening a lot for it.

When the sale completes, the quotation is marked **Invoiced** and linked to the invoice, inside the same transaction; a second checkout of the same quotation is refused. Holding the cart again keeps it linked to the quotation.

Payments, change, credit, vouchers, loyalty and receipts follow the normal POS rules.

## Printing

The detail page offers **Print A5** and **Print 80 mm**. Both are dedicated quotation layouts, not invoice layouts: business identity, customer (or "Walk-in customer"), items, totals, status, validity, terms and a Code 128 quotation barcode, labelled QUOTATION. Use the printer's 80 mm roll setting for thermal output and disable browser headers and footers.

## Deployment

Run `php artisan migrate --force` for `2026_12_04_000001_quotation_pos_handoff` (nullable customer, unlisted lines, the link to the held sale). The live pipeline does not run migrations, so run it there by hand.

Validation: `php -d extension=gd vendor/bin/pest tests/Feature/Filament/QuotationTest.php`, plus the POS (`tests/Feature/Pos`), invoice and sales-order suites.
