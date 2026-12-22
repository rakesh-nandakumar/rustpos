<?php

namespace App\Services\Pos;

use App\Exceptions\CheckoutRejected;
use App\Filament\Resources\StockAdjustmentResource;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\AdjustmentReason;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\QueuedSale;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use App\Services\NegativeStockLots;
use App\Services\NewLotAdjustment;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * What a manager can do with a till sale the server could not post.
 *
 *   retry()    try again as it stands, after the cause was fixed elsewhere (a
 *              GRN was received, a product was switched back on).
 *   resolve()  post it with the manager's fixes. The customer already left with
 *              the goods and a receipt, so the sale has to end up on the books as
 *              what happened at the till — the fixes adapt the SYSTEM to that,
 *              never the sale to the system: pick the lot it really came from,
 *              add the stock the books were missing, honour the total the
 *              customer paid, bank (or not) its cash.
 *   void()     cancel it, with a reason, when it should not exist (the goods came
 *              back, a duplicate, a test).
 *
 * Every path is audit-logged against the manager. A resolved sale is posted AS
 * THE CASHIER who rang it up, so the invoice, stock and cash movements say what
 * happened at the till; who fixed it lives on the queue row and the audit log.
 */
class QueuedSaleResolver
{
    public function __construct(
        private readonly QueuedSaleProcessor $processor,
        private readonly PosCheckoutService $checkout,
        private readonly QueuedSaleDiagnoser $diagnoser,
        private readonly CurrentContext $context,
    ) {}

    public function retry(QueuedSale $sale, User $manager): QueuedSale
    {
        $this->authorize($manager, 'resolve');
        $this->assertReviewable($sale);

        AuditLog::record('queued_sale.retried', $sale, [], $manager->id, "{$manager->name} retried till sale ".($sale->reference ?: $sale->uuid).'.');

        return $this->processor->requeue($sale);
    }

    /**
     * @param  array{
     *   lots?: array<int, int|string|null>,
     *   serials?: array<int, array<int, int|string>>,
     *   fix_stock?: bool,
     *   new_lot_expiry_dates?: array<int, string|null>,
     *   honour_receipt_total?: bool,
     *   skip_discount_permissions?: bool,
     *   drop_vouchers?: bool,
     *   drop_points?: bool,
     *   leave_balance_on_account?: bool,
     *   allow_over_credit_limit?: bool,
     *   note: string
     * }  $choices  lots/serials are keyed by the sale's line position
     *
     * @throws CheckoutRejected the sale still cannot be posted; nothing was changed
     */
    public function resolve(QueuedSale $sale, User $manager, array $choices): Invoice
    {
        $this->authorize($manager, 'resolve');

        return $this->post($sale, $manager, $choices);
    }

    /**
     * Posts the sale as the system itself, no manager asked: the same fixes
     * as resolve(), chosen by QueuedSaleAutoResolver for the causes that only
     * put the books out (stock, lots, a price that moved). Recorded on the
     * row and in the audit log as automatic, with no manager against it.
     *
     * @param  array<string, mixed>  $choices  as resolve(), plus `honour_gap_limit`
     *
     * @throws CheckoutRejected the sale still cannot be posted; nothing was changed
     */
    public function resolveAutomatically(QueuedSale $sale, array $choices): Invoice
    {
        return $this->post($sale, null, $choices);
    }

    /** @param  array<string, mixed>  $choices */
    private function post(QueuedSale $sale, ?User $manager, array $choices): Invoice
    {
        $this->assertReviewable($sale);

        $note = trim((string) ($choices['note'] ?? ''));
        if (mb_strlen($note) < 3) {
            throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'Say why the sale is being posted this way.');
        }

        $cashier = User::find($sale->user_id);
        if (! $cashier) {
            throw CheckoutRejected::because(CheckoutRejected::PERMISSION, 'The cashier who rang up this sale no longer exists, so it cannot be posted as them. Void it instead.');
        }

        $this->claim($sale);

