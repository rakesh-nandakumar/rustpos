<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductAttribute;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Inventory\Grn;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Support\Ribundu\CatalogueTaxonomy as Taxonomy;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/**
 * One-time load of the Ribundu (PBI Food City, Passara) catalogue: 8,234
 * products with their barcodes and units, a merchandise category tree, 136
 * supplier masters, and a demo stock float priced from the client's own
 * purchase vouchers.
 *
 * OFF BY DEFAULT. See config/ribundu.php -- nothing is written while
 * `ribundu.catalogue.enabled` is false, so this is safe to leave in the
 * seeder directory, safe to call from DatabaseSeeder, and safe against the
 * /seed route. Turn it on deliberately for a run, then turn it back off.
 *
 * WHAT COMES FROM THE CLIENT, AND WHAT DOES NOT
 * ---------------------------------------------
 * From "BARCODE ListofItems.xlsx": product name, barcode (Alias), unit, and
 * the legacy Parent Group. Fixed data, imported verbatim.
 *
 * From "PRICE List of PurchaseVouchers.xlsx": one price per product -- the
 * LATEST, not the nine months of history. Selling price is that voucher's
 * MRP; cost is its purchase price. Supplier names come from Particulars.
 *
 * Invented here, and only here: SKUs (the application requires a unique one
 * and the workbook has none) and the demo stock quantities. The workbook's
 * Op. Stock column is zero for every one of the 8,234 rows, so it cannot seed
 * opening stock, and replaying nine months of purchases without the matching
 * sales, returns, damages and transfers would overstate stock enormously.
 * What lands here is a demo float sized for a two-week evaluation. A physical
 * stock-take is still required before go-live.
 *
 * WHY A GRN AND NOT DIRECT WRITES
 * -------------------------------
 * Products no longer carry a price; `stock_batches.sale_price` does, and only
 * a confirmed GRN line creates a lot. GrnService::confirm() is therefore the
 * only correct way in -- it posts the stock movement, the lot and the branch
 * stock together.
 *
 * Tracking flags come from the unit master (UnitOfMeasure::trackingDefaults),
 * the same template the product form prefills from, so the import and the UI
 * agree. Discrete units default to batch-tracked, meaning each receipt opens
 * its own lot with its own cost and price; this import gives every product
 * exactly one receipt, so it still starts as one lot at one price. Divisible
 * units (KG here) stay unbatched -- a single pool the newest receipt
 * re-prices. Either way expiry tracking is off, so no GRN line needs a date.
 *
 * Supplier masters are created but the GRN is deliberately left unlinked: the
 * quantities are ours, not the client's, and posting them would fabricate
 * payables in the supplier ledger.
 *
 * ORDERING: run after LookupSeeder (statuses, units) and SystemCategorySeeder
 * for the target tenant -- TenantProvisioner already does both. Follow with
 * `php artisan documents:resync-sequences`.
 */
class RibunduCatalogueSeeder extends Seeder
{
    private const SOURCE_REF = 'Source Ref';

    private const SOURCE_GROUP = 'Source Group';

    private const BRAND = 'Brand';

    private const GRN_REFERENCE = 'RIBUNDU-OPENING';

    /** @var array<string, int> */
    private array $counts = [
        'products_created' => 0,
        'products_updated' => 0,
        'suppliers_created' => 0,
        'grn_lines' => 0,
        'grns' => 0,
    ];

    /** @var list<array<string, mixed>> */
    private array $attributeBuffer = [];

    /** @var array<string, list<string>> */
    private array $exceptions = [
        'no_price' => [],
        'price_implausible' => [],
        'price_derived_from_cost' => [],
        'cost_implausible_margin' => [],
        'cost_above_mrp' => [],
        'cost_derived_from_mrp' => [],
        'zero_margin' => [],
        'uncategorised' => [],
        'barcode_generated' => [],
    ];

