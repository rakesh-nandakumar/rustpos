<?php

namespace App\Services\Pos;

use App\Exceptions\CheckoutRejected;
use App\Models\BranchStock;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductBundle;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\PaymentMethod;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\Returns\CreditNote;
use App\Models\Sales\PosSession;
use App\Models\Sales\QueuedSale;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\BatchService;
use App\Services\LoyaltyService;
use App\Services\PosSettings;
use App\Services\VoucherService;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Looks at a parked sale against the shop as it is NOW and says, line by line,
 * what stops it being posted and what a manager could change.
 *
 * Read-only and structural: it asks the database about lots, stock, serials,
 * the shift and the cashier's permissions, rather than parsing the error the
 * sale was refused with. The resolver screen is built from this, so the fixes
 * it offers are always the ones that apply to this sale and no others.
 *
 * Issue codes (per line unless noted):
 *   product_inactive  the product is gone or switched off
 *   lot_gone          the lot on the sale no longer exists or is not sellable
 *   lot_short         the lot on the sale has less than the sale needs
 *   not_front_lot     the lot is not the next one to sell (cashier lacked the override)
 *   stock_short       the branch does not hold enough to cover the line
 *   serial_gone       a serial on the sale is no longer available
 *   price_changed     the lot's price is not the price the customer was quoted
 *   bundle_inactive   the bundle is gone or switched off
 * sale-level:
 *   session_closed / session_missing / cashier_inactive / permission / payment_method
 *   voucher_invalid / points_short / credit_short / credit_limit (see tenderIssues())
 */
class QueuedSaleDiagnoser
{
    public function __construct(private readonly BatchService $batches) {}

    /**
     * @return array{
     *   cashier: array<string, mixed>,
     *   session: array<string, mixed>,
     *   lines: array<int, array<string, mixed>>,
     *   sale_issues: array<int, array{code: string, message: string}>,
     *   blocking: bool,
     *   shortfalls: array<int, float>
     * }
     */
    public function diagnose(QueuedSale $sale): array
    {
        $branchId = (int) $sale->branch_id;
        $payload = $sale->payload ?? [];
        $cashier = User::find($sale->user_id);

        $lines = [];
        foreach (array_values($payload['items'] ?? []) as $index => $item) {
            $lines[$index] = $this->line($index, $item, $branchId);
        }

        $saleIssues = $this->saleIssues($sale, $cashier, $payload);

        $shortfalls = [];
        foreach ($lines as $index => $line) {
            if ($line['shortfall'] > 0.0001) {
                $shortfalls[$index] = $line['shortfall'];
            }
        }

        $blocking = $saleIssues !== [] || collect($lines)->contains(fn (array $l): bool => $l['issues'] !== []);

        return [
            'cashier' => [
                'id' => $cashier?->id,
                'name' => $cashier?->name,
                'active' => (bool) $cashier?->isActive(),
            ],
            'session' => $this->session($sale),
            'lines' => $lines,
            'sale_issues' => $saleIssues,
            'blocking' => $blocking,
            'shortfalls' => $shortfalls,
        ];
    }