        try {
            $invoice = DB::transaction(function () use ($sale, $manager, $cashier, $choices, $note): Invoice {
                // Everything below — the stock correction as much as the sale —
                // happens at the branch the sale was rung up at.
                $this->context->setBranch((int) $sale->branch_id);

                $diagnosis = $this->diagnoser->diagnose($sale);

                $lots = $this->chosenLots($choices['lots'] ?? [], $diagnosis);
                $adjustments = ! empty($choices['fix_stock'])
                    ? $this->fixStock($sale, $diagnosis, $lots, $choices['new_lot_expiry_dates'] ?? [])
                    : [];

                $session = $sale->pos_session_id
                    ? PosSession::withoutGlobalScope(BranchScope::class)->with('status')->find($sale->pos_session_id)
                    : null;

                $overrides = new ResolutionOverrides(
                    allowAnyLot: true,
                    lotByLine: $lots,
                    serialsByLine: $this->chosenSerials($choices['serials'] ?? []),
                    honourReceiptTotal: (bool) ($choices['honour_receipt_total'] ?? true),
                    skipDiscountPermissions: (bool) ($choices['skip_discount_permissions'] ?? false),
                    detachFromShift: $session === null || ! $session->isCashierOpen(),
                    dropVouchers: (bool) ($choices['drop_vouchers'] ?? false),
                    dropPoints: (bool) ($choices['drop_points'] ?? false),
                    leaveBalanceOnAccount: (bool) ($choices['leave_balance_on_account'] ?? false),
                    allowOverCreditLimit: (bool) ($choices['allow_over_credit_limit'] ?? false),
                    honourGapLimit: isset($choices['honour_gap_limit']) ? (float) $choices['honour_gap_limit'] : null,
                );

                $payload = $sale->payload;
                if (array_key_exists('employee_ids', $choices)) {
                    $payload['employee_ids'] = $choices['employee_ids'];
                }

                $invoice = $this->processor->actingAs($cashier, fn (): Invoice => $this->checkout->checkout(
                    $payload,
                    $this->processor->context($sale, $cashier, $session, $overrides),
                ));

                $sale->update([
                    'status' => QueuedSale::RESOLVED,
                    'invoice_id' => $invoice->id,
                    'resolved_by' => $manager?->id,
                    'resolved_at' => now(),
                    'error' => null,
                    'resolution' => [
                        'automatic' => $manager === null,
                        'note' => $note,
                        'employee_ids' => $payload['employee_ids'] ?? [],
                        'overrides' => $overrides->toArray(),
                        'stock_adjustments' => $adjustments,
                        'problems' => collect($diagnosis['lines'])->pluck('issues')->flatten(1)->pluck('code')
                            ->merge(collect($diagnosis['sale_issues'])->pluck('code'))->unique()->values()->all(),
                    ],
                ]);

                AuditLog::record(
                    $manager === null ? 'queued_sale.auto_resolved' : 'queued_sale.resolved',
                    $invoice,
                    ['queued_sale_id' => $sale->id, 'reference' => $sale->reference, 'note' => $note, 'stock_adjustments' => $adjustments, 'overrides' => $overrides->toArray()],
                    $manager?->id,
                    ($manager === null ? 'The system' : $manager->name).' posted till sale '.($sale->reference ?: $sale->uuid)." as {$invoice->invoice_number}"
                        .($manager === null ? ' automatically' : '').". Reason: {$note}",
                );

                return $invoice;
            });
        } catch (Throwable $e) {
            $this->release($sale, $e->getMessage());

            throw $e;
        }

