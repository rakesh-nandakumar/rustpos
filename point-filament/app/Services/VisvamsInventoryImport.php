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
use App\Support\Visvams\CatalogueSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Replaces everything VISVAM TRADERS (tenants 13 and 14) had in the system
 * with the catalogue in database/data/visvam-traders/ ({@see CatalogueSource}).
 *
 * Per tenant, in one transaction — a failure leaves the tenant as it was:
 *
 *  1. Purge with the Master Control data-purge engine: the products and
 *     categories, stock, suppliers and their payments, purchasing documents,
 *     sales documents and promotions. It follows the real foreign keys and
 *     writes a backup, so the old data can be restored from Master Control →
 *     tenant → Data for the usual retention period. Users, branches, tills,
 *     customers, settings and lookups are never touched.
 *  2. Load the supplier master (code, category, city, phone, fax, credit days
 *     as Payment Terms, contact person as the primary contact), the department
 *     → main → sub category tree, and every item as its own product with its
 *     one supplier as the product's supplier, with its supplier prices
 *     (Supplier Price = cost, Selling Price = cash price, Max. Cashier
 *     Discount = fixed discount).
 *  3. Post each positive available quantity as opening stock on the Main
 *     Branch: a lot at the item's cost and price, the branch total and a Bin
 *     Card line. Not a purchase: no GRN and nothing owed to a supplier.
 *  4. Keep every source row, as delivered, with its review flags
 *     (`php artisan visvams:review`).
 */
final class VisvamsInventoryImport
{
    /**
     * The load a tenant has had. A tenant with a completed import under this
     * key is skipped; a new key reloads every VISVAM tenant (2026-12-08: the
     * full rerun of 2026_12_08_120000_rerun_visvams_catalogue).
     */
    public const KEY = 'visvams-catalogue-2026-12-08';

    public const TENANTS = [13, 14];

    public const MAIN_BRANCH = 'Main Branch';

    /** The data-purge categories that make up "everything the old catalogue touched". */
    public const PURGE_CATEGORIES = [
        'catalog_products', 'catalog_promotions',
        'stock_lots', 'stock_history', 'stock_damages',
        'suppliers', 'supplier_payments', 'purchasing_documents',
        'sales_invoices', 'sales_payments', 'sales_pending', 'sales_orders', 'quotations', 'sales_returns', 'discount_codes',
    ];

    private const CHUNK = 500;

    /**
     * Tables whose rows are a workspace's own trading on this server — what a
     * reload would clear with the old catalogue. A workspace with any is left
     * as it is unless the reload is forced ({@see tradingRecords()}).
     */
    private const TRADING_TABLES = ['invoices', 'grns', 'sales_orders', 'quotations', 'supplier_payments', 'held_sales'];

    /**
     * Missing local tenants are skipped, never replaced or fabricated. So is a
     * tenant that has sales, receipts or payments of its own, unless `$force`.
     */
    public function run(array $tenantIds = [14, 13], bool $force = false): array
    {
        if (array_diff($tenantIds, self::TENANTS) !== []) {
            throw new RuntimeException('VISVAM data may only be imported into tenants 13 and 14.');
        }

        $tenants = Tenant::query()->whereIn('id', $tenantIds)->get()->keyBy('id');
        $results = [];
        $source = null;

        foreach (array_unique($tenantIds) as $id) {
            if (! isset($tenants[$id])) {
                $results[$id] = 'tenant_missing';

                continue;
            }

            // The reload clears the workspace's sales and stock first. Ids are
            // not the same on every server, so a workspace that is not VISVAM's
            // by name is never touched, whatever its id.
            if (! self::isVisvams($tenants[$id])) {
                Log::warning("VISVAM import: tenant {$id} is \"{$tenants[$id]->name}\", not VISVAM; it was left untouched.");
                $results[$id] = 'not_visvams';

                continue;
            }

            self::raiseLimits();
            $source ??= CatalogueSource::load();
            $results[$id] = app(CurrentContext::class)->runForTenant($tenants[$id], fn (): string => $this->reload($tenants[$id], $source, $force));
        }

        return $results;
    }

    /** Whether a workspace is VISVAM's by its name (VISVAM TRADERS, Visvams, …). */
    public static function isVisvams(Tenant $tenant): bool
    {
        return str_contains(mb_strtolower((string) $tenant->name), 'visvam');
    }

