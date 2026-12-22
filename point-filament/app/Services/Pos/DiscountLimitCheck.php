<?php

namespace App\Services\Pos;

use App\Exceptions\CheckoutRejected;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Promotions\DiscountAuthorization;
use App\Models\Promotions\DiscountAuthorizationUse;
use App\Models\Sales\Invoice;
use App\Models\Scopes\BranchScope;
use App\Models\Scopes\NullableBranchScope;
use App\Models\Settings\ApprovalPassword;
use App\Models\User;
use App\Services\ApprovalPasswords;
use App\Services\AuditLog;
use App\Services\DiscountAuthorizationService;
use App\Services\DiscountLimits;
use App\Support\Pricing\PriceLevels;
use RuntimeException;

/**
 * Holds ONE till sale to the price levels of the goods on it.
 *
 *   down to the Cashier Discount Limit   the cashier's own to give
 *   down to the Minimum Selling Price    needs a discount authorization code,
 *                                        or an approval password that covers it
 *                                        (ApprovalPasswords::POS_DISCOUNT)
 *   below the Minimum Selling Price      refused, code or no code
 *
 * Only what a cashier chooses is held: a line discount, an edited unit price,
 * a discount on the bill. Deals, "Spend & Save" rules, bundle prices, vouchers
 * and points are set up elsewhere by whoever may set them up, so they never
 * need a code by themselves — but a manual discount on top of one starts from
 * the price it already left.
 *
 * A bill discount has no item of its own, so it is judged on the bill: the part
 * of it that falls on the governed goods (by value) must fit in the room those
 * goods still have between them. Goods with no levels, unlisted items and
 * bundles take their own share and no more.
 */
final class DiscountLimitCheck
{
    /** A percentage of an odd price rarely lands on the cent. */
    private const TOLERANCE = 0.01;

    /** @var array<int, PriceLevels> lot id => levels before this sale changes any price */
    private array $levels = [];

    private ?DiscountAuthorization $authorization = null;

    private bool $carriedOver = false;

    /** Whose approval password allowed the sale below its limits, instead of a code. */
    private ?ApprovalPassword $approver = null;

    private float $belowLimitTotal = 0.0;

    /** @var array<int, array<string, mixed>> */
    private array $approved = [];

    public function __construct(
        private readonly DiscountLimits $limits,
        private readonly DiscountAuthorizationService $codes,
        private readonly User $cashier,
        private readonly int $branchId,
        private readonly ?string $code = null,
        private readonly ?int $amendedFromInvoiceId = null,
    ) {}

    /**
     * Reads the price levels of the goods on the sale. Must run before a price
     * edit on the same sale is saved to its lot, or a lowered price would lower
     * the levels it is judged by.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function snapshot(array $lines): void
    {
        $productIds = [];
        $lotIds = [];

        foreach ($lines as $line) {
            if ($this->isGoods($line)) {
                $productIds[(int) $line['product_id']] = true;

                if (! empty($line['batch_id'])) {
                    $lotIds[(int) $line['batch_id']] = true;
                }
            }
        }

        if ($productIds === []) {
            return;
        }

        $lots = StockBatch::query()
            ->withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $this->branchId)
            ->whereIn('product_id', array_keys($productIds))
            ->where(fn ($query) => $query->whereIn('id', array_keys($lotIds))->orWhere(fn ($active) => $active->active()))
            ->get();

        $this->levels += $this->limits->forLots($lots);
    }

    /**
     * What a cart would need, without deciding anything: the discounts on it
     * that take a code, and those no code can allow.
     *
     * @param  array<int, array<string, mixed>>  $lines  priced from their lots
     * @param  array<int, array{line_total: float, gross_total: float, discount_amount: float, deal_discount_amount: float, vat_amount: float}>  $totals  by the same keys
     * @return array{approval: array<int, array<string, mixed>>, refused: array<int, array<string, mixed>>}
     */
    public function evaluate(array $lines, array $totals, float $billDiscount): array
    {
        $approval = [];
        $refused = [];
        $billNet = $governedNet = $limitRoom = $floorRoom = 0.0;

        foreach ($lines as $key => $line) {
            $net = (float) $totals[$key]['line_total'];
            $billNet += $net;

            $levels = $this->levelsFor($line);

            if ($levels === null || ! $levels->governed()) {
                continue;
            }

            // A quotation's agreed price was approved when the quotation was
            // confirmed (InvoiceService::createForQuotation()); only a discount
            // the cashier adds on top of it is theirs to answer for.
            if (array_key_exists('_quoted_unit_price', $line) && (float) $totals[$key]['discount_amount'] <= 0.0001) {
                continue;
            }

            $quantity = (float) $line['quantity'];
            $limit = round($levels->limit * $quantity, 2);
            $floor = round(($levels->minimum ?? 0.0) * $quantity, 2);

            $governedNet += $net;
            $limitRoom += max(0.0, $net - $limit);
            $floorRoom += max(0.0, $net - $floor);

            $reduced = (float) $totals[$key]['discount_amount'] > 0.0001
                || (float) $line['unit_price'] < (float) $levels->selling - 0.005;

            if (! $reduced || $net + self::TOLERANCE >= $limit) {
                continue;
            }

            $entry = [
                'product_id' => (int) $line['product_id'],
                'product' => (string) ($line['product_name'] ?? 'Item'),
                'quantity' => $quantity,
                'selling' => $levels->selling,
                'limit' => $levels->limit,
                'minimum' => $levels->minimum,
                'charged' => $quantity > 0 ? round($net / $quantity, 2) : 0.0,
                'below' => round($limit - $net, 2),
            ];

            $net + self::TOLERANCE < $floor ? $refused[] = $entry : $approval[] = $entry;
        }

        if ($billDiscount > 0.0001 && $governedNet > 0 && $billNet > 0) {
            $share = round($billDiscount * min(1.0, $governedNet / $billNet), 2);
            $entry = fn (float $room): array => [
                'product_id' => null,
                'bill_discount' => round($billDiscount, 2),
                'most' => floor($room * $billNet / $governedNet * 100) / 100,
                'below' => round(max(0.0, $share - $limitRoom), 2),
            ];

            if ($share > $floorRoom + self::TOLERANCE) {
                $refused[] = $entry($floorRoom);
            } elseif ($share > $limitRoom + self::TOLERANCE) {
                $approval[] = $entry($limitRoom);
            }
        }

        return compact('approval', 'refused');
    }

