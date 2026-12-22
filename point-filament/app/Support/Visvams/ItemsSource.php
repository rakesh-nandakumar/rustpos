<?php

namespace App\Support\Visvams;

use App\Services\VisvamsCatalogueRefresh;
use RuntimeException;

/**
 * VISVAM TRADERS' refreshed item sheet (2026-12-15), as delivered in
 * database/data/visvam-traders/:
 *
 *  - visvam_traders_items_with_suppliers.json: a flat list of every item,
 *    with its item code, trade name, cash price, cost, fixed discount,
 *    available quantity and its one supplier by master code (SUP0001…).
 *  - visvam_traders_supplier_master.json: the supplier master, used only to
 *    check each item's supplier code and name, and to add a supplier the
 *    workspace no longer has. Two suppliers in the sheet (SUP0548, SUP0549)
 *    are newer than the master: they are known by the sheet's name only.
 *
 * Unlike the first data set ({@see CatalogueSource}) the sheet has no
 * department or category: products keep the category their item code is
 * filed under in the workspace now ({@see VisvamsCatalogueRefresh}).
 *
 * As before, every row stays a product of its own: VISVAM enters the same
 * goods bought from two suppliers under two item codes.
 *
 * Reads and checks the files only; nothing here touches the database. The
 * item sheet is pinned by hash: a changed file is a new data set, which needs
 * its own reviewed import.
 */
final class ItemsSource
{
    public const ITEMS = 'visvam_traders_items_with_suppliers.json';

    public const SUPPLIERS = CatalogueSource::SUPPLIERS;

    /** @var array<string, array{sha256: string, rows: int}> */
    public const FILES = [
        self::ITEMS => ['sha256' => '20dcdf29a77665fdb2cad77f2164e6131e37610cd7350f71ee2f821ec38983c4', 'rows' => 44130],
        self::SUPPLIERS => CatalogueSource::FILES[CatalogueSource::SUPPLIERS],
    ];

    /** Review flags a row can carry, with what each means. */
    public const FLAGS = [
        'item_code_duplicate' => 'Another row already uses this item code; this one got a suffixed SKU and no barcode.',
        'name_missing' => 'The source has no trade name; the product is named after its item code.',
        'supplier_low_confidence' => 'The source marked its supplier match as low confidence.',
        'supplier_matched_manually' => 'The source matched its supplier by hand (the report row was split differently).',
        'supplier_not_in_master' => 'The supplier is newer than the supplier master; it is matched by name, or added with the code the sheet gives.',
        'supplier_added' => 'The workspace no longer had this supplier; it was added back from the supplier master.',
        'supplier_archived' => 'The supplier is archived (deleted) in the workspace; the product still names it.',
        'category_not_carried_over' => 'The item code was not in the catalogue before, so the product is filed under "To Categorise".',
        'no_selling_price' => 'The cash price is 0.',
        'no_cost' => 'The source has no cost.',
        'selling_price_below_cost' => 'The cash price is below the cost.',
        'discount_above_selling_price' => 'The fixed discount is more than the cash price, so no Max. Cashier Discount was set.',
        'percentage_discount' => 'The source gives the discount as a percentage ("15%"); the Max. Cashier Discount is that percentage.',
        'quantity_unreadable' => 'The source could not read the available quantity (a barcode was printed in its place); no stock was posted. Check it in the system.',
        'negative_quantity_not_posted' => 'The available quantity is negative; no stock was posted.',
        'quantity_outlier_held' => 'The available quantity is beyond any real stock (a code typed into the quantity); no stock was posted.',
        'fractional_quantity' => 'The available quantity has a fraction, so the product uses a unit that allows fractions.',
    ];

    /** @var array<string, array<string, mixed>> supplier code => master row */
    public array $suppliers = [];

    /** @var array<string, string> code => name, for suppliers the sheet has and the master does not */
    public array $newSuppliers = [];

    /** @var list<array<string, mixed>> */
    public array $products = [];

    public static function load(?string $directory = null): self
    {
        $directory ??= database_path('data/visvam-traders');
        $source = new self;

        $source->readSuppliers(self::read($directory, self::SUPPLIERS));
        $source->readItems(self::read($directory, self::ITEMS));

        return $source;
    }

