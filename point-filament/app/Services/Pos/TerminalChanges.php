<?php

namespace App\Services\Pos;

use App\Filament\Pages\Pos;
use App\Services\BatchService;
use App\Services\CashierMaxDiscount;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use App\Services\DealService;
use App\Services\DiscountLimits;
use App\Services\NegativeStockLots;
use App\Services\PriceSettings;
use App\Services\SupplierPricing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use ReflectionClass;

/**
 * What changed since a till last asked, for a till that is already open.
 *
 * A till keeps the catalogue in the browser and asks every few seconds
 * ({@see Pos::terminalUpdates()}), so the question has to cost next to nothing
 * when the answer is "nothing": a few indexed reads on `updated_at`, and no
 * product is built unless one of its rows changed.
 *
 * `updated_at` is stamped when a row is written, not when its transaction
 * commits, and a long GRN commits well after its first write. So every question
 * looks OVERLAP seconds further back than the last one, and what the till
 * already has from that stretch is recognised by a fingerprint of the rows'
 * contents rather than by their time (a second change within the same second
 * would otherwise be missed).
 */
final class TerminalChanges
{
    /** Seconds each question looks back past the last: the longest a write may take to commit. */
    private const OVERLAP = 120;

    /** More changed rows than this and the till is sent the whole catalogue instead. */
    private const MAX_ROWS = 4000;

    /** A till away for longer than this starts again from the whole catalogue. */
    private const MAX_DAYS = 14;

    /** The columns of each table that show up on a product at the till. */
    private const SOURCES = [
        'products' => ['id', 'name', 'sku', 'barcode', 'image_url', 'vat_rate', 'is_active', 'is_batch_tracked', 'is_expiry_tracked', 'main_category_id', 'sub_category_id', 'base_unit_id', 'markup_percentage', 'default_supplier_price', 'default_selling_price', 'max_discount', 'max_discount_type', 'deleted_at'],
        'product_suppliers' => ['supplier_price', 'sale_price', 'max_discount', 'max_discount_type'],
        'branch_stock' => ['quantity'],
        'stock_batches' => ['available_quantity', 'sale_price', 'batch_cost', 'discount_limit_price', 'min_sale_price', 'expiry_date', 'status_id', 'deleted_at'],
        'product_serials' => ['status_id', 'deleted_at'],
    ];

    /** What the code that works out a product's figures is made of: a new version of it makes every kept catalogue stale. */
    private const BUILT_BY = [
        Pos::class, BatchService::class, CashierMaxDiscount::class, CostTracking::class, DealService::class,
        DiscountLimits::class, NegativeStockLots::class, PriceSettings::class, SupplierPricing::class,
    ];

    public function __construct(private readonly CurrentContext $context) {}

    /** Where the next question starts from. Read it before the data it goes with. */
    public function cursor(): string
    {
        return now()->format('Y-m-d H:i:s');
    }

    public function usableCursor(mixed $cursor): ?string
    {
        if (! is_string($cursor) || ! Carbon::canBeCreatedFromFormat($cursor, 'Y-m-d H:i:s')) {
            return null;
        }

        return $cursor <= $this->cursor() && $cursor >= now()->subDays(self::MAX_DAYS)->format('Y-m-d H:i:s') ? $cursor : null;
    }

    /**
     * The products with a row written since the cursor.
     *
     * @param  array<int|string, mixed>  $have  product id => fingerprint, the `seen` of the till's last answer
     * @return array{ids: list<int>, seen: array<int, string>}|null null when there are too many to send one by one
     */
    public function products(int $branchId, string $cursor, array $have): ?array
    {
        $rows = [];
        $from = $this->before($cursor);

        foreach (self::SOURCES as $table => $columns) {
            $product = $table === 'products' ? 'id' : 'product_id';
            $found = DB::table($table)
                ->where('tenant_id', $this->context->tenantId())
                ->when(in_array($table, ['branch_stock', 'stock_batches'], true), fn ($query) => $query->where('branch_id', $branchId))
                ->where('updated_at', '>=', $from)
                ->orderBy('id')
                ->limit(self::MAX_ROWS + 1)
                ->get([$product.' as of_product', 'id as row_id', 'updated_at', ...$columns]);

            if ($found->count() > self::MAX_ROWS) {
                return null;
            }

            foreach ($found as $row) {
                $rows[(int) $row->of_product][] = [(string) $row->updated_at, $table.json_encode($row)];
            }
        }

        $changed = [];
        $seen = [];
        $recent = $this->before($this->cursor());

        foreach ($rows as $id => $written) {
            if (($have[$id] ?? null) !== self::fingerprint($written, $from)) {
                $changed[] = $id;
            }
            // Only what the next question will look at again.
            if (($print = self::fingerprint($written, $recent)) !== null) {
                $seen[$id] = $print;
            }
        }

        return ['ids' => $changed, 'seen' => $seen];
    }

