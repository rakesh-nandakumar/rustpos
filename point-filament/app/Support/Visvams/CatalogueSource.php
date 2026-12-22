<?php

namespace App\Support\Visvams;

use RuntimeException;

/**
 * The VISVAM TRADERS catalogue as delivered in database/data/visvam-traders/:
 *
 *  - visvam_traders_supplier_master.json — every supplier on the legacy
 *    Supplier report, with its code (SUP0001…), category, city, contact
 *    person, phone, fax and credit days ("No Of Date").
 *  - visvam_traders_products_with_suppliers.json — every item, filed under
 *    department → main category → sub category, with its one supplier, cash
 *    price, cost, fixed discount and available quantity.
 *
 * VISVAM keeps exactly one supplier per item: the same goods bought from two
 * suppliers are entered twice, under two item codes, so a return can always
 * be sent back to the right supplier. Every row therefore stays a product of
 * its own — rows are never merged by name.
 *
 * Reads and checks the files only; nothing here touches the database. The
 * files are pinned by hash: a changed file is a new data set, which needs its
 * own reviewed import.
 */
final class CatalogueSource
{
    public const PRODUCTS = 'visvam_traders_products_with_suppliers.json';

    public const SUPPLIERS = 'visvam_traders_supplier_master.json';

    /** @var array<string, array{sha256: string, rows: int}> */
    public const FILES = [
        self::PRODUCTS => ['sha256' => 'bfb23db2cb9b2e5d1f8b73f19672618b2da7a08bffbbaccc938466502c3494aa', 'rows' => 43917],
        self::SUPPLIERS => ['sha256' => '435c4c6699b8ad6991121a8a24ed6815d992a8a74ea7f7311258e111270b7c7c', 'rows' => 547],
    ];

    /** What the legacy system prints in a city or contact field left empty. */
    public const PLACEHOLDERS = ['DEF', 'MR', 'MR.'];

    /** The most a stock quantity column holds (decimal 12,4). */
    public const MAX_QUANTITY = 99999999.9999;

    /** Review flags a product row can carry, with what each means. */
    public const FLAGS = [
        'item_code_missing' => 'No item code in the source; the product got a generated SKU and no barcode.',
        'item_code_duplicate' => 'Another row already uses this item code; this one got a suffixed SKU and no barcode.',
        'supplier_name_completed' => 'The supplier name was cut off in the source and was completed from the supplier master.',
        'supplier_low_confidence' => 'The source marked its supplier match as low confidence.',
        'no_selling_price' => 'The cash price is 0.',
        'no_cost' => 'The source has no cost.',
        'selling_price_below_cost' => 'The cash price is below the cost.',
        'discount_above_selling_price' => 'The fixed discount is more than the cash price, so no Max. Cashier Discount was set.',
        'negative_quantity_not_posted' => 'The available quantity is negative; no stock was posted.',
        'quantity_outlier_held' => 'The available quantity is beyond any real stock (a code typed into the quantity); no stock was posted.',
        'fractional_quantity' => 'The available quantity has a fraction, so the product uses a unit that allows fractions.',
        'quantity_only_in_zero_stock_report' => 'Stock above 0 that the source found only in the zero-stock report.',
    ];

    /** @var array<string, array<string, mixed>> supplier code => master row */
    public array $suppliers = [];

    /** @var list<array<string, mixed>> */
    public array $products = [];

    /** @var array<string, mixed> each file's `source` section, by file */
    public array $reports = [];

    public static function load(?string $directory = null): self
    {
        $directory ??= database_path('data/visvam-traders');
        $source = new self;
        $suppliers = self::read($directory, self::SUPPLIERS);
        $products = self::read($directory, self::PRODUCTS);

        $source->reports = [self::SUPPLIERS => $suppliers['source'] ?? null, self::PRODUCTS => $products['source'] ?? null];
        $source->readSuppliers($suppliers);
        unset($suppliers);
        $source->readProducts($products);

        return $source;
    }

    /** "General" before "Default Department", in source order. @return list<string> */
    public function departments(): array
    {
        return array_values(array_unique(array_column($this->products, 'department')));
    }