    /** @return array<mixed> */
    private static function read(string $directory, string $file): array
    {
        $path = $directory.DIRECTORY_SEPARATOR.$file;
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new RuntimeException("VISVAM source {$file} is missing or unreadable.");
        }

        // A checkout may turn LF into CRLF; the data is the same.
        if (hash('sha256', str_replace("\r\n", "\n", $contents)) !== self::FILES[$file]['sha256']) {
            throw new RuntimeException("VISVAM source {$file} differs from the reviewed file. A changed data set needs a new import.");
        }

        $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($data)) {
            throw new RuntimeException("VISVAM source {$file} is not JSON.");
        }

        return $data;
    }

    /** @param array<mixed> $data */
    private function readSuppliers(array $data): void
    {
        $rows = $data['suppliers'] ?? null;

        if (! is_array($rows) || ! array_is_list($rows) || count($rows) !== self::FILES[self::SUPPLIERS]['rows']) {
            throw new RuntimeException('VISVAM supplier master has an unexpected structure or row count.');
        }

        foreach ($rows as $i => $row) {
            $code = self::text($row['supplier_code'] ?? null);
            $name = self::text($row['company_name'] ?? null);

            if ($code === null || $name === null || ! preg_match('/^SUP\d{4}$/', $code) || isset($this->suppliers[$code])) {
                throw new RuntimeException('VISVAM supplier master row '.($i + 1).' has no valid or a repeated code.');
            }

            $credit = $row['credit_days'] ?? null;
            $this->suppliers[$code] = [
                'code' => $code,
                'name' => $name,
                'category' => self::text($row['category'] ?? null),
                'city' => self::meaningful($row['city'] ?? null),
                'phone' => self::text($row['phone'] ?? null),
                'fax' => self::text($row['fax'] ?? null),
                'credit_days' => is_int($credit) && $credit >= 0 && $credit <= 365 ? $credit : null,
            ];
        }
    }

    /** @param array<mixed> $data */
    private function readItems(array $data): void
    {
        if (! array_is_list($data) || count($data) !== self::FILES[self::ITEMS]['rows']) {
            throw new RuntimeException('VISVAM item sheet is not a list of '.self::FILES[self::ITEMS]['rows'].' items.');
        }

        // Every real item code, so a code made up for a duplicate can never
        // take a code a later row really has.
        $taken = [];
        foreach ($data as $item) {
            if (is_array($item) && ($code = self::text($item['item_code'] ?? null)) !== null) {
                $taken[self::key($code)] = true;
            }
        }

        $codes = [];
        foreach ($data as $i => $item) {
            $this->products[] = $this->product($i + 1, $item, $codes, $taken);
        }
    }

    /**
     * @param  array<string, true>  $codes  SKUs already given out, by key
     * @param  array<string, true>  $taken  every item code in the file, by key
     * @return array<string, mixed>
     */
    private function product(int $row, mixed $item, array &$codes, array $taken): array
    {
        if (! is_array($item)) {
            throw new RuntimeException("VISVAM item row {$row} is not an object.");
        }

        $itemCode = self::text($item['item_code'] ?? null);
        $name = self::text($item['trade_name'] ?? null);
        $supplierCode = self::text($item['supplier_id'] ?? null);
        $price = $item['cash_price'] ?? null;
        $cost = $item['cost'] ?? null;
        $discount = $item['fixed_discount'] ?? null;
        $quantity = $item['available_qty'] ?? null;

        // A discount is an amount (15) or a percentage of the cash price ("15%").
        $discountType = 'fixed';
        if (is_string($discount) && preg_match('/^\s*(\d+(?:\.\d+)?)\s*%\s*$/', $discount, $m) && (float) $m[1] <= 100) {
            $discount = (float) $m[1];
            $discountType = $discount > 0 ? 'percentage' : 'fixed';
        }

        // An unreadable quantity is null in the source: no stock, flagged.
        $unreadable = $quantity === null;
        $quantity ??= 0.0;

        if ($itemCode === null || $supplierCode === null
            || ! self::money($price) || ($cost !== null && ! self::money($cost)) || ! self::money($discount)
            || (! is_int($quantity) && ! is_float($quantity)) || ! is_finite((float) $quantity)
            || abs((float) $quantity - round((float) $quantity, 4)) > 0.000001) {
            throw new RuntimeException("VISVAM item row {$row} has no item code or supplier, or an invalid price or quantity.");
        }

        // A master supplier must be named as the master names it. A supplier
        // newer than the master (SUP0548…) is known by its name in the sheet,
        // the same for every row that uses its code.
        $flags = [];
        $supplierName = self::text($item['supplier_name'] ?? null);
        $supplier = $this->suppliers[$supplierCode] ?? null;
        if ($supplier !== null) {
            if ($supplierName === null || self::key($supplierName) !== self::key($supplier['name'])) {
                throw new RuntimeException("VISVAM item row {$row}: supplier {$supplierCode} is not named as in the supplier master.");
            }
        } else {
            if ($supplierName === null || ! preg_match('/^SUP\d{4}$/', $supplierCode)
                || self::key($this->newSuppliers[$supplierCode] ?? $supplierName) !== self::key($supplierName)) {
                throw new RuntimeException("VISVAM item row {$row}: supplier {$supplierCode} is not in the supplier master and has no consistent name.");
            }
            $this->newSuppliers[$supplierCode] = $supplierName;
            $flags[] = 'supplier_not_in_master';
        }

        $price = round((float) $price, 2);
        $cost = $cost === null ? null : round((float) $cost, 2);
        $discount = round((float) $discount, 2);
        $quantity = (float) $quantity;

        // ── Identity: the item code is the SKU and the barcode it is scanned by.
        if (isset($codes[self::key($itemCode)])) {
            $flags[] = 'item_code_duplicate';
            $n = 2;
            while (isset($codes[self::key("{$itemCode}-{$n}")]) || isset($taken[self::key("{$itemCode}-{$n}")])) {
                $n++;
            }
            $sku = "{$itemCode}-{$n}";
            $barcode = null;
        } else {
            $sku = $barcode = $itemCode;
        }
        $codes[self::key($sku)] = true;

        if ($name === null) {
            $flags[] = 'name_missing';
            $name = $itemCode;
        }

        $match = $item['supplier_match']['status'] ?? null;
        if ($match === 'MATCHED_LOW_CONFIDENCE') {
            $flags[] = 'supplier_low_confidence';
        } elseif ($match === 'MATCHED_MANUAL') {
            $flags[] = 'supplier_matched_manually';
        }

        // ── Prices. The fixed discount is the most a cashier may take off.
        if ($price <= 0) {
            $flags[] = 'no_selling_price';
        }
        if ($cost === null) {
            $flags[] = 'no_cost';
        } elseif ($price > 0 && $cost > $price) {
            $flags[] = 'selling_price_below_cost';
        }
        if ($discountType === 'percentage') {
            $flags[] = 'percentage_discount';
        } elseif ($discount > $price) {
            $flags[] = 'discount_above_selling_price';
            $discount = 0.0;
        }

        // ── Stock. Only a real positive quantity becomes opening stock.
        $opening = 0.0;
        if ($unreadable) {
            $flags[] = 'quantity_unreadable';
        } elseif ($quantity < 0) {
            $flags[] = 'negative_quantity_not_posted';
        } elseif ($quantity > CatalogueSource::MAX_QUANTITY) {
            $flags[] = 'quantity_outlier_held';
        } else {
            $opening = $quantity;
        }
        $fractional = abs($quantity - round($quantity)) > 0.00001;
        if ($fractional) {
            $flags[] = 'fractional_quantity';
        }

        return [
            'row' => $row,
            'sku' => $sku,
            'barcode' => $barcode,
            'name' => $name,
            'selling_price' => $price,
            'cost' => $cost,
            'max_discount' => $discount,
            'max_discount_type' => $discountType,
            'quantity' => $quantity,
            'opening_quantity' => $opening,
            'fractional' => $fractional,
            'supplier_code' => $supplierCode,
            'flags' => $flags,
            'original' => $item,
        ];
    }

    /** Upper case, single spaces: how item codes and names are compared. */
    public static function key(string $value): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim($value)) ?? $value);
    }

    private static function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function meaningful(mixed $value): ?string
    {
        $value = self::text($value);

        return $value === null || in_array(mb_strtoupper($value), CatalogueSource::PLACEHOLDERS, true) ? null : $value;
    }

    private static function money(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 9999999999.99;
    }
}