    /**
     * Lets the sale go on, or refuses it. A code that turns out to be needed is
     * checked here with its row locked, so two tills cannot spend it at once.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, array{line_total: float, gross_total: float, discount_amount: float, deal_discount_amount: float, vat_amount: float}>  $totals
     *
     * @throws CheckoutRejected
     */
    public function assertAllowed(array $lines, array $totals, float $billDiscount): void
    {
        ['approval' => $approval, 'refused' => $refused] = $this->evaluate($lines, $totals, $billDiscount);

        if ($refused !== []) {
            // How low the goods may go gives away what they cost, so it is told
            // only to someone who was given a code to go there.
            $mayKnow = filled($this->code)
                && ($this->authorizationFor([...$approval, ...$refused])?->exists || $this->approver !== null);

            throw new CheckoutRejected(
                array_map(fn (array $entry): string => $this->refusal($entry, $mayKnow), $refused),
                CheckoutRejected::DISCOUNT_LIMIT,
                ['needs_code' => false],
            );
        }

        if ($approval === []) {
            return;
        }

        $this->authorization = $this->authorizationFor($approval);
        $this->approved = $approval;
        $this->belowLimitTotal = array_sum(array_column($approval, 'below'));
    }

    /** Records the code that allowed the sale against its invoice. Nothing to do when none was needed. */
    public function spend(Invoice $invoice): void
    {
        if ($this->authorization === null && $this->approver === null) {
            return;
        }

        // Named as the catalogue names them, not as the terminal sent them.
        $names = Product::withTrashed()
            ->whereKey(array_filter(array_column($this->approved, 'product_id')))
            ->pluck('name', 'id');

        // Plain facts for a person to read: never ids, which mean nothing once
        // the workspace's data is moved to another installation.
        $details = array_map(
            fn (array $entry): array => array_diff_key(
                $entry['product_id'] === null ? $entry : ['product' => $names[$entry['product_id']] ?? $entry['product']] + $entry,
                ['product_id' => true, 'below' => true, 'most' => true],
            ),
            $this->approved,
        );

        if ($this->approver !== null) {
            // Nothing to spend: a password is not used up. The audit log is the
            // record of who approved what.
            $passwords = app(ApprovalPasswords::class);
            $passwords->markUsed($this->approver);

            AuditLog::record('approval_password.used', $invoice, $passwords->auditContext($this->approver) + [
                'purpose' => ApprovalPasswords::purposeLabel(ApprovalPasswords::POS_DISCOUNT),
                'invoice' => $invoice->invoice_number,
                'below_limit_total' => round($this->belowLimitTotal, 2),
                'details' => $details,
            ], $this->cashier->id);

            return;
        }

        $this->codes->spend($this->authorization, $invoice, $this->cashier, $this->belowLimitTotal, $details, $this->carriedOver);
    }

    public function authorization(): ?DiscountAuthorization
    {
        return $this->authorization;
    }

    /** Whose approval password, rather than a code, allowed the sale below its limits. */
    public function approver(): ?ApprovalPassword
    {
        return $this->approver;
    }