        return $invoice;
    }

    public function void(QueuedSale $sale, User $manager, string $reason): QueuedSale
    {
        $this->authorize($manager, 'void');
        $this->assertReviewable($sale);

        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'Say why the sale is being cancelled.');
        }

        $sale->update([
            'status' => QueuedSale::VOIDED,
            'void_reason' => $reason,
            'resolved_by' => $manager->id,
            'resolved_at' => now(),
        ]);

        AuditLog::record(
            'queued_sale.voided',
            $sale,
            ['reference' => $sale->reference, 'reason' => $reason],
            $manager->id,
            "{$manager->name} cancelled till sale ".($sale->reference ?: $sale->uuid).". Reason: {$reason}",
        );

        return $sale;
    }

    /**
     * Lines whose stock the books were short of: adds exactly the missing
     * quantity to the lot the sale is posted from, as a proper, audited stock
     * adjustment. The goods physically left the shop, so the count was wrong —
     * this corrects the count; it never lets stock go negative.
     *
     * @param  array<string, mixed>  $diagnosis
     * @param  array<int, int>  $lots  line position => chosen lot
     * @param  array<int, string|null>  $newLotExpiryDates  line position => expiry date for a new lot
     * @return array<int, array<string, mixed>>
     */
    private function fixStock(QueuedSale $sale, array $diagnosis, array $lots, array $newLotExpiryDates = []): array
    {
        $reasonId = AdjustmentReason::where('code', AdjustmentReason::COUNT_ERROR)->value('id')
            ?? AdjustmentReason::where('is_active', true)->orderBy('sort_order')->value('id');

        if (! $reasonId) {
            throw CheckoutRejected::because(CheckoutRejected::OTHER, 'No stock adjustment reason is set up, so the missing stock cannot be added.');
        }

        $done = [];

        foreach ($diagnosis['lines'] as $index => $line) {
            if ($line['shortfall'] <= 0.0001 || $line['kind'] !== 'product') {
                continue;
            }

            $correctionNote = 'Offline sale sync correction — '.($sale->reference ?: $sale->uuid);

            // No active lot here, and the manager gave an expiry date for a new
            // one: the missing quantity goes into that lot.
            if (filled($newLotExpiryDates[$index] ?? null) && $this->activeLot($line, $lots[$index] ?? null, (int) $sale->branch_id) === null) {
                $product = Product::query()->findOrFail((int) $line['product_id']);

                if (NewLotAdjustment::allowedFor($product) && (float) ($line['quoted_price'] ?? 0) > 0) {
                    $adjustment = app(NewLotAdjustment::class)->add($product, (int) $sale->branch_id, [
                        'quantity' => $line['shortfall'],
                        'sale_price' => $line['quoted_price'],
                        'expiry_date' => $newLotExpiryDates[$index],
                        'adjustment_reason_id' => $reasonId,
                        'note' => $correctionNote,
                    ]);

                    $done[] = [
                        'line' => $index,
                        'product_id' => $line['product_id'],
                        'lot_id' => $adjustment->stock_batch_id,
                        'added' => round((float) $line['shortfall'], 4),
                        'adjustment_id' => $adjustment->id,
                    ];

                    continue;
                }
            }

            $lot = $this->lotToTopUp($line, $lots[$index] ?? null, (int) $sale->branch_id);
            $newStock = round((float) $lot->available_quantity + (float) $line['shortfall'], 4);

            $adjustment = StockAdjustmentResource::apply([
                'branch_id' => (int) $sale->branch_id,
                'product_id' => (int) $line['product_id'],
                'stock_batch_id' => $lot->id,
                'new_stock' => $newStock,
                'adjustment_reason_id' => $reasonId,
                'note' => $correctionNote,
            ]);

            $done[] = [
                'line' => $index,
                'product_id' => $line['product_id'],
                'lot_id' => $lot->id,
                'added' => round((float) $line['shortfall'], 4),
                'adjustment_id' => $adjustment->id,
            ];
        }

        return $done;
    }

    /**
     * The lot a shortfall is added to: the one the manager picked, else the one
     * the sale was rung up from, else the product's newest active lot here.
     *
     * A product never received at this branch has no lot at all, and the goods
     * left the shop just the same (a catalogue loaded with stock at one branch
     * only, a till at another). Its lot is opened here, empty, priced from the
     * item master or, with no price on file, at what the customer paid, and the
     * shortfall is then added to it like to any other. A product whose lots are
     * all switched off or expired is a different matter: a parked lot is not
     * ours to revive, and a second one beside it is not ours to open.
     *
     * @param  array<string, mixed>  $line
     */
    private function lotToTopUp(array $line, ?int $picked, int $branchId): StockBatch
    {
        if ($lot = $this->activeLot($line, $picked, $branchId)) {
            return $lot;
        }

        $opened = app(NegativeStockLots::class)->lotFor(
            (int) $line['product_id'],
            $branchId,
            open: true,
            fallbackPrice: (float) ($line['quoted_price'] ?? 0) > 0 ? (float) $line['quoted_price'] : null,
        );

        if ($opened?->exists && $opened->isActive()) {
            return $opened;
        }

        throw CheckoutRejected::because(
            CheckoutRejected::STOCK,
            $opened?->exists
                ? "{$line['name']} only has lots that are switched off or expired at this branch, so there is no lot to add the missing stock to. Receive it on a GRN, or switch a lot back on, first."
                : "{$line['name']} has no active lot at this branch to add the missing stock to, and no selling price to open one at. Receive it on a GRN first.",
        );
    }

    /**
     * The active lot a shortfall can go on: the manager's pick, else the lot it
     * was rung up from, else the newest here. Null when there is none.
     *
     * @param  array<string, mixed>  $line
     */
    private function activeLot(array $line, ?int $picked, int $branchId): ?StockBatch
    {
        $lots = fn () => StockBatch::withoutGlobalScope(BranchScope::class)->active()
            ->where('branch_id', $branchId)->where('product_id', $line['product_id']);

        foreach (array_filter([$picked, $line['chosen_lot_id'] ?? null]) as $id) {
            if ($lot = $lots()->find($id)) {
                return $lot;
            }
        }

        return $lots()->latest('id')->first();
    }

    /**
     * The manager's per-line lot picks, limited to lines they actually changed
     * a lot on.
     *
     * @param  array<int, int|string|null>  $picked
     * @param  array<string, mixed>  $diagnosis
     * @return array<int, int>
     */
    private function chosenLots(array $picked, array $diagnosis): array
    {
        $lots = [];

        foreach ($picked as $index => $lotId) {
            if (filled($lotId) && isset($diagnosis['lines'][$index]) && $diagnosis['lines'][$index]['kind'] === 'product') {
                $lots[(int) $index] = (int) $lotId;
            }
        }

        return $lots;
    }

    /**
     * @param  array<int, array<int, int|string>>  $picked
     * @return array<int, array<int, int>>
     */
    private function chosenSerials(array $picked): array
    {
        $serials = [];

        foreach ($picked as $index => $ids) {
            if (is_array($ids) && $ids !== []) {
                $serials[(int) $index] = array_values(array_map('intval', $ids));
            }
        }

        return $serials;
    }

    private function authorize(User $manager, string $action): void
    {
        if (! $manager->hasPermissionTo("pos_sync_issues.{$action}")) {
            throw CheckoutRejected::because(CheckoutRejected::PERMISSION, 'You do not have permission to do that.');
        }
    }

    private function assertReviewable(QueuedSale $sale): void
    {
        if ($sale->status !== QueuedSale::NEEDS_REVIEW) {
            throw new RuntimeException('This sale is not waiting for review (it is '.str_replace('_', ' ', $sale->status).').');
        }
    }

    /**
     * Takes the sale for this manager, so two managers cannot resolve it at
     * once. The uuid already makes a double post impossible; this makes the
     * second manager's attempt a clear message instead of a confusing one.
     */
    private function claim(QueuedSale $sale): void
    {
        $taken = QueuedSale::withoutGlobalScope(BranchScope::class)
            ->whereKey($sale->id)
            ->where('status', QueuedSale::NEEDS_REVIEW)
            ->update(['status' => QueuedSale::PROCESSING]);

        if ($taken !== 1) {
            throw new RuntimeException('Someone else is already resolving this sale.');
        }
    }

    /** Puts the sale back in the queue after a failed attempt, showing what blocked it this time. */
    private function release(QueuedSale $sale, string $message): void
    {
        QueuedSale::withoutGlobalScope(BranchScope::class)
            ->whereKey($sale->id)
            ->where('status', QueuedSale::PROCESSING)
            ->update(['status' => QueuedSale::NEEDS_REVIEW, 'error' => $message]);
    }
}
