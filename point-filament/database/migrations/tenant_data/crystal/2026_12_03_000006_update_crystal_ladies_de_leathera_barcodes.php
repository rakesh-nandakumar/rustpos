<?php

use App\Models\Central\Tenant;
use App\Services\CurrentContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Reformat Crystal ladies DE LEATHERA barcodes to include three colour letters. */
return new class extends Migration
{
    private const TENANT_ID = 15;

    private const TENANT_NAME = 'Crystal';

    private const TENANT_SLUG = 'crystal';

    private const SOURCE_FILE = 'crystal_ladies_de_leathera_inventory_20261203.json';

    private const SOURCE_SHA256 = '179e82c1709345b15705168d0f55474c0edc100cb7a14932933b9ccf98f8a312';

    private const EXPECTED_SOURCE_ROWS = 168;

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return;
        }
        if (strcasecmp(trim($tenant->name), self::TENANT_NAME) !== 0 || $tenant->slug !== self::TENANT_SLUG) {
            throw new RuntimeException('Tenant 15 is not Crystal; DE LEATHERA barcodes were not changed.');
        }

        $items = $this->items();
        app(CurrentContext::class)->runForTenant($tenant, fn () => $this->applyBarcodeChanges($items));
    }

    /**
     * @return list<array{old_barcode: string, new_barcode: string, name: string}>
     */
    private function items(): array
    {
        $path = database_path('data/crystal/'.self::SOURCE_FILE);
        if (! is_file($path) || ! is_readable($path) || hash_file('sha256', $path) !== self::SOURCE_SHA256) {
            throw new RuntimeException('Crystal ladies DE LEATHERA source is missing, unreadable, or differs from the reviewed data.');
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Crystal ladies DE LEATHERA source could not be read.');
        }
        $entries = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($entries) || ! array_is_list($entries) || count($entries) !== self::EXPECTED_SOURCE_ROWS) {
            throw new RuntimeException('Crystal ladies DE LEATHERA source must contain exactly '.self::EXPECTED_SOURCE_ROWS.' entries.');
        }

        $items = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)
                || ! is_string($entry['barcode'] ?? null) || trim($entry['barcode']) === ''
                || ! is_string($entry['item_name'] ?? null) || trim($entry['item_name']) === ''
                || ! is_string($entry['colour'] ?? null) || trim($entry['colour']) === '') {
                throw new RuntimeException('Crystal ladies DE LEATHERA source contains an invalid barcode entry.');
            }

            $colour = trim($entry['colour']);
            $colourCode = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $colour));
            if (strlen($colourCode) < 3) {
                throw new RuntimeException("Crystal ladies DE LEATHERA colour {$colour} is too short for the barcode format.");
            }

            $items[] = [
                'old_barcode' => trim($entry['barcode']).'-'.$colourCode,
                'new_barcode' => trim($entry['barcode']).substr($colourCode, 0, 3),
                'name' => trim($entry['item_name']).' - '.$colour,
            ];
        }

        $oldBarcodes = array_column($items, 'old_barcode');
        $newBarcodes = array_column($items, 'new_barcode');
        if (count($items) !== self::EXPECTED_SOURCE_ROWS
            || count(array_unique($oldBarcodes)) !== self::EXPECTED_SOURCE_ROWS
            || count(array_unique($newBarcodes)) !== self::EXPECTED_SOURCE_ROWS
            || array_intersect($oldBarcodes, $newBarcodes) !== []) {
            throw new RuntimeException('Crystal ladies DE LEATHERA barcode mapping contains duplicate or overlapping values.');
        }

        return $items;
    }

    /**
     * @param  list<array{old_barcode: string, new_barcode: string, name: string}>  $items
     */
    private function applyBarcodeChanges(array $items): void
    {
        DB::transaction(function () use ($items): void {
            $oldBarcodes = array_column($items, 'old_barcode');
            $newBarcodes = array_column($items, 'new_barcode');
            $products = DB::table('products')
                ->whereIn('barcode', array_merge($oldBarcodes, $newBarcodes))
                ->get(['id', 'tenant_id', 'name', 'barcode'])
                ->keyBy('barcode');

            $states = [];
            $productIds = [];
            foreach ($items as $item) {
                $product = $products->get($item['old_barcode']);
                $state = 'old';
                if ($product === null) {
                    $product = $products->get($item['new_barcode']);
                    $state = 'new';
                }

                if ($product === null
                    || (int) $product->tenant_id !== self::TENANT_ID
                    || $product->name !== $item['name']) {
                    throw new RuntimeException("Crystal product {$item['name']} is missing or does not match the reviewed barcode mapping.");
                }

                $states[] = $state;
                $productIds[] = $product->id;
            }

            if (count(array_unique($states)) === 1 && $states[0] === 'new') {
                return;
            }
            if (count(array_unique($states)) !== 1 || $states[0] !== 'old') {
                throw new RuntimeException('Crystal DE LEATHERA barcodes are only partially updated; review the product records before retrying.');
            }

            if (DB::table('products')->whereIn('barcode', $newBarcodes)->whereNotIn('id', $productIds)->exists()) {
                throw new RuntimeException('A target DE LEATHERA barcode is already assigned to another product.');
            }

            foreach ($items as $index => $item) {
                $updated = DB::table('products')
                    ->where('id', $productIds[$index])
                    ->where('barcode', $item['old_barcode'])
                    ->update(['barcode' => $item['new_barcode']]);
                if ($updated !== 1) {
                    throw new RuntimeException("Could not update the barcode for Crystal product {$item['name']}.");
                }
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Crystal DE LEATHERA barcode changes cannot be rolled back automatically.');
    }
};