    /**
     * The TRADING_TABLES a workspace has rows in.
     *
     * @return list<string>
     */
    public function tradingRecords(int $tenantId): array
    {
        return array_values(array_filter(self::TRADING_TABLES, fn (string $table): bool => Schema::hasTable($table)
            && Schema::hasColumn($table, 'tenant_id')
            && DB::table($table)->where('tenant_id', $tenantId)->exists()));
    }

    private function reload(Tenant $tenant, CatalogueSource $source, bool $force = false): string
    {
        $purge = null;

        try {
            return DB::transaction(function () use ($tenant, $source, $force, &$purge): string {
                DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->first();

                $done = DB::table('visvams_imports')->where('tenant_id', $tenant->id)->where('import_key', self::KEY)->first();
                if ($done !== null) {
                    if ($done->completed_at === null) {
                        throw new RuntimeException("Tenant {$tenant->id} has an incomplete VISVAM import; review before retrying.");
                    }

                    return 'already_imported';
                }

                // Never clears sales, receipts or payments the workspace made
                // here by itself (a deployment's migration): only when told to.
                $trading = $this->tradingRecords($tenant->id);
                if ($trading !== [] && ! $force) {
                    Log::warning("VISVAM import: tenant {$tenant->id} has records of its own (".implode(', ', $trading).'); it was left untouched. To replace them as well, run `php artisan visvams:import --tenant='.$tenant->id.' --force` (a restorable backup is kept).');

                    return 'kept_trading_records';
                }

                $this->assertReady();
                $purge = $this->purge($tenant);
                $this->tidy($tenant, $source);
                $this->import($tenant, $source, $purge);

                return 'imported';
            });
        } catch (Throwable $e) {
            // The purge's rows came back with the rollback; its backup file did not.
            if ($purge?->backup_path && PurgeBackup::exists($purge->backup_path)) {
                PurgeBackup::delete($purge->backup_path);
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
                throw new RuntimeException("VISVAM import requires the {$what} lookup.");
            }
        }

        $flags = $this->trackingFlags();
        if ($flags['is_serial_tracked'] || $flags['is_expiry_tracked']) {
            throw new RuntimeException('This workspace requires serial numbers or expiry dates, which the VISVAM data does not have.');
        }
    }

    private function purge(Tenant $tenant): ?TenantDataPurge
    {
        $selections = app(PurgeCatalog::class)->normalize(
            array_map(fn (string $key): array => ['key' => $key], self::PURGE_CATEGORIES),
            $tenant->id,
        );
        $plan = app(PurgePlanner::class)->plan($tenant->id, $selections);

        if ($plan->isEmpty()) {
            return null;
        }

        return app(DataPurgeService::class)->execute(
            $tenant,
            $selections,
            $plan->fingerprint,
            null,
            false,
            'VISVAM catalogue reload ('.self::KEY.'): the old catalogue, stock, suppliers, purchasing and sales were cleared before the new data set was loaded.',
        );
    }

    /**
     * What the purge leaves that belonged to the old catalogue: its import
     * records, and departments nothing is filed under any more.
     */
    private function tidy(Tenant $tenant, CatalogueSource $source): void
    {
        DB::table('visvams_import_rows')->where('tenant_id', $tenant->id)->delete();
        DB::table('visvams_imports')->where('tenant_id', $tenant->id)->delete();

        $used = fn (string $table) => fn ($query) => $query->select(DB::raw(1))->from($table)->whereColumn("{$table}.department_id", 'departments.id');

        DB::table('departments')
            ->where('tenant_id', $tenant->id)
            ->whereNotIn('name', $source->departments())
            ->whereNotExists($used('main_categories'))
            ->whereNotExists($used('sub_categories'))
            ->whereNotExists($used('products'))
            ->whereNotExists($used('suppliers'))
            ->delete();
    }