    public function run(): void
    {
        $config = config('ribundu.catalogue');

        if (! ($config['enabled'] ?? false)) {
            $this->command?->warn('RibunduCatalogueSeeder is disabled. Set ribundu.catalogue.enabled (config/ribundu.php) or RIBUNDU_CATALOGUE_SEED=true to run it.');

            return;
        }

        $tenant = Tenant::where('slug', $config['tenant'])->first();

        if (! $tenant) {
            $this->command?->error("Tenant [{$config['tenant']}] not found. Provision it first: php artisan tenants:provision.");

            return;
        }

        app(CurrentContext::class)->runForTenant($tenant, fn () => $this->seedTenant($config));
    }

    /** @param  array<string, mixed>  $config */
    private function seedTenant(array $config): void
    {
        $branch = Branch::where('name', $config['branch'])->first();
        $admin = User::where('email', $config['admin_email'])->first();

        if (! $branch || ! $admin) {
            $this->command?->error('Branch or admin user missing for this tenant; nothing written.');

            return;
        }

        // Lots are invisible at POS without an active stock_batch status, and
        // GRN confirm needs the unit table populated. Both come from
        // LookupSeeder -- fail loudly rather than import a dead catalogue.
        if (Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE) === null || UnitOfMeasure::findByCode(UnitOfMeasure::EACH) === null) {
            $this->command?->error('Lookups are missing for this tenant. Run LookupSeeder first.');

            return;
        }

        $path = database_path('seeders/'.$config['data_file']);

        if (! is_file($path)) {
            $this->command?->error("Data file not found: {$path}. Regenerate it: python ribundu-data/extract-catalogue.py");

            return;
        }

        /** @var array{items: list<array<string, mixed>>, suppliers: list<string>} $data */
        $data = json_decode(file_get_contents($path), true);

        // Both Branch and User are tenant-scoped, so these resolved inside
        // this tenant. Print what we are about to write to, because this
        // database also holds another client's live data.
        $this->command?->info(sprintf(
            'Target: tenant #%d %s / branch #%d %s / actor %s',
            $branch->tenant_id, $config['tenant'], $branch->id, $branch->name, $admin->email,
        ));

        // BranchScoped only bypasses filtering for a full-admin actor, and
        // Auditable stamps created_by from the web guard. Both need an actor.
        Auth::login($admin);

        try {
            $this->seedSuppliers($data['suppliers']);
            $subCategories = $this->seedCategories();
            $priced = $this->seedProducts($data['items'], $subCategories);
            $this->seedOpeningStock($priced, $branch->id, $admin->id, $config);
        } finally {
            Auth::logout();
        }

