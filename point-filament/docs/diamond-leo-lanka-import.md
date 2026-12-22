# Diamond: import from the old system (leolanka)

Tenant 16, from the `leolanka` database exported on 2026-12-17. Run with `php artisan migrate:tenant diamond` (or `GET /migrate/tenant/diamond`). Two migrations, each all-or-nothing and safe to run again:

| Migration | Brings |
| --- | --- |
| `2026_12_17_180000_add_leo_lanka_stock_to_diamond_main_branch` | 218 products, 10,544 units, into the **Main Branch only**, as one confirmed GRN (`LEOLANKA-STOCK-20261217`), at the costs on the cost sheet |
| `2026_12_17_180001_import_leo_lanka_customers_and_invoices` | 75 customers and 158 legacy invoices on the Main Branch, Rs. 15,640,318.93 outstanding |

## Stock

- Products are matched by SKU and never created. Selling prices are the old system's current ones (Rs. 15,007,305 in all).
- Costs come from the business's cost sheet (`cost.xlsx`, 245 products, kept as `database/data/diamond/leo_lanka_costs_20261217.json`). They are the purchase cost per unit, not a selling price. 206 of the 218 products are on it: 10,504 units, Rs. 11,484,048 at cost.
- The 12 products the sheet does not list are received at a cost of zero, so their profit is overstated until a cost is entered: `GNJ-CBK-001`, `GNJ-FA-002`, `GNJ-FH-001`, `GNJ-WC-003`, `JMC-GEN-047`, `JMC-GEN-048`, `JMC-GEN-052`, `JMC-GEN-063`, `PRIMA-APEBO-019`, `PRIMA-BAJAJ-020`, `PRIMA-BAJAJ-031`, `PRIMA-BAJAJ-032` (40 units, Rs. 72,312 at selling price).
- The sheet lists 39 products that have no stock. They are not received, so their costs are not used.
- Eight products cost more than they sell for (`GNJ-ARM-001`, `GNJ-CBK-005`, `GNJ-CP-002`, `PRIMA-APEBO-002`, `-013`, `-018`, `PRIMA-BAJAJ-042`, `-053`). They are received as they are; no selling price is changed.
- Products with no stock are not received, so they have no price at the Main Branch until their first GRN.
- There is no supplier, so the cost value of Rs. 11,484,048 sits in stock only: nothing becomes payable.
- It stops, adding nothing, if the Main Branch already holds stock of any of these products, if the workspace has purchase costs switched off (they would be dropped), or if it works with calculated costs (the eight products above would be refused as sold below cost).
- The migration only runs once. If it has already run with zero costs, editing it changes nothing: the costs then need correcting on the stock itself.

## Customers and invoices

- A customer already here with the same name and phone number is reused.
- Invoices keep their old number, date and time (corrected to Sri Lanka time: the export was 4-5 hours out). They touch no stock, till or loyalty.
- What had been paid is one opening settlement per invoice; the separate receipts are not brought over.
- Credit notes the old system had taken off an invoice stay inside its discount and are named in the note. `OB-000141` and `OB-000143`, brought to nothing by credit notes, keep their value and count as paid.
- Cheques that had not cleared are not counted as paid. The invoice's note names them.
- Left behind: two deleted invoices (`INV-2026-000129`, `-130`), one deleted duplicate customer, returns, users and the website catalogue.

Tests: `php vendor/bin/pest tests/Feature/Migrations/LeoLankaImportTest.php`