    /** @return array<string, mixed> */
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
            throw new RuntimeException("VISVAM source {$file} is not a JSON object.");
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function readSuppliers(array $data): void
    {
        $rows = $data['suppliers'] ?? null;

        if (! is_array($rows) || ! array_is_list($rows) || count($rows) !== self::FILES[self::SUPPLIERS]['rows']
            || ($data['total_suppliers'] ?? null) !== count($rows)) {
            throw new RuntimeException('VISVAM supplier master has an unexpected structure or row count.');
        }

        $names = [];

        foreach ($rows as $i => $row) {
            $code = self::text($row['supplier_code'] ?? null);
            $name = self::text($row['company_name'] ?? null);

            if ($code === null || $name === null || ! preg_match('/^SUP\d{4}$/', $code)) {
                throw new RuntimeException('VISVAM supplier master row '.($i + 1).' has no valid code or name.');
            }
            if (isset($this->suppliers[$code]) || isset($names[self::key($name)])) {
                throw new RuntimeException("VISVAM supplier master repeats {$code} / {$name}.");
            }

            $credit = $row['credit_days'] ?? null;
            if ($credit !== null && (! is_int($credit) || $credit < 0 || $credit > 365)) {
                throw new RuntimeException("VISVAM supplier {$code} has invalid credit days.");
            }

            $names[self::key($name)] = $code;
            $this->suppliers[$code] = [
                'code' => $code,
                'name' => $name,
                'category' => self::text($row['category'] ?? null),
                'city' => self::meaningful($row['city'] ?? null),
                'contact_person' => self::meaningful($row['contact_person'] ?? null),
                'phone' => self::text($row['phone'] ?? null),
                'fax' => self::text($row['fax'] ?? null),
                'credit_days' => $credit,
                'product_count' => (int) ($row['product_count'] ?? -1),
                'products_in_stock' => (int) ($row['products_in_stock'] ?? -1),
                'original' => $row,
            ];
        }
    }