        $this->writeReport($config, $data);
    }

    /**
     * Supplier masters from the voucher Particulars column. The sheet gives
     * names only -- phone, address, payment terms, credit limit and opening
     * balance are genuinely unknown and are left null rather than invented.
     *
     * @param  list<string>  $names
     */
    private function seedSuppliers(array $names): void
    {
        $statusId = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);

        foreach ($names as $name) {
            $supplier = Supplier::firstOrCreate(
                ['name' => $name],
                [
                    'status_id' => $statusId,
                    'notes' => 'Imported from the Ribundu purchase voucher list. Contact details, payment terms and opening balance were not supplied and must be completed before use.',
                ],
            );

            if ($supplier->wasRecentlyCreated) {
                $this->counts['suppliers_created']++;
            }
        }

        $this->command?->info("Suppliers: {$this->counts['suppliers_created']} created (".count($names).' in source).');
    }

    /**
     * The merchandise tree from {@see Taxonomy}. Idempotent on sort_code,
     * matching SystemCategorySeeder, and it never touches the system
     * "Packaging & Add-ons" category.
     *
     * @return array<string, SubCategory> keyed "MAIN>SUB"
     */
    private function seedCategories(): array
    {
        $subCategories = [];

        foreach (Taxonomy::DEPARTMENTS as $mainCode => $mainName) {
            $main = MainCategory::firstOrCreate(
                ['sort_code' => $mainCode],
                ['name' => $mainName, 'is_active' => true, 'is_system' => false],
            );

            foreach (Taxonomy::SUBCATEGORIES[$mainCode] as $subCode => $subName) {
                $sub = SubCategory::firstOrCreate(
                    ['main_category_id' => $main->id, 'sort_code' => $subCode],
                    ['name' => $subName, 'is_active' => true],
                );

                $sub->setRelation('mainCategory', $main);
                $subCategories[$mainCode.'>'.$subCode] = $sub;
            }
        }

        $this->command?->info('Categories: '.count(Taxonomy::DEPARTMENTS).' departments, '.count($subCategories).' subcategories.');

        return $subCategories;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, SubCategory>  $subCategories
     * @return list<array{product_id: int, cost: float, sale: float, unit: string}>
     */
    private function seedProducts(array $items, array $subCategories): array
    {
        $units = UnitOfMeasure::pluck('id', 'code')->all();

        // The unit master carries the tracking template for products measured
        // in it; resolve each unit's defaults once rather than per product.
        $tracking = UnitOfMeasure::all()->keyBy('code')->map->trackingDefaults()->all();
        $existing = $this->existingSourceRefs();

        // CategorySkuService issues one SKU per query under a row lock, which
        // is right for the UI and wrong for 8,234 inserts. Seed the same
        // {MAIN}-{SUB}-{SEQ:3} format from the high-water mark already in the
        // table, then count up in memory.
        $sequences = $this->skuHighWaterMarks();

        $config = config('ribundu.catalogue');
        $priced = [];

        foreach ($items as $item) {
            $name = $item['name'];
            $group = $item['group'];
            $sourceRef = $item['barcode'] ?: 'NAME:'.$name;

            [$mainCode, $subCode] = Taxonomy::classify($name, $group);
            $sub = $subCategories[$mainCode.'>'.$subCode];

            if ($mainCode === Taxonomy::FALLBACK[0]) {
                $this->exceptions['uncategorised'][] = $group.' | '.$name;
            }

            $unitCode = Taxonomy::unitCode($item['unit']);
            $productId = $existing[$sourceRef] ?? null;

            $attributes = [
                'name' => $name,
                'main_category_id' => $sub->main_category_id,
                'sub_category_id' => $sub->id,
                'base_unit_id' => $units[$unitCode] ?? $units[UnitOfMeasure::EACH],
                'is_active' => true,
                'vat_rate' => 0,
                // Same prefill the product form applies: the unit master says
                // how products measured in it are tracked by default. Change a
                // unit's defaults (Master Data -> Units of Measure) and a
                // re-run picks the new answer up.
            ] + ($tracking[$unitCode] ?? $tracking[UnitOfMeasure::EACH]);

            if ($productId !== null) {
                $product = Product::find($productId);
                $product->fill($attributes)->save();
                $this->counts['products_updated']++;
            } else {
                $prefix = $mainCode.'-'.$subCode;
                $sku = $prefix.'-'.str_pad((string) ++$sequences[$prefix], 3, '0', STR_PAD_LEFT);

                // 379 items have no Alias in the workbook. Fall back to the SKU,
                // the same thing the product create form does, so every product
                // still has a scannable, printable code.
                $barcode = $item['barcode'] ?: $sku;

                if (! $item['barcode']) {
                    $this->exceptions['barcode_generated'][] = $name;
                }

                $product = Product::create($attributes + ['sku' => $sku, 'barcode' => $barcode]);
                $this->counts['products_created']++;
            }

            $this->syncAttributes($product->id, $sourceRef, $group, $productId === null);

            $line = $this->priceFor($item, $config);

            if ($line !== null) {
                $priced[] = $line + ['product_id' => $product->id, 'unit' => $unitCode];
            }
        }

        $this->flushAttributes();

        $this->command?->info("Products: {$this->counts['products_created']} created, {$this->counts['products_updated']} updated, ".count($priced).' priced.');

        return $priced;
    }

    /**
     * Selling price is the workbook MRP; cost is the latest clean purchase
     * price. Both are the client's data and neither is overridden except by
     * the two narrow corruption guards documented in config/ribundu.php.
     * Every override is recorded in {@see $exceptions} for confirmation.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $config
     * @return array{cost: float, sale: float}|null
     */
    private function priceFor(array $item, array $config): ?array
    {
        $margin = (float) $config['assumed_margin'];
        $ceiling = (float) $config['max_selling_price'];

        $price = $item['price'] ?? null;
        $sale = $price['mrp'] ?? null;

        if ($price === null || $sale === null || $sale <= 0) {
            $this->exceptions['no_price'][] = $item['name'];

            return null;
        }

        $cost = $price['cost'];

        // Guard 1: an MRP no supermarket line could carry. Rebuild it from the
        // cost when that is itself sane, otherwise refuse to price the item.
        if ($sale > $ceiling) {
            if ($cost === null || $cost <= 0 || $cost > $ceiling) {
                $this->exceptions['price_implausible'][] = sprintf('%s (MRP %s, cost %s)', $item['name'], $sale, $cost ?? '-');

                return null;
            }

            $sale = round($cost / (1 - $margin), 2);
            $this->exceptions['price_derived_from_cost'][] = sprintf('%s (workbook MRP %s)', $item['name'], $price['mrp']);
        }

        // Guard 2: no usable cost, or a cost that implies an impossible
        // margin. The selling price stands; only the cost is rebuilt.
        if ($cost === null || $cost <= 0) {
            $cost = round($sale * (1 - $margin), 2);
            $bucket = $price['quality'] === 'cost_above_mrp' ? 'cost_above_mrp' : 'cost_derived_from_mrp';
            $this->exceptions[$bucket][] = $item['name'];
        } elseif ($cost >= $sale) {
            $this->exceptions['zero_margin'][] = $item['name'];
        } elseif (($sale - $cost) / $sale > (float) $config['max_margin']) {
            $this->exceptions['cost_implausible_margin'][] = sprintf('%s (MRP %s, workbook cost %s)', $item['name'], $sale, $cost);
            $cost = round($sale * (1 - $margin), 2);
        }

        return ['cost' => (float) $cost, 'sale' => (float) $sale];
    }

    /**
     * "Source Ref" is the idempotency key -- the workbook barcode, or the item
     * name where the workbook has none. "Source Group" preserves the legacy
     * Parent Group the client used to report by.
     *
     * A brand-new product cannot have attribute rows yet, so those are
     * buffered and bulk-inserted; only a re-run pays for the upsert.
     */
    private function syncAttributes(int $productId, string $sourceRef, string $group, bool $isNew): void
    {
        $values = [
            self::SOURCE_REF => $sourceRef,
            self::SOURCE_GROUP => $group,
        ];

        // Only label a Brand where the source group really is one. COLOMBO,
        // PBI and GENERAL are distributors and catch-all bins.
        if (Taxonomy::isBrand($group)) {
            $values[self::BRAND] = $group;
        }

        $sortOrder = 0;

        foreach ($values as $key => $value) {
            if ($isNew) {
                $this->attributeBuffer[] = [
                    'product_id' => $productId,
                    'key' => $key,
                    'value' => $value,
                    'sort_order' => $sortOrder++,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                continue;
            }

            ProductAttribute::updateOrCreate(
                ['product_id' => $productId, 'key' => $key],
                ['value' => $value, 'sort_order' => $sortOrder++],
            );
        }

        if (count($this->attributeBuffer) >= 900) {
            $this->flushAttributes();
        }
    }

    private function flushAttributes(): void
    {
        if ($this->attributeBuffer !== []) {
            ProductAttribute::insert($this->attributeBuffer);
            $this->attributeBuffer = [];
        }
    }

    /** @return array<string, int> source ref => product id, for this tenant only */
    private function existingSourceRefs(): array
    {
        return ProductAttribute::query()
            ->where('key', self::SOURCE_REF)
            ->whereIn('product_id', Product::query()->select('id'))
            ->pluck('product_id', 'value')
            ->all();
    }

    /**
     * Highest sequence already used per {MAIN}-{SUB} prefix, so a re-run after
     * a partial import continues the numbering instead of colliding.
     *
     * @return array<string, int>
     */
    private function skuHighWaterMarks(): array
    {
        $sequences = [];

        foreach (Taxonomy::SUBCATEGORIES as $mainCode => $subs) {
            foreach (array_keys($subs) as $subCode) {
                $prefix = $mainCode.'-'.$subCode;
                $highest = Product::query()
                    ->where('sku', 'like', $prefix.'-%')
                    ->orderByDesc('sku')
                    ->value('sku');

                $sequences[$prefix] = ($highest && preg_match('/-(\d+)$/', $highest, $m)) ? (int) $m[1] : 0;
            }
        }

        return $sequences;
    }

    /**
     * Receive the demo float through GrnService so lots, stock movements and
     * branch stock all agree. No supplier is attached: the quantities are
     * ours, and posting them would invent payables.
     *
     * @param  list<array{product_id: int, cost: float, sale: float, unit: string}>  $priced
     * @param  array<string, mixed>  $config
     */
    private function seedOpeningStock(array $priced, int $branchId, int $adminId, array $config): void
    {
        // GrnService always mints a new document, so without this guard a
        // second run would receive the whole float again and double every
        // quantity. Re-doing the stock means deleting these GRNs first.
        if (Grn::where('reference', 'like', self::GRN_REFERENCE.'%')->exists()) {
            $this->command?->warn('Opening stock skipped: '.self::GRN_REFERENCE.' GRNs already exist for this tenant.');

            return;
        }

        $grns = app(GrnService::class);
        $stock = $config['stock'];
        $chunks = array_chunk($priced, (int) $config['grn_chunk']);
        $total = count($chunks);

        foreach ($chunks as $index => $chunk) {
            $lines = [];

            foreach ($chunk as $row) {
                $lines[] = [
                    'product_id' => $row['product_id'],
                    'quantity' => $this->demoQuantity($row, $stock),
                    'unit_cost' => $row['cost'],
                    'sale_price' => $row['sale'],
                ];
            }

            $grn = $grns->create(
                [
                    'branch_id' => $branchId,
                    'reference' => self::GRN_REFERENCE.'-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                    'note' => 'Demo opening float for the Ribundu evaluation. Quantities are indicative only -- a physical stock-take is required before go-live. Prices are the latest from the client purchase voucher list.',
                ],
                $lines,
            );

            $grns->confirm($grn, $adminId);

            $this->counts['grns']++;
            $this->counts['grn_lines'] += count($lines);

            $this->command?->info('  GRN '.($index + 1)."/{$total} confirmed ({$grn->grn_number}, ".count($lines).' lines).');
        }

        $this->command?->info("Opening stock: {$this->counts['grn_lines']} lines across {$this->counts['grns']} GRNs.");
    }

    /**
     * @param  array{sale: float, unit: string}  $row
     * @param  array<string, mixed>  $stock
     */
    private function demoQuantity(array $row, array $stock): int
    {
        if (in_array($row['unit'], $stock['loose_units'], true)) {
            return (int) $stock['loose_quantity'];
        }

        if ($row['sale'] > (float) $stock['high_value_above']) {
            return (int) $stock['high_value_quantity'];
        }

        return (int) $stock['default_quantity'];
    }

    /** @param  array<string, mixed>  $config */
    private function writeReport(array $config, array $data): void
    {
        $this->command?->newLine();
        $this->command?->info('Ribundu catalogue import complete.');

        foreach ($this->counts as $key => $value) {
            $this->command?->line(sprintf('   %-20s %d', $key, $value));
        }

        foreach ($this->exceptions as $key => $rows) {
            $this->command?->line(sprintf('   %-20s %d', $key, count($rows)));
        }

        if (blank($config['report_file'] ?? null)) {
            return;
        }

        Storage::disk('local')->put($config['report_file'], json_encode([
            'imported_at' => now()->toIso8601String(),
            'source' => $data['sources'] ?? null,
            'counts' => $this->counts,
            'exception_counts' => array_map('count', $this->exceptions),
            'exceptions' => $this->exceptions,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $this->command?->info('   Report: '.Storage::disk('local')->path($config['report_file']));
    }
}