    private function import(Tenant $tenant, CatalogueSource $source, ?TenantDataPurge $purge): void
    {
        $tenantId = $tenant->id;
        $now = now();
        $costs = app(CostTracking::class)->enabled();
        $flags = $this->trackingFlags();
        $branchId = $this->mainBranch($tenantId);
        $units = $this->units();

        $this->assertCodesFree($tenantId, $source);

        $supplierIds = $this->suppliers($tenantId, $source, $now);
        [$departmentIds, $mainIds, $subIds] = $this->categories($tenantId, $source, $now);

        $runId = DB::table('visvams_imports')->insertGetId([
            'tenant_id' => $tenantId,
            'import_key' => self::KEY,
            'source_fingerprints' => json_encode(CatalogueSource::FILES, JSON_THROW_ON_ERROR),
            'source_reports' => json_encode($source->reports, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // ── Products, their supplier and prices, and the source row each came from.
        $productIds = [];
        $lots = [];
        $flagCounts = [];

        // Each product has its one supplier (products.supplier_id). When this runs
        // from the 2026-11-27 migration the column does not exist yet; the
        // 2026-12-06 migration sets it from visvams_import_rows then.
        $ownSupplier = Schema::hasColumn('products', 'supplier_id');
        // The product master's default prices (2026_12_12_000001): the same prices
        // as the supplier row below, on the product itself.
        $ownPrices = Schema::hasColumn('products', 'default_selling_price');

        foreach (array_chunk($source->products, self::CHUNK) as $chunk) {
            $rows = [];
            foreach ($chunk as $item) {
                $rows[] = ($ownSupplier ? ['supplier_id' => $supplierIds[$item['supplier_code']]] : [])
                    + ($ownPrices ? [
                        'default_supplier_price' => $costs ? $item['cost'] : null,
                        'default_selling_price' => $item['selling_price'],
                        'max_discount' => $item['max_discount'],
                        'max_discount_type' => 'fixed',
                    ] : []) + [
                    'tenant_id' => $tenantId,
                    'uuid' => (string) Str::ulid(),
                    'sku' => $item['sku'],
                    'barcode' => $item['barcode'],
                    'name' => Str::limit(preg_replace('/\s+/', ' ', $item['name']), 200, ''),
                    'department_id' => $departmentIds[$item['department']],
                    'main_category_id' => $mainIds[$item['department']][$item['main_category']],
                    'sub_category_id' => $subIds[$item['department']][$item['main_category']][$item['sub_category']],
                    'base_unit_id' => $item['fractional'] ? $this->fractionalUnit($item['name'], $units) : $units[UnitOfMeasure::EACH],
                    'is_active' => true,
                    'vat_rate' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ] + $flags;
            }
            // Intentional bulk insert: every check a product save would make was
            // made above for the whole data set, and nothing existing is updated.
            DB::table('products')->insert($rows);

            $ids = DB::table('products')->where('tenant_id', $tenantId)->whereIn('sku', array_column($chunk, 'sku'))->get(['id', 'sku']);
            foreach ($ids as $product) {
                $productIds['k:'.$product->sku] = (int) $product->id;
            }

            $prices = $audit = [];
            foreach ($chunk as $item) {
                $productId = $productIds['k:'.$item['sku']] ?? throw new RuntimeException("VISVAM product {$item['sku']} was not saved; the import was rolled back.");
                $supplierId = $supplierIds[$item['supplier_code']];

                $prices[] = [
                    'tenant_id' => $tenantId,
                    'product_id' => $productId,
                    'supplier_id' => $supplierId,
                    'supplier_price' => $costs ? $item['cost'] : null,
                    'sale_price' => $item['selling_price'],
                    'max_discount' => $item['max_discount'],
                    'max_discount_type' => 'fixed',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $audit[] = [
                    'tenant_id' => $tenantId,
                    'import_id' => $runId,
                    'product_id' => $productId,
                    'supplier_id' => $supplierId,
                    'source_file' => CatalogueSource::PRODUCTS,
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

        // ── Everything is where it should be, or nothing is kept.
        $expected = count($source->products);
        $imported = fn () => DB::table('visvams_import_rows')->select('product_id')->where('import_id', $runId);
        $counts = [
            'products' => DB::table('products')->where('tenant_id', $tenantId)->whereIn('id', $imported())->count(),
            // Each product with exactly the supplier its source row names.
            'product_suppliers' => DB::table('product_suppliers')
                ->join('visvams_import_rows', fn ($join) => $join
                    ->on('visvams_import_rows.product_id', '=', 'product_suppliers.product_id')
                    ->on('visvams_import_rows.supplier_id', '=', 'product_suppliers.supplier_id'))
                ->where('visvams_import_rows.import_id', $runId)
                ->where('product_suppliers.tenant_id', $tenantId)
                ->count(),
            'source_rows' => count($productIds) === $expected ? DB::table('visvams_import_rows')->where('import_id', $runId)->count() : -1,
            'suppliers' => DB::table('suppliers')->where('tenant_id', $tenantId)->whereIn('code', array_keys($supplierIds))->count(),
            'opening_lots' => DB::table('stock_batches')->where('tenant_id', $tenantId)->where('branch_id', $branchId)->whereIn('product_id', $imported())->count(),
            // Each product's own supplier is the one its source row names.
            'product_supplier' => $ownSupplier ? DB::table('products')
                ->join('visvams_import_rows', fn ($join) => $join
                    ->on('visvams_import_rows.product_id', '=', 'products.id')
                    ->on('visvams_import_rows.supplier_id', '=', 'products.supplier_id'))
                ->where('visvams_import_rows.import_id', $runId)
                ->count() : null,
            'opening_movements' => DB::table('stock_movements')->where('tenant_id', $tenantId)->where('reference_type', VisvamsImport::class)->where('reference_id', $runId)->count(),
        ];
        if ($counts['products'] !== $expected || $counts['product_suppliers'] !== $expected || $counts['source_rows'] !== $expected
            || $counts['suppliers'] !== count($source->suppliers)
            || ($ownSupplier && $counts['product_supplier'] !== $expected)
            || $counts['opening_lots'] !== count($lots) || $counts['opening_movements'] !== count($lots)) {
            throw new RuntimeException('VISVAM import verification failed; the import was rolled back. '.json_encode($counts));
        }

        ksort($flagCounts);
        DB::table('visvams_imports')->where('id', $runId)->update([
            'counts' => json_encode($counts + [
                'supplier_contacts' => DB::table('supplier_contacts')->where('tenant_id', $tenantId)->count(),
                'main_categories' => count($mainIds, COUNT_RECURSIVE) - count($mainIds),
                'sub_categories' => DB::table('sub_categories')->where('tenant_id', $tenantId)->whereIn('main_category_id', array_merge(...array_map('array_values', array_values($mainIds))))->count(),
                'opening_quantity' => $opening,
                'costs_recorded' => $costs,
                'review_flags' => $flagCounts,
                'purge' => $purge?->uuid,
                'purged_rows' => $purge?->total_rows ?? 0,
            ], JSON_THROW_ON_ERROR),
            'completed_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The supplier master, with each code as given. Credit days become the
     * matching Payment Terms ("Net 45 Days"); a real contact person becomes
     * the supplier's primary contact. Placeholders the legacy system printed
     * for an empty field ("DEF", "MR") are left out.
     *
     * @return array<string, int> supplier code => id
     */
    private function suppliers(int $tenantId, CatalogueSource $source, $now): array
    {
        $status = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
        $terms = [];
        $rows = [];

        foreach ($source->suppliers as $supplier) {
            $days = $supplier['credit_days'];
            if ($days !== null) {
                $terms[$days] ??= $this->paymentTerm($tenantId, $days, $now);
            }

            $rows[] = [
                'tenant_id' => $tenantId,
                'uuid' => (string) Str::ulid(),
                'code' => $supplier['code'],
                'name' => $supplier['name'],
                'category' => $supplier['category'],
                'city' => $supplier['city'],
                'phone' => $supplier['phone'],
                'fax' => $supplier['fax'],
                'payment_terms_id' => $days === null ? null : $terms[$days],
                'credit_limit' => 0,
                'outstanding_balance' => 0,
                'opening_balance' => 0,
                'opening_balance_type' => 'debit',
                'status_id' => $status,
                'is_blacklisted' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('suppliers')->insert($chunk);
        }

        $ids = [];
        foreach (DB::table('suppliers')->where('tenant_id', $tenantId)->get(['id', 'code']) as $row) {
            $ids[$row->code] = (int) $row->id;
        }

        $contacts = [];
        foreach ($source->suppliers as $code => $supplier) {
            if ($supplier['contact_person'] !== null) {
                $contacts[] = [
                    'tenant_id' => $tenantId,
                    'uuid' => (string) Str::ulid(),
                    'supplier_id' => $ids[$code],
                    'name' => Str::limit($supplier['contact_person'], 100, ''),
                    'is_primary' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }
        foreach (array_chunk($contacts, 200) as $chunk) {
            DB::table('supplier_contacts')->insert($chunk);
        }

        return $ids;
    }

    /** The workspace's payment term for this many credit days, added when there is none. */
    private function paymentTerm(int $tenantId, int $days, $now): int
    {
        $code = $days === 0 ? 'cod' : "net{$days}";
        $existing = DB::table('payment_terms')->where('tenant_id', $tenantId)
            ->where(fn ($q) => $q->where('code', $code)->orWhere(fn ($q) => $q->where('net_days', $days)->where('is_active', true)))
            ->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [$code])
            ->orderBy('id')
            ->value('id');

        return (int) ($existing ?? DB::table('payment_terms')->insertGetId([
            'tenant_id' => $tenantId,
            'code' => $code,
            'name' => $days === 1 ? 'Net 1 Day' : "Net {$days} Days",
            'net_days' => $days,
            'sort_order' => 100 + $days,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]));
    }

    /**
     * Department → main category → sub category, as in the source. A main
     * category name is unique in a workspace, so one that two departments
     * both use is named after its department the second time
     * ("Electrical Items (Default Department)").
     *
     * @return array{0: array<string, int>, 1: array<string, array<string, int>>, 2: array<string, array<string, array<string, int>>>}
     */
    private function categories(int $tenantId, CatalogueSource $source, $now): array
    {
        $key = fn (string $value): string => mb_strtoupper(trim($value));
        $codes = [
            'departments' => $this->codesInUse('departments', $tenantId),
            'main_categories' => $this->codesInUse('main_categories', $tenantId),
            'sub_categories' => $this->codesInUse('sub_categories', $tenantId),
        ];
        $mainNames = [];
        foreach (DB::table('main_categories')->where('tenant_id', $tenantId)->pluck('name') as $name) {
            $mainNames[$key($name)] = true;
        }

        $departments = $mains = $subs = [];

        foreach ($source->products as $item) {
            [$d, $m, $s] = [$item['department'], $item['main_category'], $item['sub_category']];

            if (! isset($departments[$d])) {
                $existing = DB::table('departments')->where('tenant_id', $tenantId)->where('name', $d)->first();
                if ($existing !== null) {
                    DB::table('departments')->where('id', $existing->id)->update(['is_active' => true, 'deleted_at' => null, 'updated_at' => $now]);
                    $departments[$d] = (int) $existing->id;
                } else {
                    $departments[$d] = DB::table('departments')->insertGetId([
                        'tenant_id' => $tenantId, 'name' => $d,
                        'sort_code' => $this->sortCode($d, 'DEP', $codes['departments']),
                        'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            if (! isset($mains[$d][$m])) {
                $name = $m;
                if (isset($mainNames[$key($name)])) {
                    $name = Str::limit("{$m} ({$d})", 100, '');
                }
                if (isset($mainNames[$key($name)])) {
                    throw new RuntimeException("VISVAM main category \"{$name}\" already exists in tenant {$tenantId}.");
                }
                $mainNames[$key($name)] = true;
                $mains[$d][$m] = DB::table('main_categories')->insertGetId([
                    'tenant_id' => $tenantId, 'department_id' => $departments[$d], 'name' => $name,
                    'sort_code' => $this->sortCode($name, 'CAT', $codes['main_categories']),
                    'is_active' => true, 'is_system' => false, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            if (! isset($subs[$d][$m][$s])) {
                $taken = array_map($key, array_keys($subs[$d][$m] ?? []));
                if (in_array($key($s), $taken, true)) {
                    throw new RuntimeException("VISVAM sub category \"{$s}\" appears twice under \"{$m}\".");
                }
                $subs[$d][$m][$s] = DB::table('sub_categories')->insertGetId([
                    'tenant_id' => $tenantId, 'main_category_id' => $mains[$d][$m], 'department_id' => $departments[$d],
                    'name' => Str::limit($s, 100, ''),
                    'sort_code' => $this->sortCode($s, 'SUB', $codes['sub_categories']),
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        return [$departments, $mains, $subs];
    }

    /**
     * Opening stock for every positive available quantity, on the Main Branch:
     * a lot priced as the item is (Selling Price, the Cashier Discount Limit
     * its Max. Cashier Discount leaves, cost when the workspace records costs),
     * the branch total, and a Bin Card line. Lots are numbered like any other
     * (BATCH-000001…), continuing the workspace's lot numbering.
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
        $numbers = app(DocumentNumberService::class);
        $next = $numbers->highestIssued('batch') + 1;
        $total = 0.0;

        foreach (array_chunk($lots, self::CHUNK) as $chunk) {
            $productIds = array_column($chunk, 'product_id');
            foreach (['branch_stock', 'stock_batches', 'stock_movements'] as $table) {
                if (DB::table($table)->where('tenant_id', $tenantId)->where('branch_id', $branchId)->whereIn('product_id', $productIds)->exists()) {
                    throw new RuntimeException('VISVAM import refuses to overwrite existing stock or its history.');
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
                    'discount_limit_price' => $price === null ? null : SupplierPricing::cashierLimit($price, $item['max_discount'], 'fixed'),
                    'status_id' => $status,
                    'notes' => "VISVAM opening stock, source row {$item['row']}. Carried over from the legacy system, not a purchase.",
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
                    'note' => "Opening stock carried over from VISVAM's legacy system (source row {$item['row']}), not a purchase.",
                    'created_at' => $now,
                ];
            }
            DB::table('stock_movements')->insert($entries);
        }

        // Later lots continue from here.
        $existing = DB::table('document_sequences')->where('tenant_id', $tenantId)->where('sequence_key', 'batch')->value('next_value');
        if ($existing === null) {
            DB::table('document_sequences')->insert(['tenant_id' => $tenantId, 'sequence_key' => 'batch', 'next_value' => $next, 'created_at' => $now, 'updated_at' => $now]);
        } elseif ((int) $existing < $next) {
            DB::table('document_sequences')->where('tenant_id', $tenantId)->where('sequence_key', 'batch')->update(['next_value' => $next, 'updated_at' => $now]);
        }

        return round($total, 4);
    }

    /** No item code may already belong to a product the purge kept (the system Packaging category). */
    private function assertCodesFree(int $tenantId, CatalogueSource $source): void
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
        $id = DB::table('warehouses')->where('tenant_id', $tenantId)->where('name', self::MAIN_BRANCH)
            ->where('is_active', true)->whereNull('deleted_at')->orderBy('id')->value('id');

        return (int) ($id ?? Branch::create(['tenant_id' => $tenantId, 'name' => self::MAIN_BRANCH, 'is_active' => true])->id);
    }

    /** @return array<string, int> unit code => id */
    private function units(): array
    {
        $units = [
            UnitOfMeasure::EACH => $this->unit(UnitOfMeasure::EACH, 'Each', false, true)->id,
            'VISVAM-LEGACY' => $this->unit('VISVAM-LEGACY', 'Legacy units (fractional)', true, true)->id,
        ];

        // Weighed and measured goods use the real unit when the workspace has it.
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
                throw new RuntimeException("VISVAM import requires an active {$code} unit with the expected precision.");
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

    /** @return array<string, true> */
    private function codesInUse(string $table, int $tenantId): array
    {
        $codes = [];
        foreach (DB::table($table)->where('tenant_id', $tenantId)->whereNotNull('sort_code')->pluck('sort_code') as $code) {
            $codes[mb_strtoupper((string) $code)] = true;
        }

        return $codes;
    }

    /**
     * {@see \App\Support\SortCodeGenerator}'s algorithm — first five letters,
     * then a counter — kept in memory so 1,300 categories need no query each.
     *
     * @param  array<string, true>  $used
     */
    private function sortCode(string $name, string $default, array &$used): string
    {
        $base = substr(Str::upper(preg_replace('/[^A-Za-z]/', '', $name) ?? ''), 0, 5) ?: $default;
        $code = $base;
        $counter = 1;

        while (isset($used[$code])) {
            $code = $base.($counter++);
        }
        $used[$code] = true;

        return $code;
    }

    /** Decoding the source takes a few hundred MB; a deployment must not die on it. */
    private static function raiseLimits(): void
    {
        set_time_limit(0);

        $limit = ini_get('memory_limit');
        if ($limit !== false && $limit !== '-1' && self::bytes($limit) < 1024 * 1024 * 1024) {
            ini_set('memory_limit', '1024M');
        }
    }

    private static function bytes(string $value): int
    {
        $number = (int) $value;

        return match (strtolower(substr(trim($value), -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