    /** @param array<string, mixed> $data */
    private function readProducts(array $data): void
    {
        if (! is_array($data['departments'] ?? null) || ($data['total_products'] ?? null) !== self::FILES[self::PRODUCTS]['rows']) {
            throw new RuntimeException('VISVAM product file has an unexpected structure.');
        }

        $summary = $data['supplier_mapping_summary'] ?? [];
        $zeroReportOnly = array_flip(array_map('strval', array_column($summary['qty_above_zero_but_only_in_zero_report'] ?? [], 'item_code')));
        $resolved = [];
        $row = 0;

        // Every real item code, so a code made up for a duplicate or a missing
        // one can never take a code a later row really has.
        $codes = [];
        $taken = [];
        foreach ($data['departments'] as $department) {
            foreach ($department['main_categories'] ?? [] as $main) {
                foreach ($main['sub_categories'] ?? [] as $sub) {
                    foreach ($sub['products'] ?? [] as $product) {
                        if (($code = self::text($product['item_code'] ?? null)) !== null) {
                            $taken[self::key($code)] = true;
                        }
                    }
                }
            }
        }

        foreach ($data['departments'] as $department) {
            $departmentName = self::text($department['department'] ?? null);

            foreach ($department['main_categories'] ?? [] as $main) {
                $mainName = self::text($main['main_category'] ?? null);

                foreach ($main['sub_categories'] ?? [] as $sub) {
                    $subName = self::text($sub['sub_category'] ?? null);

                    if ($departmentName === null || $mainName === null || $subName === null) {
                        throw new RuntimeException('VISVAM product file has a department or category without a name.');
                    }

                    foreach ($sub['products'] ?? [] as $product) {
                        $row++;
                        $this->products[] = $this->product($row, $departmentName, $mainName, $subName, $product, $resolved, $codes, $taken, $zeroReportOnly);
                    }
                }
            }
        }

        if ($row !== self::FILES[self::PRODUCTS]['rows']) {
            throw new RuntimeException("VISVAM product file holds {$row} products, not the ".self::FILES[self::PRODUCTS]['rows'].' it declares.');
        }

        // The supplier master counts each supplier's items and items in stock:
        // every one must agree with the product file, or a name was matched wrongly.
        $count = $inStock = [];
        foreach ($this->products as $product) {
            $count[$product['supplier_code']] = ($count[$product['supplier_code']] ?? 0) + 1;
            if ($product['quantity'] > 0) {
                $inStock[$product['supplier_code']] = ($inStock[$product['supplier_code']] ?? 0) + 1;
            }
        }
        foreach ($this->suppliers as $code => $supplier) {
            if (($count[$code] ?? 0) !== $supplier['product_count'] || ($inStock[$code] ?? 0) !== $supplier['products_in_stock']) {
                throw new RuntimeException("VISVAM supplier {$code} ({$supplier['name']}) does not match its item counts in the product file.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $product
     * @param  array<string, array{0: string, 1: bool}>  $resolved
     * @param  array<string, true>  $codes  SKUs already given out, by key
     * @param  array<string, true>  $taken  every item code in the file, by key
     * @param  array<string, int>  $zeroReportOnly
     * @return array<string, mixed>
     */
    private function product(int $row, string $department, string $main, string $sub, mixed $product, array &$resolved, array &$codes, array $taken, array $zeroReportOnly): array
    {
        if (! is_array($product)) {
            throw new RuntimeException("VISVAM product row {$row} is not an object.");
        }

        $name = self::text($product['trade_name'] ?? null);
        $supplierName = self::text($product['supplier_name'] ?? null);
        $price = $product['cash_price'] ?? null;
        $cost = $product['cost'] ?? null;
        $discount = $product['fixed_discount'] ?? null;
        $quantity = $product['available_qty'] ?? null;

        if ($name === null || $supplierName === null
            || ! self::money($price) || ($cost !== null && ! self::money($cost)) || ! self::money($discount)
            || (! is_int($quantity) && ! is_float($quantity)) || ! is_finite((float) $quantity)
            || abs((float) $quantity - round((float) $quantity, 4)) > 0.000001) {
            throw new RuntimeException("VISVAM product row {$row} has a missing name or supplier, or an invalid price or quantity.");
        }

        $flags = [];
        $price = round((float) $price, 2);
        $cost = $cost === null ? null : round((float) $cost, 2);
        $discount = round((float) $discount, 2);
        $quantity = (float) $quantity;

        // ── Identity: the item code is the SKU and the barcode it is scanned by.
        $itemCode = self::text($product['item_code'] ?? null);
        if ($itemCode === null) {
            $flags[] = 'item_code_missing';
            $sku = "VISVAM-NOCODE-{$row}";
            $barcode = null;
        } elseif (isset($codes[self::key($itemCode)])) {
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
        if (isset($codes[self::key($sku)])) {
            throw new RuntimeException("VISVAM product row {$row}: SKU {$sku} is already used.");
        }
        $codes[self::key($sku)] = true;

        // ── Supplier: by name, as the product file has no supplier id.
        $resolved[$supplierName] ??= $this->resolveSupplier($supplierName, $row);
        [$supplierCode, $completed] = $resolved[$supplierName];
        if ($completed) {
            $flags[] = 'supplier_name_completed';
        }
        if (($product['supplier_match']['status'] ?? null) === 'MATCHED_LOW_CONFIDENCE') {
            $flags[] = 'supplier_low_confidence';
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
        if ($discount > $price) {
            $flags[] = 'discount_above_selling_price';
            $discount = 0.0;
        }

        // ── Stock. Only a real positive quantity becomes opening stock.
        $opening = 0.0;
        if ($quantity < 0) {
            $flags[] = 'negative_quantity_not_posted';
        } elseif ($quantity > self::MAX_QUANTITY) {
            $flags[] = 'quantity_outlier_held';
        } else {
            $opening = $quantity;
        }
        $fractional = abs($quantity - round($quantity)) > 0.00001;
        if ($fractional) {
            $flags[] = 'fractional_quantity';
        }
        if ($quantity > 0 && $itemCode !== null && isset($zeroReportOnly[$itemCode])) {
            $flags[] = 'quantity_only_in_zero_stock_report';
        }

        return [
            'row' => $row,
            'department' => $department,
            'main_category' => $main,
            'sub_category' => $sub,
            'sku' => $sku,
            'barcode' => $barcode,
            'name' => $name,
            'selling_price' => $price,
            'cost' => $cost,
            'max_discount' => $discount,
            'quantity' => $quantity,
            'opening_quantity' => $opening,
            'fractional' => $fractional,
            'supplier_code' => $supplierCode,
            'flags' => $flags,
            'original' => ['department' => $department, 'main_category' => $main, 'sub_category' => $sub] + $product,
        ];
    }

    /**
     * The supplier master code for a supplier name from the product file:
     * the same name, or — for a name the report cut off — the one master name
     * that begins with it.
     *
     * @return array{0: string, 1: bool} [code, completed from the master]
     */
    private function resolveSupplier(string $name, int $row): array
    {
        $key = self::key($name);
        $matches = [];

        foreach ($this->suppliers as $code => $supplier) {
            $candidate = self::key($supplier['name']);

            if ($candidate === $key) {
                return [$code, false];
            }
            if (strlen($key) >= 8 && str_starts_with($candidate, $key)) {
                $matches[] = $code;
            }
        }

        if (count($matches) === 1) {
            return [$matches[0], true];
        }

        throw new RuntimeException("VISVAM product row {$row}: supplier \"{$name}\" is not (or not uniquely) in the supplier master.");
    }

    private static function key(string $value): string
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

    /** A value the legacy system filled in meaning "nothing entered" is no value. */
    private static function meaningful(mixed $value): ?string
    {
        $value = self::text($value);

        return $value === null || in_array(mb_strtoupper($value), self::PLACEHOLDERS, true) ? null : $value;
    }

    private static function money(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 9999999999.99;
    }
}
