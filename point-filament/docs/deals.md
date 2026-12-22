# Deals

A deal takes a percentage, or a fixed amount per unit, off the products it covers. While it runs, a product is rung up at the deal's price as soon as it is scanned. The deal replaces the Max. Cashier Discount the product would otherwise start with; it is not added to it. The cashier can still give a discount by hand.

Set up under **Promotions & Loyalty → Deals**.

## Which products

- **All products**, or
- **Product groups**: each row is a supplier, a main category, a sub category, or only what matches all of those chosen in the row. Rows add up.
- **Single products**, on top of the groups.

Everything chosen is listed under the form, ticked. Untick a product to leave it out, or leave out a whole search result at once. The rule is stored, not the list, so a product added to a covered supplier or category later joins the deal by itself.

## Below cost

The list shows each product's price after the deal, its cost and the profit, and marks those that would sell below cost. It is a warning: the deal can still be saved. Products in stock are judged by the cost of their lots, the worst one counting. Products out of stock are judged by their Supplier Price. A product with no cost on file cannot be checked, and the list says how many there are.

## Dates

| Start | End | The deal |
| --- | --- | --- |
| – | – | starts today and runs until it is turned off |
| set | – | starts that day and runs until it is turned off |
| – | set | starts today and runs to the end of the end date |
| set | set | runs from the start date to the end of the end date |

## More than one deal

A product gets one deal at a time: of those running, the one created first. The form says when products are already in another deal.

## At the till

An open till hears of a changed deal within seconds, like any other change ([Keeping open tills current](pos-live-updates.md)), and updates the sale on screen. It does not while a payment is open. A sale posted later than it was made is charged the deals of the moment it was made.

## In the code

`App\Support\Deals\DealCoverage` decides which products a deal covers, `App\Services\DealService` which deal applies, and `App\Services\DealPriceCheck` works out the list on the form. `InvoiceService::create()` applies deals; the tills only show them.
