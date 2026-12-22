<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Central\Tenant;
use App\Models\Central\TenantDataPurge;
use App\Models\Inventory\VisvamsImport;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Services\Tenancy\DataPurge\DataPurgeService;
use App\Services\Tenancy\DataPurge\PurgeBackup;
use App\Services\Tenancy\DataPurge\PurgeCatalog;
use App\Services\Tenancy\DataPurge\PurgePlanner;
use App\Services\Tenancy\DataPurge\TenantStatuses;
use App\Support\Visvams\ItemsSource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Starts VISVAM TRADERS (tenants 13 and 14) afresh on the item sheet of
 * 2026-12-15 ({@see ItemsSource}): a new catalogue, new stock, and no
 * trading history.
 *
 * Per tenant, in one transaction, so a failure leaves the tenant as it was:
 *
 *  1. Purge with the Master Control data-purge engine (a backup is kept,
 *     restorable from Master Control → tenant → Data):
 *      - every product, except the system "Packaging & Add-ons" ones, with
 *        what only exists for a product (units, barcodes, supplier prices,
 *        labels, deal lines, bundles);
 *      - all stock: lots, serials, branch stock, the Bin Card, adjustments,
 *        withdrawals, transfers and damages;
 *      - every transaction: invoices and POS sales, receipts and payment
 *        claims, held and queued sales, sales orders, quotations, returns and
 *        credit notes, repairs, discount codes, till shifts and cash
 *        movements, card machine ledgers, GRNs, purchase orders, supplier
 *        returns and documents, supplier payments, expenses and other income.
 *     Document numbering starts again, as in a new system.
 *
 *  2. Reset what those transactions left owing: supplier ledgers, supplier
 *     outstanding and opening balances, and customer credit ledgers and
 *     balances, go to zero. The purge does not cover these (they belong to
 *     suppliers and customers, which stay), so the old values are written to
 *     a file of their own next to the purge backup.
 *
 *     Kept as they are: departments and categories, unlisted item codes,
 *     supplier and customer records, users, branches, tills, card machines,
 *     payment methods, deals and loyalty programs, and settings.
 *
 *  3. Load every row of the sheet as its own product with its one supplier
 *     (found by master code; added back from the supplier master if the
 *     workspace no longer has it) and its prices (Supplier Price = cost,
 *     Selling Price = cash price, Max. Cashier Discount = fixed discount, an
 *     amount or, where the sheet says "15%", a percentage).
 *     The sheet has no categories: a product keeps the department and
 *     categories its item code was filed under before, and a code that is new
 *     goes under General → To Categorise → New Items.
 *
 *  4. Post each positive available quantity as opening stock on the Main
 *     Branch: a lot, the branch total and a Bin Card line. Not a purchase.
 *
 *  5. Link each unlisted item code back to the product with the item code it
 *     was linked to, and keep every source row with its review flags
 *     (`php artisan visvams:review`).
 */
final class VisvamsCatalogueRefresh
{
    /** The refresh a tenant has had; a tenant with it completed is skipped. */
    public const KEY = 'visvams-catalogue-refresh-2026-12-15';

    public const TENANTS = VisvamsInventoryImport::TENANTS;

    /** Registered for the purge at run time: products only, not categories or unlisted codes. */
    private const PRODUCTS_PURGE = 'visvams_refresh_products';

    private const PURGE_CATEGORIES = [
        // Catalogue and stock.
        self::PRODUCTS_PURGE, 'stock_lots', 'stock_history', 'stock_damages',
        // Sales and till.
        'sales_invoices', 'sales_payments', 'sales_pending', 'sales_orders', 'quotations', 'sales_returns',
        'sales_repairs', 'discount_codes', 'till_sessions', 'card_machine_ledger',
        // Purchasing, payments and profit entries.
        'purchasing_documents', 'supplier_payments', 'profit_entries',
    ];

    private const UNSORTED_DEPARTMENT = 'General';

    private const UNSORTED_MAIN = 'To Categorise';

    private const UNSORTED_SUB = 'New Items';

    private const CHUNK = 500;

    /** @var array{0: int, 1: int, 2: int}|null */
    private ?array $unsorted = null;

    /**
     * Missing tenants, and tenants that are not VISVAM's by name, are left
     * alone: the same code runs on every installation.
     *
     * @param  list<int>  $tenantIds
     * @return array<int, string> tenant id => imported | already_imported | tenant_missing | not_visvams
     */
    public function run(array $tenantIds = [14, 13]): array
    {
        if (array_diff($tenantIds, self::TENANTS) !== []) {
            throw new RuntimeException('VISVAM data may only be loaded into tenants 13 and 14.');
        }

        $tenants = Tenant::query()->whereIn('id', $tenantIds)->get()->keyBy('id');
        $results = [];
        $source = null;

        foreach (array_unique($tenantIds) as $id) {
            if (! isset($tenants[$id])) {
                $results[$id] = 'tenant_missing';

                continue;
            }
            if (! VisvamsInventoryImport::isVisvams($tenants[$id])) {
                Log::warning("VISVAM catalogue refresh: tenant {$id} is \"{$tenants[$id]->name}\", not VISVAM; it was left untouched.");
                $results[$id] = 'not_visvams';

                continue;
            }

            self::raiseLimits();
            $source ??= ItemsSource::load();
            $this->unsorted = null;
            $results[$id] = app(CurrentContext::class)->runForTenant($tenants[$id], fn (): string => $this->refresh($tenants[$id], $source));
        }

        return $results;
    }

