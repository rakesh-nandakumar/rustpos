<?php

namespace App\Services\Tenancy\DataPurge;

use App\Models\Lookups\Status;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Deleting records never undoes what they did to rows that are kept: a promo
 * voucher keeps the usage its deleted redemptions counted, a customer keeps
 * the loyalty points a deleted invoice earned. Nothing in the app deletes such
 * records itself (every side effect lives in a service call), so a purge has
 * to repair that state.
 *
 * Only rows the purge actually touched are examined. Stock is the deliberate
 * exception: a deleted sale does not put its stock back (the goods left the
 * shop), and on-hand quantities change only when the operator asks for it
 * with the "zero on-hand stock" category.
 *
 * Every change is returned so the backup can record it and a restore can
 * reverse it:
 *   {kind: set,   table, id, column, old, new}   status reset (reversed only if still at `new`)
 *   {kind: delta, table, id, column, amount}     numeric adjustment (reversed by subtracting)
 */
final class TenantStateReconciler
{
    private const CHUNK = 500;

    /**
     * Must run BEFORE the rows are deleted: it reads what they reference.
     *
     * @return array{vouchers: list<int>, loyalty: list<array{customer_id: int, program_id: int, points: float, earned: float}>}
     */
    public function capture(PurgePlan $plan): array
    {
        $ids = $plan->ids;

        $vouchers = [];
        foreach (array_chunk($ids['voucher_redemptions'] ?? [], self::CHUNK) as $chunk) {
            foreach (DB::table('voucher_redemptions')->whereIn('id', $chunk)->distinct()->pluck('voucher_id') as $voucherId) {
                $vouchers[(int) $voucherId] = true;
            }
        }

        // Vouchers that are themselves being deleted need no repair.
        $vouchers = array_values(array_diff(array_keys($vouchers), $ids['vouchers'] ?? []));

        $loyalty = [];
        foreach (array_chunk($ids['loyalty_point_transactions'] ?? [], self::CHUNK) as $chunk) {
            $sums = DB::table('loyalty_point_transactions')
                ->whereIn('id', $chunk)
                // A reversed entry already took its points back out of the balance.
                ->where('is_reversed', false)
                ->selectRaw('customer_id, program_id, SUM(points) as points, SUM(CASE WHEN points > 0 THEN points ELSE 0 END) as earned')
                ->groupBy('customer_id', 'program_id')
                ->get();

            foreach ($sums as $row) {
                $key = $row->customer_id.':'.$row->program_id;
                $loyalty[$key] ??= ['customer_id' => (int) $row->customer_id, 'program_id' => (int) $row->program_id, 'points' => 0.0, 'earned' => 0.0];
                $loyalty[$key]['points'] += (float) $row->points;
                $loyalty[$key]['earned'] += (float) $row->earned;
            }
        }

        return ['vouchers' => $vouchers, 'loyalty' => array_values($loyalty)];
    }

    /**
     * What a purge will repair, in operator terms, for the preview. Reads
     * only; the real repairs are decided after the delete by {@see apply()}.
     *
     * @return list<array{kind: string, count: int, description: string}>
     */
    public function preview(PurgePlan $plan): array
    {
        $captured = $this->capture($plan);
        $repairs = [];

        if ($captured['vouchers'] !== []) {
            $repairs[] = [
                'kind' => 'Vouchers',
                'count' => count($captured['vouchers']),
                'description' => count($captured['vouchers']).' voucher(s) that are kept will have their usage count and remaining balance recalculated from the redemptions left.',
            ];
        }

        $balances = $this->existingBalances($plan->tenantId, $captured['loyalty'], $plan->ids['customer_loyalty_balances'] ?? []);

        if ($balances !== []) {
            $repairs[] = [
                'kind' => 'Loyalty points',
                'count' => count($balances),
                'description' => count($balances).' customer loyalty balance(s) will lose the points earned on the deleted records.',
            ];
        }

        if ($plan->zeroStock !== null) {
            $repairs[] = [
                'kind' => 'Stock',
                'count' => $plan->zeroStock['rows'],
                'description' => number_format($plan->zeroStock['rows']).' stock lot(s) and branch stock figure(s) '
                    .($plan->zeroStock['branches'] === null ? 'across every branch' : 'in the selected branch(es)')
                    .' will be set to zero on hand.',
            ];
        }

        return $repairs;
    }

    /**
     * Must run AFTER the rows are deleted.
     *
     * @param  array{vouchers: list<int>, loyalty: list<array{customer_id: int, program_id: int, points: float, earned: float}>}  $captured
     * @return list<array<string, mixed>>
     */
    public function apply(PurgePlan $plan, array $captured): array
    {
        $tenantId = $plan->tenantId;

        return [
            ...$this->reconcileVouchers($tenantId, $captured['vouchers']),
            ...$this->reconcileLoyalty($tenantId, $captured['loyalty']),
            ...($plan->zeroStock !== null ? $this->zeroStock($tenantId, $plan->zeroStock['targets']) : []),
        ];
    }