    /** @return array<string, mixed> */
    private function session(QueuedSale $sale): array
    {
        $session = $sale->pos_session_id
            ? PosSession::withoutGlobalScope(BranchScope::class)->with('status', 'till')->find($sale->pos_session_id)
            : null;

        return [
            'id' => $session?->id,
            'till' => $session?->till?->name,
            'state' => $session === null ? 'missing' : ($session->isCashierOpen() ? 'open' : 'closed'),
            'closed_at' => $session?->closed_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function line(int $index, array $item, int $branchId): array
    {
        $quantity = (float) ($item['quantity'] ?? 0);
        $quoted = (float) ($item['price'] ?? 0);

        $line = [
            'index' => $index,
            'kind' => ! empty($item['bundle_id']) ? 'bundle' : (! empty($item['is_unlisted']) ? 'unlisted' : 'product'),
            'name' => (string) ($item['name'] ?? 'Item'),
            'product_id' => $item['product_id'] ?? null,
            'quantity' => $quantity,
            'quoted_price' => $quoted,
            'batch_tracked' => false,
            'chosen_lot_id' => isset($item['batch_id']) ? (int) $item['batch_id'] : null,
            'front_lot_id' => null,
            'lots' => [],
            'stock' => null,
            'shortfall' => 0.0,
            'lot_price' => null,
            'price_delta' => null,
            'serial_ids' => array_values(array_map('intval', $item['serial_ids'] ?? [])),
            'serials' => [],
            'issues' => [],
        ];

        if ($line['kind'] === 'unlisted') {
            return $line;
        }

        if ($line['kind'] === 'bundle') {
            return $this->bundleLine($line, (int) $item['bundle_id'], $quantity, $branchId);
        }

        $product = Product::withTrashed()->find((int) $item['product_id']);

        if (! $product || $product->trashed() || ! $product->is_active) {
            $line['issues'][] = ['code' => 'product_inactive', 'message' => "{$line['name']} is no longer sold."];

            return $line;
        }

        $line['batch_tracked'] = (bool) $product->is_batch_tracked;

        $lots = $this->batches->sellableFor($product->id, $branchId, (bool) $product->is_expiry_tracked);
        $line['front_lot_id'] = $lots->first()?->id;
        $line['lots'] = $lots->map(fn (StockBatch $lot): array => [
            'id' => $lot->id,
            'label' => $lot->internal_batch_number
                .($lot->grn?->supplier?->name ? ' · '.$lot->grn->supplier->name : '')
                .($lot->expiry_date ? ' · exp '.$lot->expiry_date->toDateString() : ''),
            'number' => $lot->internal_batch_number,
            'available' => (float) $lot->available_quantity,
            'price' => (float) $lot->sale_price,
        ])->values()->all();

        $branchStock = BranchStock::quantityFor($branchId, $product->id);
        $line['stock'] = $branchStock;

        $chosen = $line['chosen_lot_id']
            ? StockBatch::withoutGlobalScope(BranchScope::class)->with('status')->find($line['chosen_lot_id'])
            : null;

        if ($line['batch_tracked']) {
            $this->batchTrackedChecks($line, $chosen, $lots, $quantity);
        } else {
            // One pool: the server draws from whichever physical lots make it
            // up, so what matters is what the branch holds in total.
            $line['shortfall'] = max(0.0, $quantity - $lots->sum(fn (StockBatch $l): float => (float) $l->available_quantity));
            $unified = $lots->sortByDesc(fn (StockBatch $l) => $l->created_at?->getTimestamp() ?? 0)->first();
            $line['lot_price'] = $unified ? (float) $unified->sale_price : null;

            if ($line['shortfall'] > 0.0001) {
                $line['issues'][] = [
                    'code' => 'stock_short',
                    'message' => "{$line['name']}: {$this->qty($quantity)} sold but only {$this->qty($branchStock)} on hand.",
                ];
            }
        }

        if ($line['lot_price'] !== null) {
            $line['price_delta'] = round($line['lot_price'] - $quoted, 2);

            if (abs($line['price_delta']) > 0.005) {
                $line['issues'][] = [
                    'code' => 'price_changed',
                    'message' => "{$line['name']}: priced {$this->qty($quoted)} at the till, the lot now says {$this->qty($line['lot_price'])}.",
                ];
            }
        }

        $this->serialChecks($line, $branchId);

        return $line;
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  Collection<int, StockBatch>  $lots
     */
    private function batchTrackedChecks(array &$line, ?StockBatch $chosen, $lots, float $quantity): void
    {
        $sellableIds = $lots->pluck('id')->all();

        if ($chosen === null || ! in_array($chosen->id, $sellableIds, true)) {
            $line['issues'][] = [
                'code' => 'lot_gone',
                'message' => "{$line['name']}: the lot it was sold from is no longer available.",
            ];
            $line['shortfall'] = max(0.0, $quantity - $lots->sum(fn (StockBatch $l): float => (float) $l->available_quantity));

            return;
        }

        $line['lot_price'] = (float) $chosen->sale_price;
        $available = (float) $chosen->available_quantity;

        if ($available + 0.0001 < $quantity) {
            $line['shortfall'] = $quantity - $available;
            $line['issues'][] = [
                'code' => 'lot_short',
                'message' => "{$line['name']}: {$this->qty($quantity)} sold from lot {$chosen->internal_batch_number}, which holds {$this->qty($available)}.",
            ];
        }

        // Only a workspace that insists on the next lot to sell refuses a sale
        // for sitting on another one (Master Control -> POS, "Cashiers may pick
        // any lot"); where picking freely is allowed it is not a problem.
        if (! app(PosSettings::class)->freeLotSelection()
            && $line['front_lot_id'] !== null
            && (int) $line['front_lot_id'] !== $chosen->id) {
            $line['issues'][] = [
                'code' => 'not_front_lot',
                'message' => "{$line['name']}: lot {$chosen->internal_batch_number} is not the next lot to sell.",
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function serialChecks(array &$line, int $branchId): void
    {
        if ($line['serial_ids'] === []) {
            return;
        }

        $available = ProductSerial::query()
            ->available()
            ->inBranch($branchId)
            ->whereIn('id', $line['serial_ids'])
            ->pluck('id')
            ->all();

        foreach (ProductSerial::whereIn('id', $line['serial_ids'])->get(['id', 'serial_number']) as $serial) {
            $ok = in_array($serial->id, $available, true);
            $line['serials'][] = ['id' => $serial->id, 'number' => $serial->serial_number, 'available' => $ok];

            if (! $ok) {
                $line['issues'][] = [
                    'code' => 'serial_gone',
                    'message' => "{$line['name']}: serial {$serial->serial_number} is no longer available.",
                ];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function bundleLine(array $line, int $bundleId, float $quantity, int $branchId): array
    {
        $bundle = ProductBundle::with('items.product:id,name')->find($bundleId);

        if (! $bundle || ! $bundle->is_active) {
            $line['issues'][] = ['code' => 'bundle_inactive', 'message' => "{$line['name']} is no longer sold."];

            return $line;
        }

        $line['lot_price'] = (float) $bundle->sale_price;
        $line['price_delta'] = round($line['lot_price'] - $line['quoted_price'], 2);

        if (abs($line['price_delta']) > 0.005) {
            $line['issues'][] = [
                'code' => 'price_changed',
                'message' => "{$line['name']}: priced {$this->qty($line['quoted_price'])} at the till, the bundle now costs {$this->qty($line['lot_price'])}.",
            ];
        }

        foreach ($bundle->items as $component) {
            $need = (float) $component->quantity * $quantity;
            $have = BranchStock::quantityFor($branchId, (int) $component->product_id);

            if ($have + 0.0001 < $need) {
                $line['shortfall'] = max($line['shortfall'], $need - $have);
                $line['issues'][] = [
                    'code' => 'stock_short',
                    'message' => "{$line['name']}: needs {$this->qty($need)} of {$component->product?->name}, only {$this->qty($have)} on hand.",
                ];
            }
        }

        return $line;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, array{code: string, message: string}>
     */
    private function saleIssues(QueuedSale $sale, ?User $cashier, array $payload): array
    {
        $issues = [];

        $session = $this->session($sale);
        if ($session['state'] === 'closed') {
            $issues[] = ['code' => 'session_closed', 'message' => 'The till shift was closed before this sale reached the server.'];
        } elseif ($session['state'] === 'missing') {
            $issues[] = ['code' => 'session_missing', 'message' => 'The till shift this sale belongs to could not be found.'];
        }

        if (! $cashier || ! $cashier->isActive()) {
            $issues[] = ['code' => 'cashier_inactive', 'message' => 'The cashier who rang this up can no longer sign in.'];
        } else {
            foreach (app(PosCheckoutService::class)->discountErrorsFor($payload, $cashier) as $message) {
                $issues[] = ['code' => 'permission', 'message' => $message];
            }
        }

        // The same approval as a discount the cashier had no permission for:
        // the customer has left with it either way.
        if ($sale->reason_code === CheckoutRejected::DISCOUNT_LIMIT) {
            $issues[] = ['code' => 'permission', 'message' => $sale->error ?: 'A discount on this sale is below what the cashier may give.'];
        }

        $active = PaymentMethod::where('is_active', true)->pluck('code')->all();
        foreach ($payload['payments'] ?? [] as $payment) {
            if (! in_array($payment['method'] ?? null, $active, true)) {
                $issues[] = ['code' => 'payment_method', 'message' => 'The payment method "'.($payment['method'] ?? '?').'" is switched off.'];
            }
        }

        return array_merge($issues, $this->tenderIssues($sale, $payload));
    }

    /**
     * The tenders the server has to vouch for — vouchers, loyalty points,
     * credit notes, the customer's credit — checked against what they hold
     * now. A sale is completed at the till straight away and re-checked here
     * a moment later; these are the clashes that can happen in between (the
     * same voucher used at another till, points spent elsewhere).
     *
     *   voucher_invalid  a voucher on the sale can no longer be used
     *   points_short     the customer no longer has the points redeemed
     *   credit_short     the credit notes no longer hold what the receipt used
     *   credit_limit     the balance left would break the customer's credit limit
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, array{code: string, message: string}>
     */
    private function tenderIssues(QueuedSale $sale, array $payload): array
    {
        $issues = [];
        $snapshot = $sale->snapshot ?? [];
        $customerId = ! empty($payload['customer_id']) ? (int) $payload['customer_id'] : null;

        $eligible = (float) $sale->expected_total
            + (float) ($snapshot['voucher_discount'] ?? 0)
            + (float) ($snapshot['loyalty_discount'] ?? 0);

        foreach (array_filter($payload['voucher_codes'] ?? []) as $code) {
            try {
                app(VoucherService::class)->validate((string) $code, $customerId, (int) $sale->branch_id, $eligible);
            } catch (RuntimeException $e) {
                $issues[] = ['code' => 'voucher_invalid', 'message' => $e->getMessage()];
            }
        }

        $points = (float) ($payload['redeem_points'] ?? 0);
        if ($points > 0 && $customerId) {
            $program = app(LoyaltyService::class)->activeProgram();
            $held = $program
                ? (float) CustomerLoyaltyBalance::where('customer_id', $customerId)->where('program_id', $program->id)->value('points_balance')
                : 0.0;

            if (! $program || $held + 0.001 < $points) {
                $issues[] = [
                    'code' => 'points_short',
                    'message' => $program
                        ? 'The sale redeemed '.$this->qty($points).' points, but the customer now has '.$this->qty($held).'.'
                        : 'The sale redeemed loyalty points, but there is no active loyalty programme now.',
                ];
            }
        }

        $creditUsed = (float) ($snapshot['credit_notes_amount'] ?? 0);
        $noteIds = array_map('intval', $payload['credit_note_ids'] ?? []);
        if ($creditUsed > 0.001 && $noteIds !== [] && $customerId) {
            $left = CreditNote::whereIn('id', $noteIds)->where('customer_id', $customerId)->spendable()->get()
                ->sum(fn (CreditNote $note): float => $note->remainingAmount());

            if ($left + 0.01 < $creditUsed) {
                $issues[] = [
                    'code' => 'credit_short',
                    'message' => 'The receipt paid '.number_format($creditUsed, 2).' from credit notes, but they now hold '.number_format($left, 2).'.',
                ];
            }
        }

        if ($sale->reason_code === CheckoutRejected::CREDIT && ! collect($issues)->contains('code', 'credit_short')) {
            $issues[] = ['code' => 'credit_short', 'message' => $sale->error ?: 'The customer\'s credit no longer covers what the receipt says was paid from it.'];
        }

        if ($sale->reason_code === CheckoutRejected::CREDIT_LIMIT) {
            $issues[] = ['code' => 'credit_limit', 'message' => $sale->error ?: 'The balance left would take the customer over their credit limit.'];
        }

        if ($sale->reason_code === CheckoutRejected::VOUCHER && ! collect($issues)->contains('code', 'voucher_invalid')) {
            $issues[] = ['code' => 'voucher_invalid', 'message' => $sale->error ?: 'A voucher on this sale could not be used.'];
        }

        if ($sale->reason_code === CheckoutRejected::LOYALTY && ! collect($issues)->contains('code', 'points_short')) {
            $issues[] = ['code' => 'points_short', 'message' => $sale->error ?: 'The loyalty points on this sale could not be redeemed.'];
        }

        return $issues;
    }

    private function qty(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