    /**
     * The code that allows going below the limits; null when an approval
     * password was entered instead.
     *
     * @param  array<int, array<string, mixed>>  $approval
     */
    private function authorizationFor(array $approval): ?DiscountAuthorization
    {
        if (blank($this->code)) {
            $carried = $this->carriedAuthorization($approval);

            if ($carried !== null) {
                $this->carriedOver = true;

                return $carried;
            }

            throw new CheckoutRejected(
                array_map(fn (array $entry): string => $this->request($entry), $approval),
                CheckoutRejected::DISCOUNT_LIMIT,
                ['needs_code' => true],
            );
        }

        try {
            $this->approver = $this->codes->approverFor($this->code, $this->cashier);

            if ($this->approver !== null) {
                return null;
            }

            $authorization = $this->codes->verify($this->code, $this->cashier, $this->branchId, lock: true);
        } catch (RuntimeException $e) {
            throw CheckoutRejected::because(CheckoutRejected::DISCOUNT_LIMIT, $e->getMessage(), ['needs_code' => true]);
        }

        if ($authorization->product_id !== null
            && collect($approval)->contains(fn (array $entry): bool => $entry['product_id'] !== (int) $authorization->product_id)) {
            throw CheckoutRejected::because(
                CheckoutRejected::DISCOUNT_LIMIT,
                'That discount authorization code only covers “'.($authorization->product?->name ?? 'one product').'”.',
                ['needs_code' => true],
            );
        }

        return $authorization;
    }

    /**
     * The code that allowed the sale this one replaces (Exchange / Fix), unless
     * this one goes further below the limits than that one was allowed to.
     *
     * @param  array<int, array<string, mixed>>  $approval
     */
    private function carriedAuthorization(array $approval): ?DiscountAuthorization
    {
        if ($this->amendedFromInvoiceId === null) {
            return null;
        }

        $use = DiscountAuthorizationUse::query()
            ->where('invoice_id', $this->amendedFromInvoiceId)
            ->latest('id')
            ->first();

        if ($use === null
            || array_sum(array_column($approval, 'below')) > (float) $use->below_limit_total + self::TOLERANCE * count($approval)) {
            return null;
        }

        return $use->authorization()->withoutGlobalScope(NullableBranchScope::class)->first();
    }

    /** @param  array<string, mixed>  $line */
    private function levelsFor(array $line): ?PriceLevels
    {
        if (! $this->isGoods($line)) {
            return null;
        }

        if (empty($line['batch_id'])) {
            // Quoting a product never received here: it is held to the lot
            // its sale would open (NegativeStockLots), which has no id yet.
            $unopened = $line['_unopened_lot'] ?? null;

            return $unopened instanceof StockBatch
                ? (array_values($this->limits->forLots([$unopened]))[0] ?? null)
                : null;
        }

        $lotId = (int) $line['batch_id'];

        if (! isset($this->levels[$lotId])) {
            $lot = StockBatch::query()->withoutGlobalScope(BranchScope::class)->find($lotId);

            if ($lot === null) {
                return null;
            }

            $this->levels[$lotId] = $this->limits->forLot($lot);
        }

        return $this->levels[$lotId];
    }

    /**
     * A product sold from stock — not a bundle (which has its own price), a
     * bundle's component, or an unlisted item.
     *
     * @param  array<string, mixed>  $line
     */
    private function isGoods(array $line): bool
    {
        return ! empty($line['product_id']) && empty($line['product_bundle_id']) && empty($line['_bundle_id']);
    }

    /** @param  array<string, mixed>  $entry */
    private function request(array $entry): string
    {
        return $entry['product_id'] === null
            ? 'The bill discount of '.$this->money($entry['bill_discount']).' is more than a cashier may give on these items ('.$this->money($entry['most']).'). Enter an approval password or an authorization code.'
            : '“'.$entry['product'].'” at '.$this->money($entry['charged']).' is below the cashier discount limit of '.$this->money($entry['limit']).'. Enter an approval password or an authorization code.';
    }

    /** @param  array<string, mixed>  $entry */
    private function refusal(array $entry, bool $mayKnow): string
    {
        if (! $mayKnow) {
            return $entry['product_id'] === null
                ? 'The bill discount of '.$this->money($entry['bill_discount']).' takes these items below their minimum selling price, which no code can allow.'
                : '“'.$entry['product'].'” at '.$this->money($entry['charged']).' is below its minimum selling price, which no code can allow.';
        }

        return $entry['product_id'] === null
            ? 'The bill discount of '.$this->money($entry['bill_discount']).' takes these items below their minimum selling price. The most that can be given on this bill is '.$this->money($entry['most']).'.'
            : '“'.$entry['product'].'” cannot be sold at '.$this->money($entry['charged']).': its minimum selling price is '.$this->money($entry['minimum']).'.';
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2);
    }
}