    /**
     * Seconds to let requests already under way finish once the workspace is
     * paused, before the refresh reads anything.
     */
    private const SETTLE_SECONDS = 5;

    private function refresh(Tenant $tenant, ItemsSource $source): string
    {
        if (DB::table('visvams_imports')->where('tenant_id', $tenant->id)->where('import_key', self::KEY)->whereNotNull('completed_at')->exists()) {
            return 'already_imported';
        }

        // The workspace is paused for the few minutes this takes, as for a
        // database transfer: its pages and till syncs answer 503 (tills keep
        // their sales in the offline outbox meanwhile) and queued sales wait.
        // Otherwise a till still in use can add a shift, a held sale or an
        // expense after the purge, and the check at the end rolls it all back.
        $pause = "tenant-database-maintenance:{$tenant->id}";
        $paused = ! Cache::has($pause);

        if ($paused) {
            Cache::put($pause, true, 7200);
            if (! app()->runningUnitTests()) {
                sleep(self::SETTLE_SECONDS);
            }
        }

        try {
            return $this->refreshPaused($tenant, $source);
        } finally {
            if ($paused) {
                Cache::forget($pause);
            }
        }
    }

    private function refreshPaused(Tenant $tenant, ItemsSource $source): string
    {
        $purge = null;
        $balances = null;

        try {
            return DB::transaction(function () use ($tenant, $source, &$purge, &$balances): string {
                DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->first();

                $done = DB::table('visvams_imports')->where('tenant_id', $tenant->id)->where('import_key', self::KEY)->first();
                if ($done !== null) {
                    if ($done->completed_at === null) {
                        throw new RuntimeException("Tenant {$tenant->id} has an incomplete VISVAM catalogue refresh; review before retrying.");
                    }

                    return 'already_imported';
                }

                $this->assertReady();

                // What the new products inherit from the old ones, read before they go.
                $categories = $this->categoriesByCode($tenant->id);
                $unlisted = $this->unlistedLinks($tenant->id);

                $shiftsClosed = $this->closeOpenShifts($tenant->id);
                $purge = $this->purge($tenant);
                $balances = $this->resetBalances($tenant->id) + ['open_shifts_closed' => $shiftsClosed];
                $this->import($tenant, $source, $purge, $categories, $unlisted, $balances);

                return 'imported';
            });
        } catch (Throwable $e) {
            // The purge's rows came back with the rollback; its backup file did not.
            if ($purge?->backup_path && PurgeBackup::exists($purge->backup_path)) {
                PurgeBackup::delete($purge->backup_path);
            }
            if ($balances !== null) {
                Storage::disk(config('tenancy-purge.backup_disk'))->delete($balances['backup']);
            }

            throw $e;
        }
    }

    /** Settings the data cannot be loaded without; checked before anything is deleted. */
    private function assertReady(): void
    {
        foreach ([
            'active supplier status' => Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE),
            'active stock lot status' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
            'adjustment movement type' => MovementType::idOf(MovementType::ADJUSTMENT),
        ] as $what => $id) {
            if ($id === null) {
                throw new RuntimeException("VISVAM catalogue refresh requires the {$what} lookup.");
            }
        }

        $flags = $this->trackingFlags();
        if ($flags['is_serial_tracked'] || $flags['is_expiry_tracked']) {
            throw new RuntimeException('This workspace requires serial numbers or expiry dates, which the VISVAM data does not have.');
        }