    /**
     * The customers added or edited since the cursor, in the shape the page
     * carries them, and the ids of those no longer offered.
     *
     * @return array{rows: list<object>, removed: list<int>, seen: ?string}|null null when the till has them already
     */
    public function customers(string $cursor, mixed $have): ?array
    {
        $rows = DB::table('customers')
            ->where('tenant_id', $this->context->tenantId())
            ->where('updated_at', '>=', $this->before($cursor))
            ->orderBy('id')
            ->get(['id', 'business_name', 'phone', 'is_active', 'deleted_at', 'updated_at']);

        $written = $rows->map(fn (object $row): array => [(string) $row->updated_at, json_encode($row)])->all();

        if (self::fingerprint($written, $this->before($cursor)) === $have) {
            return null;
        }

        [$offered, $gone] = $rows->partition(fn (object $row): bool => (bool) $row->is_active && $row->deleted_at === null);

        return [
            'rows' => $offered->map(fn (object $row): array => ['id' => (int) $row->id, 'business_name' => $row->business_name, 'phone' => $row->phone])->values()->all(),
            'removed' => $gone->pluck('id')->map(fn ($id): int => (int) $id)->values()->all(),
            'seen' => self::fingerprint($written, $this->before($this->cursor())),
        ];
    }

    /**
     * Stands for everything behind a product's figures that is not one of its
     * own rows: the workspace's settings, its categories and units, a data
     * purge, the code itself, and any migration (those that correct data do not
     * all stamp the rows). When it changes, the catalogue is sent again whole.
     */
    public function catalogSignature(int $branchId): string
    {
        return $this->sign([
            $branchId,
            config('app.timezone'),
            self::codeVersion(),
            ...$this->stamps(['tenant_settings', 'main_categories', 'sub_categories', 'departments', 'unit_of_measures']),
            DB::table('tenant_data_purges')->where('tenant_id', $this->context->tenantId())->max('id'),
            DB::table('storage_settings')->max('updated_at'),
            DB::table(config('database.migrations.table', 'migrations'))->max('id'),
        ]);
    }

    /**
     * Stands for what the page reads once besides the catalogue (combos, payment
     * methods, unlisted codes, settings, this user's permissions…). Grants and
     * dates that arrive do not stamp a row, so it also turns over every few
     * minutes; the till is only sent what really differs.
     */
    public function pageSignature(int $branchId): string
    {
        return $this->sign([
            $branchId,
            (int) auth()->id(),
            intdiv(now()->getTimestamp(), 300),
            ...$this->stamps([
                'tenant_settings', 'payment_methods', 'card_machines', 'unlisted_item_codes', 'cart_discounts',
                'product_bundles', 'bundle_items', 'employees', 'departments', 'main_categories', 'sub_categories',
                'unit_of_measures', 'voucher_types', 'cash_movement_reasons', 'roles', 'users',
            ]),
        ]);
    }

    /** Stands for the sales on hold at the branch. */
    public function heldSignature(int $branchId): string
    {
        $row = DB::table('held_sales')
            ->where('tenant_id', $this->context->tenantId())
            ->where('branch_id', $branchId)
            ->where('status', 'held')
            ->selectRaw('COUNT(*) AS n, MAX(updated_at) AS latest, SUM(id) AS ids')
            ->first();

        return $this->sign((array) $row);
    }

    /**
     * How many rows each table has for the workspace and when one was last
     * written, in one query.
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function stamps(array $tables): array
    {
        $query = null;

        foreach ($tables as $table) {
            $one = DB::table($table)
                ->where('tenant_id', $this->context->tenantId())
                ->selectRaw("'{$table}' AS source, COUNT(*) AS n, MAX(updated_at) AS latest");
            $query = $query === null ? $one : $query->unionAll($one);
        }

        return $query->get()->map(fn (object $row): string => "{$row->source}:{$row->n}:{$row->latest}")->sort()->values()->all();
    }

    private function before(string $cursor): string
    {
        return Carbon::createFromFormat('Y-m-d H:i:s', $cursor)->subSeconds(self::OVERLAP)->format('Y-m-d H:i:s');
    }

    /** @param  list<array{0: string, 1: string}>  $written  [updated_at, contents] */
    private static function fingerprint(array $written, string $from): ?string
    {
        $contents = [];

        foreach ($written as [$at, $content]) {
            if ($at >= $from) {
                $contents[] = $content;
            }
        }

        return $contents === [] ? null : substr(md5(implode('|', $contents)), 0, 12);
    }

    private function sign(array $parts): string
    {
        return substr(md5((string) json_encode($parts)), 0, 16);
    }

    private static function codeVersion(): string
    {
        static $version = null;

        return $version ??= md5(implode('', array_map(
            fn (string $class): string => (string) md5_file((new ReflectionClass($class))->getFileName()),
            self::BUILT_BY,
        )));
    }
}