    /**
     * Reverses {@see apply()} for a restore. Numeric deltas are added back
     * (keeping anything the tenant did since); statuses are reset only if
     * nobody changed them in the meantime.
     *
     * @param  list<array<string, mixed>>  $changes
     * @return array{reverted: int, left_alone: int}
     */
    public function revert(int $tenantId, array $changes): array
    {
        $reverted = 0;
        $leftAlone = 0;

        foreach ($changes as $change) {
            $row = DB::table($change['table'])->where('tenant_id', $tenantId)->where('id', $change['id']);

            if ($change['kind'] === 'set') {
                $affected = $row->where($change['column'], $change['new'])->update([$change['column'] => $change['old']]);
            } else {
                $affected = $row->exists()
                    ? DB::table($change['table'])->where('tenant_id', $tenantId)->where('id', $change['id'])->increment($change['column'], -$change['amount'])
                    : 0;
            }

            $affected > 0 ? $reverted++ : $leftAlone++;
        }

        return ['reverted' => $reverted, 'left_alone' => $leftAlone];
    }

    /**
     * How many lots and branch stock rows hold stock — the "zero on-hand
     * stock" category's row count on the selection screen.
     */
    public function stockOnHandCount(int $tenantId): int
    {
        return DB::table('stock_batches')
            ->where('tenant_id', $tenantId)
            ->where(fn (Builder $q) => $q->where('available_quantity', '!=', 0)->orWhere('reserved_quantity', '!=', 0)->orWhere('damaged_quantity', '!=', 0))
            ->count()
            + DB::table('branch_stock')->where('tenant_id', $tenantId)->where('quantity', '!=', 0)->count();
    }

    /**
     * The lots and branch stock rows that hold stock, in the given branches
     * (null = every branch), leaving out rows the purge deletes anyway.
     *
     * @param  list<int>|null  $branches
     * @param  array<string, list<int>>  $deleted
     * @return array{stock_batches: list<int>, branch_stock: list<int>}
     */
    public function zeroStockTargets(int $tenantId, ?array $branches, array $deleted = []): array
    {
        $scoped = fn (Builder $q) => $q->where('tenant_id', $tenantId)->when($branches !== null, fn (Builder $qq) => $qq->whereIn('branch_id', $branches));

        $batches = DB::table('stock_batches')
            ->tap($scoped)
            ->where(fn (Builder $q) => $q->where('available_quantity', '!=', 0)->orWhere('reserved_quantity', '!=', 0)->orWhere('damaged_quantity', '!=', 0))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $stock = DB::table('branch_stock')
            ->tap($scoped)
            ->where('quantity', '!=', 0)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return [
            'stock_batches' => array_values(array_diff($batches, $deleted['stock_batches'] ?? [])),
            'branch_stock' => array_values(array_diff($stock, $deleted['branch_stock'] ?? [])),
        ];
    }

    /**
     * A promo voucher's counters follow its redemptions: used count and
     * remaining balance are recalculated from what is left, and a voucher the
     * deleted redemptions had exhausted becomes usable again.
     *
     * @param  list<int>  $voucherIds
     * @return list<array<string, mixed>>
     */
    private function reconcileVouchers(int $tenantId, array $voucherIds): array
    {
        $changes = [];
        $exhausted = TenantStatuses::id($tenantId, Status::CTX_VOUCHER, Status::VOUCHER_EXHAUSTED);
        $active = TenantStatuses::id($tenantId, Status::CTX_VOUCHER, Status::VOUCHER_ACTIVE);

        foreach (array_chunk($voucherIds, self::CHUNK) as $chunk) {
            $vouchers = DB::table('vouchers')->where('tenant_id', $tenantId)->whereIn('id', $chunk)
                ->get(['id', 'used_count', 'usage_limit', 'initial_balance', 'remaining_balance', 'status_id']);

            foreach ($vouchers as $voucher) {
                $left = DB::table('voucher_redemptions')
                    ->where('voucher_id', $voucher->id)
                    ->where('is_reversed', false)
                    ->selectRaw('COUNT(*) as n, COALESCE(SUM(redeemed_amount), 0) as total')
                    ->first();

                $update = [];
                $usedCount = (int) $left->n;

                if ($usedCount !== (int) $voucher->used_count) {
                    $update['used_count'] = $usedCount;
                    $changes[] = ['kind' => 'delta', 'table' => 'vouchers', 'id' => (int) $voucher->id, 'column' => 'used_count', 'amount' => $usedCount - (int) $voucher->used_count];
                }

                $remaining = $voucher->remaining_balance;

                if ($voucher->initial_balance !== null) {
                    $remaining = max(0.0, round((float) $voucher->initial_balance - (float) $left->total, 2));
                    $delta = round($remaining - (float) $voucher->remaining_balance, 2);

                    if ($delta != 0.0) {
                        $update['remaining_balance'] = $remaining;
                        $changes[] = ['kind' => 'delta', 'table' => 'vouchers', 'id' => (int) $voucher->id, 'column' => 'remaining_balance', 'amount' => $delta];
                    }
                }

                $stillExhausted = ($voucher->usage_limit !== null && $usedCount >= (int) $voucher->usage_limit)
                    || ($voucher->initial_balance !== null && (float) $remaining <= 0.001);

                if ($exhausted !== null && $active !== null && (int) $voucher->status_id === $exhausted && ! $stillExhausted) {
                    $update['status_id'] = $active;
                    $changes[] = ['kind' => 'set', 'table' => 'vouchers', 'id' => (int) $voucher->id, 'column' => 'status_id', 'old' => $exhausted, 'new' => $active];
                }

                if ($update !== []) {
                    DB::table('vouchers')->where('id', $voucher->id)->update($update);
                }
            }
        }

        return $changes;
    }