        foreach (['supplier_id', 'default_selling_price', 'department_id'] as $column) {
            if (! Schema::hasColumn('products', $column)) {
                throw new RuntimeException("Run the schema migrations first: products.{$column} is missing.");
            }
        }
    }

    /**
     * The department and categories each item code is filed under now, when
     * they are still in use (not deleted).
     *
     * @return array<string, array{0: int, 1: ?int, 2: ?int}> SKU key => [department, main, sub]
     */
    private function categoriesByCode(int $tenantId): array
    {
        $live = fn (string $table): array => array_flip(DB::table($table)->where('tenant_id', $tenantId)
            ->when(Schema::hasColumn($table, 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->pluck('id')->map(fn ($id): int => (int) $id)->all());
        [$departments, $mains, $subs] = [$live('departments'), $live('main_categories'), $live('sub_categories')];
        $system = DB::table('main_categories')->where('tenant_id', $tenantId)->where('is_system', true)->pluck('id')->all();

        $map = [];
        DB::table('products')->where('tenant_id', $tenantId)
            ->whereNotNull('department_id')
            ->where(fn ($q) => $q->whereNull('main_category_id')->orWhereNotIn('main_category_id', $system))
            ->orderBy('id')
            ->select(['id', 'sku', 'department_id', 'main_category_id', 'sub_category_id'])
            ->chunkById(2000, function ($rows) use (&$map, $departments, $mains, $subs): void {
                foreach ($rows as $row) {
                    $main = $row->main_category_id === null ? null : (int) $row->main_category_id;
                    $sub = $row->sub_category_id === null ? null : (int) $row->sub_category_id;

                    if ($row->sku === null || ! isset($departments[(int) $row->department_id])
                        || ($main !== null && ! isset($mains[$main])) || ($sub !== null && ! isset($subs[$sub]))) {
                        continue;
                    }

                    $map[ItemsSource::key($row->sku)] ??= [(int) $row->department_id, $main, $sub];
                }
            });

        return $map;
    }

    /**
     * Unlisted item codes linked to a product, by that product's item code.
     *
     * @return array<int, string> unlisted code id => SKU key
     */
    private function unlistedLinks(int $tenantId): array
    {
        if (! Schema::hasTable('unlisted_item_codes')) {
            return [];
        }

        return DB::table('unlisted_item_codes')
            ->join('products', 'products.id', '=', 'unlisted_item_codes.product_id')
            ->where('unlisted_item_codes.tenant_id', $tenantId)
            ->pluck('products.sku', 'unlisted_item_codes.id')
            ->filter()
            ->map(fn (string $sku): string => ItemsSource::key($sku))
            ->all();
    }

    /**
     * Every till shift is deleted with the rest of the trading history, so a
     * shift still open is closed first: the purge will not delete an open one.
     * Its sales go too, so there is nothing left to count up at the till.
     * Rolled back with everything else if the refresh fails.
     */
    private function closeOpenShifts(int $tenantId): int
    {
        $open = TenantStatuses::id($tenantId, Status::CTX_POS_SESSION, Status::SESSION_OPEN);
        $closed = TenantStatuses::id($tenantId, Status::CTX_POS_SESSION, Status::SESSION_CLOSED);

        if ($open === null || $closed === null) {
            return 0;
        }

        $count = DB::table('pos_sessions')->where('tenant_id', $tenantId)->where('status_id', $open)
            ->update(['status_id' => $closed, 'closed_at' => now(), 'updated_at' => now()]);

        if ($count > 0) {
            Log::warning("VISVAM catalogue refresh: closed {$count} open till shift(s) on tenant {$tenantId} before clearing them.");
        }

        return $count;
    }

    private function purge(Tenant $tenant): ?TenantDataPurge
    {
        // The catalogue's own purge category also takes the categories and the
        // unlisted item codes, which stay; this one takes the products only.
        config(['tenancy-purge.categories.'.self::PRODUCTS_PURGE => [
            'module' => 'catalog',
            'label' => 'Products (VISVAM catalogue refresh)',
            'description' => 'Every product except the system Packaging & Add-ons ones. Categories and unlisted item codes are kept.',
            'master' => true,
            'roots' => ['products'],
            'keep' => 'system_categories',
            'filters' => [],
        ]]);

        $selections = app(PurgeCatalog::class)->normalize(
            array_map(fn (string $key): array => ['key' => $key], self::PURGE_CATEGORIES),
            $tenant->id,
        );
        $plan = app(PurgePlanner::class)->plan($tenant->id, $selections);

        if ($plan->isEmpty()) {
            return null;
        }

        // Every numbered document goes, so numbering starts again as in a new
        // system (a restore renumbers anything issued again since).
        return app(DataPurgeService::class)->execute(
            $tenant,
            $selections,
            $plan->fingerprint,
            null,
            false,
            'VISVAM fresh start ('.self::KEY.'): the products, all stock and every transaction were cleared before the item sheet of 2026-12-15 was loaded. Categories, unlisted item codes, suppliers, customers and users were kept; supplier and customer balances were reset to zero.',
        );
    }

    /**
     * @param  array<string, array{0: int, 1: ?int, 2: ?int}>  $categories
     * @param  array<int, string>  $unlisted
     * @param  array{backup: string, counts: array<string, int>}  $balances
     */
    private function import(Tenant $tenant, ItemsSource $source, ?TenantDataPurge $purge, array $categories, array $unlisted, array $balances): void
    {
        $tenantId = $tenant->id;
        $now = now();
        $costs = app(CostTracking::class)->enabled();
        $tracking = $this->trackingFlags();
        $branchId = $this->mainBranch($tenantId);
        $units = $this->units();

        $this->assertCodesFree($tenantId, $source);
        [$supplierIds, $supplierFlags] = $this->suppliers($tenantId, $source, $now);

        $runId = DB::table('visvams_imports')->insertGetId([
            'tenant_id' => $tenantId,
            'import_key' => self::KEY,
            'source_fingerprints' => json_encode(ItemsSource::FILES, JSON_THROW_ON_ERROR),
            'source_reports' => json_encode(['items' => ItemsSource::ITEMS, 'suppliers' => ItemsSource::SUPPLIERS], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $productIds = [];
        $lots = [];
        $flagCounts = [];
        $carried = 0;

        foreach (array_chunk($source->products, self::CHUNK) as $chunk) {
            $rows = [];
            foreach ($chunk as $i => $item) {
                $key = ItemsSource::key($item['sku']);
                if (isset($categories[$key])) {
                    $category = $categories[$key];
                    $carried++;
                } else {
                    $category = $this->unsorted($tenantId, $now);
                    $chunk[$i]['flags'][] = 'category_not_carried_over';
                }
                if (isset($supplierFlags[$item['supplier_code']])) {
                    $chunk[$i]['flags'][] = $supplierFlags[$item['supplier_code']];
                }

                $rows[] = [
                    'tenant_id' => $tenantId,
                    'uuid' => (string) Str::ulid(),
                    'sku' => $item['sku'],
                    'barcode' => $item['barcode'],
                    'name' => Str::limit(preg_replace('/\s+/', ' ', $item['name']), 200, ''),
                    'department_id' => $category[0],
                    'main_category_id' => $category[1],
                    'sub_category_id' => $category[2],
                    'supplier_id' => $supplierIds[$item['supplier_code']],
                    'default_supplier_price' => $costs ? $item['cost'] : null,
                    'default_selling_price' => $item['selling_price'],
                    'max_discount' => $item['max_discount'],
                    'max_discount_type' => $item['max_discount_type'],
                    'base_unit_id' => $item['fractional'] ? $this->fractionalUnit($item['name'], $units) : $units[UnitOfMeasure::EACH],
                    'is_active' => true,
                    'vat_rate' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ] + $tracking;
            }
            // Intentional bulk insert: every check a product save would make was
            // made above for the whole sheet, and nothing existing is updated.
            DB::table('products')->insert($rows);

            foreach (DB::table('products')->where('tenant_id', $tenantId)->whereIn('sku', array_column($chunk, 'sku'))->get(['id', 'sku']) as $product) {
                $productIds['k:'.$product->sku] = (int) $product->id;
            }

            $prices = $audit = [];
            foreach ($chunk as $item) {
                $productId = $productIds['k:'.$item['sku']] ?? throw new RuntimeException("VISVAM product {$item['sku']} was not saved; the refresh was rolled back.");
                $supplierId = $supplierIds[$item['supplier_code']];

                $prices[] = [
                    'tenant_id' => $tenantId,
                    'product_id' => $productId,
                    'supplier_id' => $supplierId,
                    'supplier_price' => $costs ? $item['cost'] : null,
                    'sale_price' => $item['selling_price'],
                    'max_discount' => $item['max_discount'],
                    'max_discount_type' => $item['max_discount_type'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $audit[] = [
                    'tenant_id' => $tenantId,
                    'import_id' => $runId,
                    'product_id' => $productId,
                    'supplier_id' => $supplierId,
                    'source_file' => ItemsSource::ITEMS,
                    'source_row' => $item['row'],
                    'original_data' => json_encode($item['original'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                    'review_flags' => json_encode($item['flags'], JSON_THROW_ON_ERROR),
                    'needs_review' => $item['flags'] !== [],
                ];
                foreach ($item['flags'] as $flag) {
                    $flagCounts[$flag] = ($flagCounts[$flag] ?? 0) + 1;
                }
                if ($item['opening_quantity'] > 0) {
                    $lots[] = ['product_id' => $productId, 'item' => $item];
                }
            }
            DB::table('product_suppliers')->insert($prices);
            foreach (array_chunk($audit, 250) as $part) {
                DB::table('visvams_import_rows')->insert($part);
            }
        }

        $opening = $this->openingStock($tenantId, $runId, $branchId, $lots, $costs, $now);
        $relinked = $this->relinkUnlisted($unlisted, $productIds);

        // ── Everything is where it should be, or nothing is kept.
        $expected = count($source->products);
        $imported = fn () => DB::table('visvams_import_rows')->select('product_id')->where('import_id', $runId);
        // No trading is left: rows still there, by table.
        $left = collect(['invoices', 'transactions', 'returns', 'grns', 'purchase_orders', 'return_grns', 'supplier_payments', 'quotations', 'sales_orders', 'held_sales', 'expenses', 'other_incomes', 'pos_sessions', 'supplier_ledgers', 'customer_credit_ledger'])
            ->filter(fn (string $table): bool => Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id'))
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->where('tenant_id', $tenantId)->count()])
            ->filter()
            ->all();
        $counts = [
            'products' => DB::table('products')->where('tenant_id', $tenantId)->whereIn('id', $imported())->count(),
            'product_suppliers' => DB::table('product_suppliers')
                ->join('visvams_import_rows', fn ($join) => $join
                    ->on('visvams_import_rows.product_id', '=', 'product_suppliers.product_id')
                    ->on('visvams_import_rows.supplier_id', '=', 'product_suppliers.supplier_id'))
                ->where('visvams_import_rows.import_id', $runId)
                ->where('product_suppliers.tenant_id', $tenantId)
                ->count(),
            'product_supplier' => DB::table('products')
                ->join('visvams_import_rows', fn ($join) => $join
                    ->on('visvams_import_rows.product_id', '=', 'products.id')
                    ->on('visvams_import_rows.supplier_id', '=', 'products.supplier_id'))
                ->where('visvams_import_rows.import_id', $runId)
                ->count(),
            'source_rows' => count($productIds) === $expected ? DB::table('visvams_import_rows')->where('import_id', $runId)->count() : -1,
            'opening_lots' => DB::table('stock_batches')->where('tenant_id', $tenantId)->whereIn('product_id', $imported())->count(),
            'opening_movements' => DB::table('stock_movements')->where('tenant_id', $tenantId)->where('reference_type', VisvamsImport::class)->where('reference_id', $runId)->count(),
            'transactions_left' => array_sum($left),
            // No stock is left that the sheet did not post.
            'other_stock' => DB::table('stock_batches')->where('tenant_id', $tenantId)->whereNotIn('product_id', $imported())->where('available_quantity', '<>', 0)->count(),
        ];
        if ($counts['products'] !== $expected || $counts['product_suppliers'] !== $expected || $counts['product_supplier'] !== $expected
            || $counts['source_rows'] !== $expected
            || $counts['opening_lots'] !== count($lots) || $counts['opening_movements'] !== count($lots)
            || $counts['other_stock'] !== 0 || $counts['transactions_left'] !== 0) {
            throw new RuntimeException('VISVAM catalogue refresh verification failed; the refresh was rolled back. '.json_encode($counts + ['left_by_table' => $left]));
        }

        ksort($flagCounts);
        DB::table('visvams_imports')->where('id', $runId)->update([
            'counts' => json_encode($counts + [
                'categories_carried_over' => $carried,
                'suppliers_added' => count(array_keys($supplierFlags, 'supplier_added', true)),
                'unlisted_codes_relinked' => $relinked.' of '.count($unlisted),
                'opening_quantity' => $opening,
                'costs_recorded' => $costs,
                'review_flags' => $flagCounts,
                'purge' => $purge?->uuid,
                'purged_rows' => $purge?->total_rows ?? 0,
                'balances_reset' => $balances['counts'],
                'balances_backup' => $balances['backup'],
                'open_shifts_closed' => $balances['open_shifts_closed'] ?? 0,
            ], JSON_THROW_ON_ERROR),
            'completed_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Supplier ledgers and customer credit ledgers emptied, and every supplier
     * and customer balance set to zero: nothing is owed for documents that are
     * gone. The old rows and values are kept in a gzipped JSON file on the
     * purge backup disk first.
     *
     * A ledger entry is this workspace's by its own tenant_id or by its
     * supplier or customer. The two can disagree: an entry here may name a
     * supplier that is gone or is another workspace's, and the check at the
     * end counts by tenant_id, so going by supplier alone would leave it.
     *
     * @return array{backup: string, counts: array<string, int>}
     */
    private function resetBalances(int $tenantId): array
    {
        $suppliers = fn () => DB::table('suppliers')->select('id')->where('tenant_id', $tenantId);
        $customers = fn () => DB::table('customers')->select('id')->where('tenant_id', $tenantId);
        $supplierLedgers = fn () => DB::table('supplier_ledgers')
            ->where(fn ($q) => $q->where('tenant_id', $tenantId)->orWhereIn('supplier_id', $suppliers()));
        $customerLedgers = fn () => DB::table('customer_credit_ledger')
            ->where(fn ($q) => $q->where('tenant_id', $tenantId)->orWhereIn('customer_id', $customers()));

        $strays = array_filter([
            'supplier_ledgers' => DB::table('supplier_ledgers')->where('tenant_id', $tenantId)->whereNotIn('supplier_id', $suppliers())->pluck('id')->all(),
            'customer_credit_ledger' => DB::table('customer_credit_ledger')->where('tenant_id', $tenantId)->whereNotIn('customer_id', $customers())->pluck('id')->all(),
        ]);
        if ($strays !== []) {
            Log::warning("VISVAM catalogue refresh: tenant {$tenantId} has ledger entries whose supplier or customer is not in the workspace; they are backed up and cleared with the rest.", $strays);
        }

        $old = [
            'tenant_id' => $tenantId,
            'import_key' => self::KEY,
            'taken_at' => now()->toIso8601String(),
            'supplier_balances' => DB::table('suppliers')->where('tenant_id', $tenantId)
                ->where(fn ($q) => $q->where('outstanding_balance', '<>', 0)->orWhere('opening_balance', '<>', 0))
                ->get(['id', 'code', 'name', 'outstanding_balance', 'opening_balance', 'opening_balance_type'])->all(),
            'supplier_ledgers' => $supplierLedgers()->orderBy('id')->get()->all(),
            'customer_credit_balances' => DB::table('customer_credit_balances')->whereIn('customer_id', $customers())->where('balance', '<>', 0)->get()->all(),
            'customer_credit_ledger' => $customerLedgers()->orderBy('id')->get()->all(),
        ];

        $path = config('tenancy-purge.backup_directory')."/{$tenantId}/visvams-balances-".self::KEY.'-'.now()->format('YmdHis').'.json.gz';
        Storage::disk(config('tenancy-purge.backup_disk'))->put($path, gzencode(json_encode($old, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)));

        $counts = [
            'supplier_ledger_entries' => $supplierLedgers()->delete(),
            'supplier_balances' => DB::table('suppliers')->where('tenant_id', $tenantId)
                ->where(fn ($q) => $q->where('outstanding_balance', '<>', 0)->orWhere('opening_balance', '<>', 0))
                ->update(['outstanding_balance' => 0, 'opening_balance' => 0, 'updated_at' => now()]),
            'customer_credit_ledger_entries' => $customerLedgers()->delete(),
            'customer_credit_balances' => DB::table('customer_credit_balances')->whereIn('customer_id', $customers())->where('balance', '<>', 0)
                ->update(['balance' => 0, 'updated_at' => now()]),
        ];

        return ['backup' => $path, 'counts' => $counts];
    }

    /**
     * Each supplier the sheet names. Suppliers are kept by the purge, so a
     * master supplier is the workspace's supplier with its master code (one it
     * no longer has is added back from the master). A supplier newer than the
     * master is the workspace's supplier of that name, if it was already added
     * here; else the one with its code, if that one has the same name; else it
     * is added, under its code when the code is free.
     *
     * @return array{0: array<string, int>, 1: array<string, string>} [sheet code => id, sheet code => review flag]
     */
    private function suppliers(int $tenantId, ItemsSource $source, $now): array
    {
        $needed = array_values(array_unique(array_column($source->products, 'supplier_code')));
        $ids = $flags = [];
        $existing = DB::table('suppliers')->where('tenant_id', $tenantId)
            ->orderByRaw('CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END')->orderBy('id')
            ->get(['id', 'code', 'name', 'deleted_at']);
        $use = function (string $code, object $row) use (&$ids, &$flags): void {
            $ids[$code] = (int) $row->id;
            if ($row->deleted_at !== null) {
                $flags[$code] = 'supplier_archived';
            }
        };

        foreach ($needed as $code) {
            $name = $source->newSuppliers[$code] ?? null;
            $byCode = $existing->first(fn (object $row): bool => $row->code === $code);

            if ($name === null) {
                if ($byCode !== null) {
                    $use($code, $byCode);
                }
            } elseif (($byName = $existing->first(fn (object $row): bool => ItemsSource::key((string) $row->name) === ItemsSource::key($name))) !== null) {
                $use($code, $byName);
            } elseif ($byCode !== null && ItemsSource::key((string) $byCode->name) === ItemsSource::key($name)) {
                $use($code, $byCode);
            }
        }

        $status = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
        foreach (array_diff($needed, array_keys($ids)) as $code) {
            $supplier = $source->suppliers[$code] ?? ['name' => $source->newSuppliers[$code], 'category' => null,
                'city' => null, 'phone' => null, 'fax' => null, 'credit_days' => null];
            $days = $supplier['credit_days'];
            // A code the workspace already gave another supplier gets the next free one.
            $free = ! $existing->contains(fn (object $row): bool => $row->code === $code);

            $ids[$code] = (int) DB::table('suppliers')->insertGetId([
                'tenant_id' => $tenantId,
                'uuid' => (string) Str::ulid(),
                'code' => $free ? $code : app(DocumentNumberService::class)->next('supplier'),
                'name' => $supplier['name'],
                'category' => $supplier['category'],
                'city' => $supplier['city'],
                'phone' => $supplier['phone'],
                'fax' => $supplier['fax'],
                'payment_terms_id' => $days === null ? null : DB::table('payment_terms')->where('tenant_id', $tenantId)
                    ->where('net_days', $days)->where('is_active', true)->orderBy('id')->value('id'),
                'credit_limit' => 0,
                'outstanding_balance' => 0,
                'opening_balance' => 0,
                'opening_balance_type' => 'debit',
                'status_id' => $status,
                'is_blacklisted' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $flags[$code] = 'supplier_added';
        }

        return [$ids, $flags];
    }

    /**
     * General → To Categorise → New Items, for item codes that are new: found
     * or added once per tenant.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function unsorted(int $tenantId, $now): array
    {
        if ($this->unsorted !== null) {
            return $this->unsorted;
        }

        $department = DB::table('departments')->where('tenant_id', $tenantId)->where('name', self::UNSORTED_DEPARTMENT)->first();
        if ($department !== null) {
            DB::table('departments')->where('id', $department->id)->update(['is_active' => true, 'deleted_at' => null, 'updated_at' => $now]);
            $departmentId = (int) $department->id;
        } else {
            $departmentId = DB::table('departments')->insertGetId([
                'tenant_id' => $tenantId, 'name' => self::UNSORTED_DEPARTMENT,
                'sort_code' => $this->sortCode('departments', $tenantId, self::UNSORTED_DEPARTMENT, 'DEP'),
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // A main category name is unique in a workspace.
        $main = DB::table('main_categories')->where('tenant_id', $tenantId)->where('name', self::UNSORTED_MAIN)->first();
        if ($main !== null) {
            DB::table('main_categories')->where('id', $main->id)->update(['is_active' => true, 'deleted_at' => null, 'updated_at' => $now]);
            $mainId = (int) $main->id;
            $departmentId = (int) ($main->department_id ?? $departmentId);
        } else {
            $mainId = DB::table('main_categories')->insertGetId([
                'tenant_id' => $tenantId, 'department_id' => $departmentId, 'name' => self::UNSORTED_MAIN,
                'sort_code' => $this->sortCode('main_categories', $tenantId, self::UNSORTED_MAIN, 'CAT'),
                'is_active' => true, 'is_system' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $sub = DB::table('sub_categories')->where('tenant_id', $tenantId)->where('main_category_id', $mainId)->where('name', self::UNSORTED_SUB)->first();
        if ($sub !== null) {
            DB::table('sub_categories')->where('id', $sub->id)->update(['is_active' => true, 'deleted_at' => null, 'updated_at' => $now]);
            $subId = (int) $sub->id;
        } else {
            $subId = DB::table('sub_categories')->insertGetId([
                'tenant_id' => $tenantId, 'main_category_id' => $mainId, 'department_id' => $departmentId,
                'name' => self::UNSORTED_SUB,
                'sort_code' => $this->sortCode('sub_categories', $tenantId, self::UNSORTED_SUB, 'SUB'),
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return $this->unsorted = [$departmentId, $mainId, $subId];
    }

    /**
     * @param  array<int, string>  $unlisted  code id => SKU key
     * @param  array<string, int>  $productIds  'k:'.SKU => product id
     */
    private function relinkUnlisted(array $unlisted, array $productIds): int
    {
        $byKey = [];
        foreach ($productIds as $sku => $id) {
            $byKey[ItemsSource::key(substr($sku, 2))] = $id;
        }

        $relinked = 0;
        foreach ($unlisted as $codeId => $key) {
            if (isset($byKey[$key])) {
                $relinked += DB::table('unlisted_item_codes')->where('id', $codeId)->update(['product_id' => $byKey[$key]]);
            }
        }

        return $relinked;
    }

    /**
     * Opening stock for every positive available quantity, on the Main Branch:
     * a lot priced as the item is, the branch total, and a Bin Card line.
     * Lots continue the workspace's lot numbering.
     *
     * @param  list<array{product_id: int, item: array<string, mixed>}>  $lots
     */
    private function openingStock(int $tenantId, int $runId, int $branchId, array $lots, bool $costs, $now): float
    {
        if ($lots === []) {
            return 0.0;
        }

        $status = Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE);
        $movement = MovementType::idOf(MovementType::ADJUSTMENT);
        $sequence = DB::table('document_sequences')->where('tenant_id', $tenantId)->where('sequence_key', 'batch')->value('next_value');
        $next = max((int) $sequence, app(DocumentNumberService::class)->highestIssued('batch') + 1);
        $total = 0.0;

        foreach (array_chunk($lots, self::CHUNK) as $chunk) {
            $productIds = array_column($chunk, 'product_id');
            foreach (['branch_stock', 'stock_batches', 'stock_movements'] as $table) {
                if (DB::table($table)->where('tenant_id', $tenantId)->whereIn('product_id', $productIds)->exists()) {
                    throw new RuntimeException('VISVAM catalogue refresh refuses to overwrite existing stock or its history.');
                }
            }

            $batches = $stock = [];
            foreach ($chunk as $lot) {
                $item = $lot['item'];
                $price = $item['selling_price'] > 0 ? $item['selling_price'] : null;
                $batches[] = [
                    'tenant_id' => $tenantId, 'uuid' => (string) Str::ulid(),
                    'branch_id' => $branchId, 'product_id' => $lot['product_id'],
                    'internal_batch_number' => sprintf('BATCH-%06d', $next++),
                    'received_quantity' => $item['opening_quantity'], 'available_quantity' => $item['opening_quantity'],
                    'reserved_quantity' => 0, 'damaged_quantity' => 0,
                    'batch_cost' => $costs ? $item['cost'] : null,
                    'sale_price' => $price,
                    'discount_limit_price' => $price === null ? null : SupplierPricing::cashierLimit($price, $item['max_discount'], $item['max_discount_type']),
                    'status_id' => $status,
                    'notes' => "VISVAM opening stock (catalogue refresh 2026-12-15), source row {$item['row']}. Not a purchase.",
                    'created_at' => $now, 'updated_at' => $now,
                ];
                $stock[] = [
                    'tenant_id' => $tenantId, 'branch_id' => $branchId, 'product_id' => $lot['product_id'],
                    'quantity' => $item['opening_quantity'], 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            DB::table('stock_batches')->insert($batches);
            DB::table('branch_stock')->insert($stock);

            $lotIds = DB::table('stock_batches')->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                ->whereIn('product_id', $productIds)->pluck('id', 'product_id');
            $units = DB::table('products')->whereIn('id', $productIds)->pluck('base_unit_id', 'id');

            $entries = [];
            foreach ($chunk as $lot) {
                $item = $lot['item'];
                $total += $item['opening_quantity'];
                $entries[] = [
                    'tenant_id' => $tenantId, 'branch_id' => $branchId, 'product_id' => $lot['product_id'],
                    'stock_batch_id' => $lotIds[$lot['product_id']], 'movement_type_id' => $movement,
                    'reference_type' => VisvamsImport::class, 'reference_id' => $runId,
                    'reference_number' => 'VISVAM-OPENING',
                    'quantity_before' => 0, 'quantity_change' => $item['opening_quantity'], 'quantity_after' => $item['opening_quantity'],
                    'unit_id' => $units[$lot['product_id']], 'unit_cost' => $costs ? $item['cost'] : null,
                    'note' => "Opening stock from VISVAM's item sheet of 2026-12-15 (source row {$item['row']}), not a purchase.",
                    'created_at' => $now,
                ];
            }
            DB::table('stock_movements')->insert($entries);
        }

        if ($sequence === null) {
            DB::table('document_sequences')->insert(['tenant_id' => $tenantId, 'sequence_key' => 'batch', 'next_value' => $next, 'created_at' => $now, 'updated_at' => $now]);
        } else {
            DB::table('document_sequences')->where('tenant_id', $tenantId)->where('sequence_key', 'batch')->update(['next_value' => $next, 'updated_at' => $now]);
        }

        return round($total, 4);
    }

    /** No item code may belong to a product the purge kept (the system Packaging category). */
    private function assertCodesFree(int $tenantId, ItemsSource $source): void
    {
        $codes = array_values(array_unique(array_filter([...array_column($source->products, 'sku'), ...array_column($source->products, 'barcode')])));

        foreach (array_chunk($codes, self::CHUNK) as $chunk) {
            if (DB::table('products')->where('tenant_id', $tenantId)->where(fn ($q) => $q->whereIn('sku', $chunk)->orWhereIn('barcode', $chunk))->exists()
                || DB::table('product_units')->where('tenant_id', $tenantId)->whereIn('barcode', $chunk)->exists()) {
                throw new RuntimeException("Tenant {$tenantId} already has a product with a VISVAM item code; nothing was changed.");
            }
        }
    }

    /** The tenant's active Main Branch, created when there is none. */
    private function mainBranch(int $tenantId): int
    {
        $id = DB::table('warehouses')->where('tenant_id', $tenantId)->where('name', VisvamsInventoryImport::MAIN_BRANCH)
            ->where('is_active', true)->whereNull('deleted_at')->orderBy('id')->value('id');

        return (int) ($id ?? Branch::create(['tenant_id' => $tenantId, 'name' => VisvamsInventoryImport::MAIN_BRANCH, 'is_active' => true])->id);
    }

    /** @return array<string, int> unit code => id */
    private function units(): array
    {
        $units = [
            UnitOfMeasure::EACH => $this->unit(UnitOfMeasure::EACH, 'Each', false, true)->id,
            'VISVAM-LEGACY' => $this->unit('VISVAM-LEGACY', 'Legacy units (fractional)', true, true)->id,
        ];

        foreach ([UnitOfMeasure::KG => 'Kilogram', UnitOfMeasure::MTR => 'Metre'] as $code => $name) {
            $unit = $this->unit($code, $name, true, false);
            if ($unit !== null) {
                $units[$code] = $unit->id;
            }
        }

        return $units;
    }

    private function unit(string $code, string $name, bool $fractional, bool $required): ?UnitOfMeasure
    {
        $unit = UnitOfMeasure::query()->withTrashed()->firstOrCreate(['code' => $code],
            ['name' => $name, 'is_fractional' => $fractional, 'is_active' => true]);

        if ($unit->trashed() || ! $unit->is_active || (bool) $unit->is_fractional !== $fractional) {
            if ($required) {
                throw new RuntimeException("VISVAM catalogue refresh requires an active {$code} unit with the expected precision.");
            }

            return null;
        }

        return $unit;
    }

    /**
     * A product sold in fractions: by the metre or kilogram when its name says
     * "1M" / "1 KG", otherwise the legacy fractional unit.
     *
     * @param  array<string, int>  $units
     */
    private function fractionalUnit(string $name, array $units): int
    {
        if (isset($units[UnitOfMeasure::KG]) && preg_match('/\b\d+(\.\d+)?\s*KG\b/i', $name)) {
            return $units[UnitOfMeasure::KG];
        }
        if (isset($units[UnitOfMeasure::MTR]) && preg_match('/\b\d+\s*M\b/i', $name)) {
            return $units[UnitOfMeasure::MTR];
        }

        return $units['VISVAM-LEGACY'];
    }

    /** @return array<string, bool> the tracking flags every VISVAM product gets */
    private function trackingFlags(): array
    {
        $tracking = app(ProductTrackingSettings::class);

        return $tracking->forcedFlags() ?? ProductTrackingSettings::FIXED_FLAGS[$tracking->nearestAllowed(false, false, false)];
    }

    /** First five letters, then a counter, unique in the tenant's table (deleted rows included). */
    private function sortCode(string $table, int $tenantId, string $name, string $default): string
    {
        $base = substr(Str::upper(preg_replace('/[^A-Za-z]/', '', $name) ?? ''), 0, 5) ?: $default;
        $code = $base;
        $counter = 1;

        while (DB::table($table)->where('tenant_id', $tenantId)->where('sort_code', $code)->exists()) {
            $code = $base.($counter++);
        }

        return $code;
    }

    /** Decoding the source takes a few hundred MB; a deployment must not die on it. */
    private static function raiseLimits(): void
    {
        set_time_limit(0);

        $limit = trim((string) ini_get('memory_limit'));
        $bytes = (int) $limit * match (strtolower(substr($limit, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
        if ($limit !== '-1' && $bytes < 1024 ** 3) {
            ini_set('memory_limit', '1024M');
        }
    }
}
