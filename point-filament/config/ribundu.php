<?php

/*
|--------------------------------------------------------------------------
| Ribundu (PBI Food City) catalogue import
|--------------------------------------------------------------------------
|
| Settings for RibunduCatalogueSeeder, the one-time load of the client's
| barcode workbook and purchase-voucher price list into the `ribundu` tenant.
|
| THE KILL SWITCH IS 'enabled' BELOW. It defaults to false, so the seeder is
| inert wherever it runs -- including from DatabaseSeeder or the /seed route --
| until someone deliberately turns it on. Flip the default to true here, or set
| RIBUNDU_CATALOGUE_SEED=true for a single run, then put it back.
|
|     php artisan db:seed --class=Database\\Seeders\\RibunduCatalogueSeeder
|
| The seeder is idempotent: products are matched on the "Source Ref" attribute
| the first run writes (the workbook barcode, or the item name where the
| workbook has no barcode), so a second run updates rather than duplicates.
|
*/

return [

    'catalogue' => [

        /*
        | Master switch. Nothing is written while this is false.
        */
        'enabled' => env('RIBUNDU_CATALOGUE_SEED', false),

        /*
        | Which tenant and branch receive the catalogue and the demo stock.
        | The tenant is resolved by slug, the branch by name within it.
        */
        'tenant' => env('RIBUNDU_CATALOGUE_TENANT', 'ribundu'),
        'branch' => env('RIBUNDU_CATALOGUE_BRANCH', 'Main Branch'),

        /*
        | Acts as the GRN's confirming user, and as the Auth actor so the
        | BranchScoped global scope does not filter the seeder's own reads.
        */
        'admin_email' => env('RIBUNDU_CATALOGUE_ADMIN', 'admin@ribundu.com'),

        /*
        | Source file, relative to database/seeders/. Regenerate it from the
        | two workbooks with `python ribundu-data/extract-catalogue.py`.
        */
        'data_file' => 'data/ribundu-catalogue.json',

        /*
        | Written after a run: every product that could not be priced, every
        | price the workbook contradicted itself on, and the category counts.
        | Written to the local disk, i.e. storage/app/private/. Set to null
        | to skip writing it.
        */
        'report_file' => 'ribundu/catalogue-import-report.json',

        /*
        |----------------------------------------------------------------------
        | Demo opening stock
        |----------------------------------------------------------------------
        |
        | Products and prices come from the client and are not ours to invent.
        | Quantities ARE invented: the workbook's Op. Stock column is zero for
        | all 8,234 items, and replaying nine months of purchases without the
        | matching sales, returns and damages would overstate stock wildly.
        |
        | So this is a demo float, sized to survive a two-week high-traffic
        | run without anything hitting zero. It is NOT an opening balance --
        | a physical stock-take is still required before go-live.
        |
        */
        'stock' => [
            'default_quantity' => 300,

            // Sold loose by weight or volume; 300kg of anything is absurd.
            'loose_units' => ['KG', 'LTR', 'MTR'],
            'loose_quantity' => 100,

            // Milk-powder tins, formula and the like: fewer, higher value.
            'high_value_above' => 2000.00,
            'high_value_quantity' => 60,
        ],

        /*
        | GRN lines per document. Each line takes a row lock on branch_stock
        | inside one transaction, so smaller batches keep the lock windows
        | short; PurchasingSeeder uses 40, this uses more because the run is
        | one-off and uncontended.
        */
        'grn_chunk' => 250,

        /*
        | The workbook's Price column is per whatever unit that voucher line
        | used, and it mixes units with cases: ANCHOR 400G appears as qty 36 @
        | Rs 1,147 and as qty 1 @ Rs 39,572 for the same carton. Lines where
        | cost exceeds MRP are therefore case prices, not unit prices, and 96
        | items have no usable cost at all. For those, cost is derived from MRP
        | at the median margin observed across the 2,504 clean items.
        */
        'assumed_margin' => 0.125,

        /*
        | Selling price is the workbook's MRP and is not ours to change --
        | except where the sheet is plainly corrupt. Two guards, both narrow,
        | and everything they touch is listed in the import report.
        |
        | max_selling_price: no line in this shop sells for five figures.
        | Exactly two rows exceed it -- ENFAMIL A+ STAGE-2 at Rs 2,075,608 and
        | a placeholder row named "ITEM" at Rs 55,000. Where the cost on such a
        | row is itself sane the selling price is rebuilt from it at the
        | assumed margin; where it is not, the product is imported without a
        | price at all rather than shown to a cashier at Rs 2 million.
        |
        | max_margin: 96% of priced items sit under 30% margin. A line showing
        | more than this is a per-unit cost booked against a case MRP (a 4.5g
        | Ritzbury at Rs 720) or a free-issue line that slipped the cost <= MRP
        | filter (Vaseline 200ml at Rs 29.84). The selling price stands; only
        | the cost is rebuilt from MRP, so margin reporting stays believable.
        */
        'max_selling_price' => 10000.00,
        'max_margin' => 0.60,
    ],

];