    /**
     * Takes back the points the deleted entries put on a balance — the same
     * arithmetic LoyaltyService uses to reverse one entry.
     *
     * @param  list<array{customer_id: int, program_id: int, points: float, earned: float}>  $deleted
     * @return list<array<string, mixed>>
     */
    private function reconcileLoyalty(int $tenantId, array $deleted): array
    {
        $changes = [];

        foreach ($this->existingBalances($tenantId, $deleted) as $entry) {
            $balance = $entry['balance'];

            $points = max(0.0, round((float) $balance->points_balance - $entry['points'], 2));
            $lifetime = max(0.0, round((float) $balance->lifetime_points - $entry['earned'], 2));
            $update = [];

            foreach (['points_balance' => $points, 'lifetime_points' => $lifetime] as $column => $new) {
                $delta = round($new - (float) $balance->{$column}, 2);

                if ($delta != 0.0) {
                    $update[$column] = $new;
                    $changes[] = ['kind' => 'delta', 'table' => 'customer_loyalty_balances', 'id' => (int) $balance->id, 'column' => $column, 'amount' => $delta];
                }
            }

            if ($update !== []) {
                DB::table('customer_loyalty_balances')->where('id', $balance->id)->update($update);
            }
        }

        return $changes;
    }

    /**
     * The balance rows the deleted loyalty entries were posted to, where the
     * balance itself survives.
     *
     * @param  list<array{customer_id: int, program_id: int, points: float, earned: float}>  $deleted
     * @param  list<int>  $alsoDeleted  balance ids the purge removes
     * @return list<array{balance: object, points: float, earned: float}>
     */
    private function existingBalances(int $tenantId, array $deleted, array $alsoDeleted = []): array
    {
        $gone = array_flip($alsoDeleted);
        $found = [];

        foreach ($deleted as $entry) {
            $balance = DB::table('customer_loyalty_balances')
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $entry['customer_id'])
                ->where('program_id', $entry['program_id'])
                ->first(['id', 'points_balance', 'lifetime_points']);

            if ($balance !== null && ! isset($gone[(int) $balance->id])) {
                $found[] = ['balance' => $balance, 'points' => $entry['points'], 'earned' => $entry['earned']];
            }
        }

        return $found;
    }

    /**
     * @param  array{stock_batches: list<int>, branch_stock: list<int>}  $targets
     * @return list<array<string, mixed>>
     */
    private function zeroStock(int $tenantId, array $targets): array
    {
        $changes = [];

        foreach ([
            'stock_batches' => ['available_quantity', 'reserved_quantity', 'damaged_quantity'],
            'branch_stock' => ['quantity'],
        ] as $table => $columns) {
            foreach (array_chunk($targets[$table] ?? [], self::CHUNK) as $chunk) {
                $rows = DB::table($table)->where('tenant_id', $tenantId)->whereIn('id', $chunk)->orderBy('id')->get(['id', ...$columns]);

                foreach ($rows as $row) {
                    foreach ($columns as $column) {
                        if ((float) $row->{$column} != 0.0) {
                            $changes[] = ['kind' => 'delta', 'table' => $table, 'id' => (int) $row->id, 'column' => $column, 'amount' => -(float) $row->{$column}];
                        }
                    }
                }

                DB::table($table)->where('tenant_id', $tenantId)->whereIn('id', $chunk)->update(array_fill_keys($columns, 0));
            }
        }

        return $changes;
    }
}
