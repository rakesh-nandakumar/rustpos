<?php

namespace App\Services;

use App\Exceptions\CheckoutRejected;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\StockReferenceException;
use App\Models\BranchStock;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductBundle;
use App\Models\Catalog\UnlistedItemCode;
use App\Models\Customers\CustomerCreditLedger;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Returns\CreditNote;
use App\Models\Returns\ReturnItem;
use App\Models\Sales\Invoice;
use App\Models\Sales\InvoiceItem;
use App\Models\Sales\SalesOrder;
use App\Models\Scopes\BranchScope;
use App\Models\Vouchers\VoucherRedemption;
use App\Services\Pos\DiscountLimitCheck;
use App\Support\Invoice\LegacyInvoiceTotals;
use App\Support\LineCategory;
use App\Support\SerialInput;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Create invoices for TILL or SALES channel. Hands off splits to PaymentService.
 */
class InvoiceService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly StockMovementService $stock,
        private readonly PaymentService $payments,
        private readonly CustomerCreditService $customerCredit,
        private readonly CustomerCreditLimitService $customerCreditLimit,
        private readonly UnitConversionService $units,
        private readonly BatchService $batches,
        private readonly SerialService $serials,
        private readonly BundleService $bundles,
        private readonly VoucherService $vouchers,
        private readonly LoyaltyService $loyalty,
        private readonly CashMovementService $cashMovements,
        private readonly VatSettings $vat,
        private readonly DealService $deals,
        private readonly CartDiscountService $cartDiscounts,
    ) {}

    /**
     * @param  array{
     *   channel:'till'|'sales', branch_id:int, customer_id?:int,
     *   delivery_address_id?:int, till_id?:int, pos_session_id?:int, amended_from_invoice_id?:int,
     *   sales_rep_id?:int, note?:string,
     *   subtotal?:float, vat_total?:float, total?:float,
     *   discount?:float, net_total?:float,
     *   uuid?:string, offline_reference?:string, offline_sold_at?:\DateTimeInterface,
     *   expected_net_total?:float, allow_lot_override?:bool, discount_check?:DiscountLimitCheck|null,
     * }  $header  `discount_check` holds a till sale's manual discounts to the price levels of
     *             its goods; `uuid` is the client-made sale id (becomes invoices.uuid);
     *             `expected_net_total` is the total the cashier quoted — the sale is
     *             refused (CheckoutRejected::PRICE_CHANGED) when the authoritative
     *             total differs; `allow_lot_override` waives the front-lot rule for
     *             a manager-approved sale
     * @param  array<int,array{
     *   product_id?:int, product_name:string, product_sku?:string, product_barcode?:string,
     *   quantity:float, unit_price:float, vat_rate?:float, vat_amount?:float, line_total?:float
     * }>  $lines
     * @param  array<int,array<string,mixed>>  $splits  optional payment splits
     */
    public function create(array $header, array $lines, array $splits = [], bool $confirmShortfall = false): Invoice
    {
        return $this->createInternal($header, $lines, $splits, $confirmShortfall);
    }

    /**
     * A till sale that completes a quotation (PosCheckoutService, after
     * QuotationService::forTill() has locked and checked the quotation).
     *
     * `$quotedPrices` maps a line's key to the unit price the quotation
     * agreed for it; those lines sell at that price instead of their lot's,
     * with no automatic deal. No cart-value rule applies to the sale, and it
     * may take stock negative whatever the workspace's own setting is: a
     * quotation is never refused for want of stock.
     *
     * @param  array<int|string, float>  $quotedPrices
     */
    public function createForQuotation(array $header, array $lines, array $quotedPrices, array $splits = [], bool $confirmShortfall = false): Invoice
    {
        return $this->createInternal($header, $lines, $splits, $confirmShortfall, $quotedPrices);
    }

    /**
     * @param  array<int|string, float>|null  $quotedPrices  null for every sale but a quotation's (see createForQuotation())
     */
    private function createInternal(array $header, array $lines, array $splits, bool $confirmShortfall, ?array $quotedPrices = null): Invoice
    {
        return DB::transaction(function () use ($header, $lines, $splits, $confirmShortfall, $quotedPrices) {
            $quoted = $quotedPrices !== null;
            // Only createForQuotation() marks a quoted line; nothing a caller
            // sends can.
            $lines = array_map(function (array $line): array {
                unset($line['_quoted_unit_price']);

                return $line;
            }, $lines);
            // Every product line is repriced from its selected lot here, before
            // totals or stock movements are computed anywhere else — the caller's
            // `unit_price` is a checkout-UI convenience, never the source of truth,
            // otherwise anyone with checkout access could submit a real product at
            // an arbitrary price. Bundle lines are already fully server-priced in
            // sellBundleLine(); a free-form line with no product/bundle id has no
            // lot to check against, so the caller's amount stands.
            // Batched variant avoids N+1 StockBatch lookups + N frontLotId checks.
            $allowNegativeStock = $quoted || app(PosSettings::class)->allowNegativeStock();
            $lines = $this->withAuthoritativePrices(
                $lines,
                (int) $header['branch_id'],
                ! empty($header['allow_lot_override']),
                $allowNegativeStock,
                openMissingLots: true,
            );
            $lines = $this->withQuotedPrices($lines, $quotedPrices ?? []);

            // Deals: the authoritative evaluation point for the item-level
            // promotional engine. Whatever the client payload claims, the line
            // discount attached here is the deal table's own — a product with a
            // live deal is sold at its discounted line price on every channel
            // (POS, sales-order conversion, manual invoice), and a client can no
            // more smuggle a deal discount onto a non-deal product than it can
            // smuggle a price. One batched lookup for all product lines.
            // A sale rung up earlier and posted now gets the deals of the
            // moment it was made: that is what the customer was charged.
            $lines = $this->withDeals($lines, $header['offline_sold_at'] ?? null);

            // subtotal is GROSS (pre-any-discount); line-level discounts (the
            // cashier's manual ones AND the automatic deal discounts) are folded
            // into $lineDiscountTotal and added to the invoice's overall
            // `discount` alongside the header/voucher/loyalty discounts, so
            // `subtotal` always reads as "what the items would cost with no
            // discounts at all" and `discount` is the single total of everything
            // taken off.
            $subtotal = 0;
            $lineDiscountTotal = 0;
            $vatTotal = 0;
            $lineTotals = [];
            foreach ($lines as $key => $l) {
                $resolved = $lineTotals[$key] = $this->resolveLineTotals($l);
                $subtotal += $resolved['gross_total'];
                $lineDiscountTotal += $resolved['discount_amount'] + $resolved['deal_discount_amount'];
                $vatTotal += $resolved['vat_amount'];
            }
            $netSubtotal = round($subtotal - $lineDiscountTotal, 2);

            // A till sale is held to the price levels of its goods here, on the
            // very figures about to be booked — refused before an invoice, a
            // stock movement or a payment exists.
            ($header['discount_check'] ?? null)?->assertAllowed($lines, $lineTotals, (float) ($header['discount'] ?? 0));

            // ── Vouchers: resolve + validate before totals are locked in ──────
            $voucherCodes = array_filter(array_unique($header['voucher_codes'] ?? []));
            $resolvedVouchers = [];
            $voucherDiscountTotal = 0.0;
            $eligibleAmount = $netSubtotal + $vatTotal;
            if ($voucherCodes) {
                foreach ($voucherCodes as $code) {
                    $voucher = $this->vouchers->validate($code, $header['customer_id'] ?? null, (int) $header['branch_id'], $eligibleAmount);
                    $resolvedVouchers[] = $voucher;
                }
                if (count($resolvedVouchers) > 1 && collect($resolvedVouchers)->contains(fn ($v) => ! $v->is_stackable)) {
                    throw new RuntimeException('Only one non-stackable voucher can be applied per invoice.');
                }
                foreach ($resolvedVouchers as $voucher) {
                    $voucherDiscountTotal += $this->vouchers->computeDiscount($voucher, $eligibleAmount - $voucherDiscountTotal);
                }
            }

            // ── Cart-value rule ("Spend & Save"): automatic and authoritative ─
            // Evaluated against the exact same eligible base vouchers use
            // (net subtotal + VAT) — the client previews it from the same
            // server lookup, so what the cashier sees is what gets charged.
            // Nor on a bill selling gift vouchers: they sell at their value.
            $cartRule = $quoted || ! empty($header['gift_voucher_sale']) ? null : $this->cartDiscounts->bestRule($eligibleAmount);
            $cartRuleDiscount = $cartRule ? $this->cartDiscounts->computeDiscount($cartRule, $eligibleAmount) : 0.0;

            // ── Loyalty points redemption: pure conversion, validated again on apply ─
            // Capped server-side so points can never convert into more discount
            // than the cart actually owes — an over-zealous client that claims
            // more points than the cart can absorb must not burn points for
            // nothing. If the cap pushes the conversion below the program's
            // minimum, the redemption is refused outright rather than half-applied.
            $redeemPoints = (float) ($header['redeem_points'] ?? 0);
            $loyaltyDiscount = 0.0;
            if ($redeemPoints > 0) {
                $program = $this->loyalty->activeProgram();
                if (! $program) {
                    throw new RuntimeException('No active loyalty program to redeem points against.');
                }
                $loyaltyDiscount = round($redeemPoints / (float) $program->redemption_rate, 2);
                $remainingOwed = max(0, $eligibleAmount - (float) ($header['discount'] ?? 0) - $voucherDiscountTotal - $cartRuleDiscount);
                if ($loyaltyDiscount > $remainingOwed + 0.001) {
                    $loyaltyDiscount = round($remainingOwed, 2);
                    $redeemPoints = round($loyaltyDiscount * (float) $program->redemption_rate, 2);
                }
                if ($redeemPoints < (float) $program->minimum_points_to_redeem) {
                    $redeemPoints = 0;
                    $loyaltyDiscount = 0.0;
                }
            }

            $discount = (float) ($header['discount'] ?? 0) + $voucherDiscountTotal + $cartRuleDiscount + $loyaltyDiscount + $lineDiscountTotal;
            $netTotal = max(0, $subtotal - $discount + $vatTotal);

            // Goods returned in an exchange pay for the replacement and no more:
            // PosCheckoutService settles what they are worth beyond it.
            foreach ($splits as $key => $split) {
                if (($split['method'] ?? null) === PaymentMethod::EXCHANGE) {
                    $splits[$key]['amount'] = min((float) $split['amount'], round($netTotal, 2));

                    if ($splits[$key]['amount'] < 0.01) {
                        unset($splits[$key]);
                    }
                }
            }

            // A sale rung up earlier (an instant till sale posted from the
            // terminal's outbox) carries the total the customer was quoted and
            // paid. If the authoritative figure is not that, the sale is
            // refused HERE — before an invoice, a stock movement or a payment
            // exists — rather than quietly booking a different amount than the
            // receipt in the customer's hand. A cent per line is allowed for
            // rounding; anything more is a real price change.
            if (isset($header['expected_net_total'])) {
                $expected = round((float) $header['expected_net_total'], 2);
                $tolerance = 0.01 * max(1, count($lines));

                if (abs(round($netTotal, 2) - $expected) > $tolerance + 0.0001) {
                    throw new CheckoutRejected(
                        ['The system total '.number_format($netTotal, 2).' differs from the '.number_format($expected, 2).' quoted at the till.'],
                        CheckoutRejected::PRICE_CHANGED,
                        [
                            'server_total' => round($netTotal, 2),
                            'expected_total' => $expected,
                            // What each line would have sold at, so the till can
                            // put its own prices right (Pos::completeCheckout()).
                            'lines' => array_map(fn (array $line): array => [
                                'price' => ! empty($line['product_bundle_id'])
                                    ? (float) ProductBundle::findOrFail($line['product_bundle_id'])->sale_price
                                    : (float) ($line['unit_price'] ?? 0),
                                'batch_id' => $line['batch_id'] ?? null,
                                'deal_id' => $line['deal_id'] ?? null,
                            ], $lines),
                        ],
                    );
                }

                // Inside that tolerance the two differ only by rounding. The
                // customer paid what they were quoted in full, so the last
                // tender is settled to the cent against the authoritative
                // total — otherwise a stray cent would be refused as an
                // "overpayment", or leave a balance due nobody owes.
                $gap = round($netTotal, 2) - round(array_sum(array_map(fn (array $s): float => (float) ($s['amount'] ?? 0), $splits)), 2);

                // The cent goes on the last real tender, never on a credit-note
                // draw (that would spend a cent more or less of the note).
                $last = null;
                foreach ($splits as $key => $split) {
                    if (($split['method'] ?? null) !== PaymentMethod::CREDIT) {
                        $last = $key;
                    }
                }

                if ($last !== null && abs($gap) > 0.0001 && abs($gap) <= $tolerance + 0.0001) {
                    $adjusted = round((float) $splits[$last]['amount'] + $gap, 2);

                    if ($adjusted >= 0.01) {
                        $splits[$last]['amount'] = $adjusted;
                    } else {
                        unset($splits[$last]);
                    }
                }
            }

            // A sale fully covered by discount/credit has nothing left to pay.
            $initialPaymentStatus = $netTotal <= 0.001 ? Status::PAID : Status::UNPAID;

            $invoice = Invoice::create([
                // null lets the model mint one; a till sale rung up earlier
                // brings its own, which is what makes posting it twice safe.
                'uuid' => $header['uuid'] ?? null,
                'invoice_number' => $this->numbers->next('invoice'),
                'physical_reference' => $header['physical_reference'] ?? null,
                'offline_reference' => $header['offline_reference'] ?? null,
                'offline_sold_at' => $header['offline_sold_at'] ?? null,
                'branch_id' => $header['branch_id'],
                'customer_id' => $header['customer_id'] ?? null,
                'delivery_address_id' => $header['delivery_address_id'] ?? null,
                'till_id' => $header['till_id'] ?? null,
                'pos_session_id' => $header['pos_session_id'] ?? null,
                'amended_from_invoice_id' => $header['amended_from_invoice_id'] ?? null,
                'sales_rep_id' => $header['sales_rep_id'] ?? null,
                'channel' => $header['channel'],
                'order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::INVOICED),
                'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, $initialPaymentStatus),
                'subtotal' => $subtotal,
                'vat_total' => $vatTotal,
                'total' => $subtotal + $vatTotal,
                'discount' => $discount,
                'cart_discount_amount' => $cartRuleDiscount,
                'cart_discount_name' => $cartRule?->name,
                'net_total' => $netTotal,
                'invoice_payable' => $netTotal,
                'paid_amount' => 0,
                'balance' => $netTotal,
                'note' => $header['note'] ?? null,
                'is_ta_invoice' => (bool) ($header['is_ta_invoice'] ?? false),
            ]);

            // Till sales name their lot on every line (the terminal's lot picker),
            // so the lot is held to its own stock unless negative stock is enabled.
            $enforceLotStock = ($header['channel'] ?? null) === 'till';

            foreach ($lines as $line) {
                $this->sellLine($line, (int) $header['branch_id'], $invoice, $enforceLotStock, $allowNegativeStock);
            }

            $remainingVoucherDiscount = $voucherDiscountTotal;
            foreach ($resolvedVouchers as $voucher) {
                $eligibleAmount = $netSubtotal + $vatTotal;
                $amount = min($this->vouchers->computeDiscount($voucher, $eligibleAmount), $remainingVoucherDiscount);
                if ($amount > 0.001) {
                    $this->vouchers->apply($voucher, $invoice, round($amount, 2));
                    $remainingVoucherDiscount -= $amount;
                }
            }

            if ($redeemPoints > 0 && $invoice->customer_id) {
                $this->loyalty->redeem($invoice->customer, $redeemPoints, $invoice);
            }

            if ($splits) {
                $invoice->refresh();
                $this->payments->settleInvoice($invoice, $splits, $confirmShortfall);
                $invoice->refresh();

                // Only the cash portion of a (possibly split) payment enters the
                // till — never card/bank/cheque. settleInvoice() either applies
                // the splits exactly as given or throws, so the requested cash
                // amount here is exactly what was claimed.
                if ($invoice->pos_session_id) {
                    $cashAmount = array_sum(array_map(
                        fn ($split) => ($split['method'] ?? null) === 'cash' ? (float) ($split['amount'] ?? 0) : 0.0,
                        $splits,
                    ));
                    $this->cashMovements->recordSaleCash($invoice, $cashAmount);
                }
            }

            // Checked here, not before the invoice is created: the balance
            // above is the authoritative post-settlement figure (splits,
            // credit notes, vouchers and loyalty already applied), and a
            // violation throws inside this same DB::transaction, so it rolls
            // back the invoice and every stock movement it made, not just
            // refuses the payment.
            // A manager posting a till sale the customer already left with
            // may approve the limit being exceeded (QueuedSaleResolver).
            if (! ($header['allow_over_credit_limit'] ?? false)) {
                // A till sale is also held to Master Control's "Allow credit
                // sales" switch, and may never leave a walk-in owing.
                $this->customerCreditLimit->assertWithinLimit($invoice->customer, (float) $invoice->balance, atTill: $invoice->channel === 'till');
            }

            // Points are earned on goods, not on gift vouchers bought: those
            // earn when they are spent.
            if ($invoice->customer_id && empty($header['gift_voucher_sale'])) {
                $this->loyalty->earn($invoice->customer, $invoice->fresh());
            }

            app(InvoiceCostService::class)->captureNetSales($invoice);

            AuditLog::record('invoice.created', $invoice, [
                'reference' => $invoice->invoice_number,
                'channel' => $invoice->channel,
                'customer' => $invoice->customer?->business_name,
                'total' => (string) $netTotal,
            ]);

            return $invoice;
        });
    }

    /**
     * The lines as create() would price and discount them, with each one's
     * totals, without selling anything — what a discount is checked against
     * before the sale is rung up.
     *
     * A line whose unit price the cashier changed (`_pos_price_override`) keeps
     * the price they entered: the edit reaches its lot only with the sale.
     *
     * @param  array<int,array<string,mixed>>  $lines
     * @return array{lines: array<int,array<string,mixed>>, totals: array<int,array{line_total: float, gross_total: float, discount_amount: float, deal_discount_amount: float, vat_amount: float}>}
     */
    public function quoteLines(array $lines, int $branchId, bool $allowLotOverride = false, ?array $quotedPrices = null): array
    {
        $priced = $this->withAuthoritativePrices(
            $lines,
            $branchId,
            $allowLotOverride,
            $quotedPrices !== null || app(PosSettings::class)->allowNegativeStock(),
        );

        foreach ($priced as $key => $line) {
            if (! empty($line['_pos_price_override'])) {
                $priced[$key]['unit_price'] = round((float) $lines[$key]['unit_price'], 2);
            }
        }

        $priced = $this->withDeals($this->withQuotedPrices($priced, $quotedPrices ?? []));

        return ['lines' => $priced, 'totals' => array_map(fn (array $line): array => $this->resolveLineTotals($line), $priced)];
    }

    /**
     * Sets each quoted line to the price its quotation agreed, and marks it so
     * no deal is added on top and the till's discount limits treat that price
     * as approved (the quotation was confirmed by someone allowed to).
     *
     * @param  array<int|string,array<string,mixed>>  $lines
     * @param  array<int|string,float>  $quotedPrices
     * @return array<int|string,array<string,mixed>>
     */
    private function withQuotedPrices(array $lines, array $quotedPrices): array
    {
        foreach ($quotedPrices as $key => $price) {
            if (! isset($lines[$key]) || empty($lines[$key]['product_id'])) {
                continue;
            }
            $lines[$key]['unit_price'] = round((float) $price, 2);
            $lines[$key]['_quoted_unit_price'] = round((float) $price, 2);
        }

        return $lines;
    }

    /**
     * Attaches the live deal, if any, to every product line.
     *
     * @param  array<int,array<string,mixed>>  $lines
     * @return array<int,array<string,mixed>>
     */
    private function withDeals(array $lines, ?\DateTimeInterface $soldAt = null): array
    {
        $dealByProduct = $this->deals->activeDealsForProducts(array_column($lines, 'product_id'), $soldAt);

        return array_map(function (array $line) use ($dealByProduct): array {
            // A quoted price already is the negotiated one.
            if (empty($line['product_id']) || ! empty($line['product_bundle_id']) || ! empty($line['_bundle_id'])
                || array_key_exists('_quoted_unit_price', $line)) {
                // No deal on bundles (the bundle already has its own price)
                // or on free-form lines. Strip any client-supplied deal keys
                // so a crafted payload cannot invent one.
                unset($line['deal_id'], $line['deal_name'], $line['deal_discount_amount']);

                return $line;
            }

            $deal = $dealByProduct[(int) $line['product_id']] ?? null;
            if (! $deal) {
                unset($line['deal_id'], $line['deal_name'], $line['deal_discount_amount']);

                return $line;
            }

            // Clamped here, not just in resolveLineTotals(): the amount
            // persisted on each InvoiceItem must match the header — a deal
            // can only eat what the cashier's manual line discount leaves
            // of the gross, never push the line below zero.
            $lineGrossTotal = (float) $line['quantity'] * (float) $line['unit_price'];
            $manualDiscount = $this->computeLineDiscount(
                $lineGrossTotal,
                (float) $line['quantity'],
                $line['discount_type'] ?? null,
                (float) ($line['discount_value'] ?? 0),
            );
            $dealAmount = $this->deals->computeDiscount(
                $deal,
                $lineGrossTotal,
                (float) $line['quantity'],
            );

            $line['deal_id'] = $deal->id;
            $line['deal_name'] = $deal->name;
            $line['deal_discount_amount'] = round(min(max($dealAmount, 0), max(0, $lineGrossTotal - $manualDiscount)), 2);

            return $line;
        }, $lines);
    }

    /**
     * Batch-reprice all product lines from their lots in ONE round-trip per
     * concept (batches, sellable candidates, expiry flags) instead of per-line.
     * The single largest N+1 elimination for POS checkout: a 10-line cart
     * previously fired 20 StockBatch queries (lot + front check) plus 10 product
     * existence checks; now it fires 3 queries total regardless of cart size.
     *
     * @param  array<int,array<string,mixed>>  $lines
     * @return array<int,array<string,mixed>>
     */
    private function withAuthoritativePrices(
        array $lines,
        int $branchId,
        bool $allowLotOverride = false,
        bool $allowNegativeStock = false,
        bool $openMissingLots = false,
    ): array {
        $productIds = collect($lines)
            ->filter(fn (array $l) => ! empty($l['product_id']) && empty($l['product_bundle_id']) && empty($l['_bundle_id']))
            ->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($productIds === []) {
            return $lines;
        }

        // Expiry flag per product drives FEFO vs FIFO front selection; the
        // batch-tracked flag decides whether a lot is required at all. Both
        // come off the same row, so they come off the same query.
        $flags = Product::whereIn('id', $productIds)
            ->get(['id', 'is_expiry_tracked', 'is_batch_tracked']);
        $expiryMap = $flags->pluck('is_expiry_tracked', 'id')->all();
        $batchTrackedMap = $flags->pluck('is_batch_tracked', 'id')->all();

        $suppliedBatchIds = collect($lines)
            ->filter(fn (array $l) => ! empty($l['product_id']) && ! empty($l['batch_id']))
            ->pluck('batch_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $batchesById = $suppliedBatchIds === []
            ? collect()
            : StockBatch::withoutGlobalScope(BranchScope::class)->with('status:id,code')->whereIn('id', $suppliedBatchIds)->get()->keyBy('id');

        // All sellable candidates for every product in the cart — one query.
        $candidatesByProduct = collect();
        if ($productIds !== []) {
            $candidates = StockBatch::withoutGlobalScope(BranchScope::class)
                ->whereIn('product_id', $productIds)
                ->where('branch_id', $branchId)
                ->active()
                ->when(! $allowNegativeStock, fn ($query) => $query->where('available_quantity', '>', 0))
                ->whereNotNull('sale_price')
                ->get(['id', 'product_id', 'internal_batch_number', 'sale_price', 'expiry_date', 'available_quantity', 'created_at', 'status_id', 'branch_id']);
            // Eager-load status for isActive() check via whereHas already ensures active, but load relation for message.
            $candidates->load('status:id,code');
            $candidatesByProduct = $candidates->groupBy('product_id');
        }

        // Front lot per product — authoritative via BatchService (SQL ordering)
        // to guarantee exact FEFO/FIFO parity with the lot picker.
        $frontIds = [];
        foreach ($productIds as $pid) {
            $frontIds[$pid] = $this->batches->frontLotId(
                $pid,
                $branchId,
                (bool) ($expiryMap[$pid] ?? false),
                $allowNegativeStock,
            );
        }

        // A manager approving a refused sale (QueuedSaleResolver) picks the
        // lots themselves, so the cashier's "next lot to sell" rule is theirs
        // to waive for that one sale.
        $needsOverrideCheck = ! $allowLotOverride && ! Auth::user()?->hasPermissionTo('inventory_batches.override');

        // A product never received at this branch has no lot to price it. A
        // workspace that sells into negative stock prices it from its supplier
        // prices instead, on a lot the sale opens (a quote only looks at it).
        $negativeStockLot = fn (int $productId): ?StockBatch => $allowNegativeStock
            ? app(NegativeStockLots::class)->lotFor($productId, $branchId, $openMissingLots)
            : null;

        return array_map(function (array $line) use ($branchId, $batchesById, $candidatesByProduct, $frontIds, $needsOverrideCheck, $batchTrackedMap, $allowNegativeStock, $negativeStockLot): array {
            if (! empty($line['product_bundle_id']) || empty($line['product_id'])) {
                return $line;
            }

            $pid = (int) $line['product_id'];
            $isBatchTracked = (bool) ($batchTrackedMap[$pid] ?? false);

            // Non-batch products: single unified pool — bypass lot selection,
            // price from the unified lot at this branch (active price overwritten
            // on each GRN). No FEFO/FIFO or override check applies.
            if (! $isBatchTracked) {
                $lots = $candidatesByProduct->get($pid) ?? collect();
                // Prefer the unified lot (most recent active lot) — for unified
                // products priceRanges/unifiedBatchFor ensures a single lot.
                // Of lots made in the same second (a transfer, an import) the
                // last one, as the till shows it (Pos::sellableLotsByProduct()).
                $batch = $lots->sortByDesc(fn ($lot): array => [$lot->created_at->getTimestamp(), (int) $lot->id])->first();
                if (! $batch) {
                    // Fallback: try unifiedBatchFor directly (covers newly-created
                    // unified lot not yet in candidates due to timing).
                    $batch = app(BatchService::class)->unifiedBatchFor($pid, $branchId);
                }
                $batch ??= $negativeStockLot($pid);

                if (! $batch) {
                    throw new RuntimeException("Product #{$pid} cannot be sold: no sellable lot at this branch.");
                }
                if ((int) $batch->product_id !== $pid) {
                    throw new RuntimeException("Lot #{$batch->id} does not belong to product #{$pid}.");
                }
                if ((int) $batch->branch_id !== (int) $branchId) {
                    throw new RuntimeException("Lot {$batch->internal_batch_number} does not belong to this branch.");
                }
                if (! $batch->isActive() || (! $allowNegativeStock && $lots->sum(fn ($lot) => (float) $lot->available_quantity) <= 0)) {
                    throw new RuntimeException("Lot {$batch->internal_batch_number} is not available for sale.");
                }
                if ($batch->sale_price === null) {
                    throw new RuntimeException("Lot {$batch->internal_batch_number} has no price on file.");
                }

                $line['batch_id'] = $batch->id;
                $line['unit_price'] = (float) $batch->sale_price;
                $line = $this->withUnopenedLot($line, $batch);
                unset($line['line_total'], $line['vat_amount'], $line['gross_total']);

                return $line;
            }

            $batchId = (int) ($line['batch_id'] ?? 0);
            if ($batchId) {
                $batch = $batchesById->get($batchId);
                if (! $batch) {
                    throw new RuntimeException("Product #{$line['product_id']} cannot be sold: no sellable lot at this branch.");
                }
            } else {
                $lots = $candidatesByProduct->get($pid) ?? collect();
                $isExpiry = false; // fallback; expiryMap not in scope — fetch minimal
                // We already have frontIds; pick the batch object for the front id.
                $frontId = $frontIds[$pid] ?? null;
                $batch = $frontId ? $lots->firstWhere('id', $frontId) : null;
                // Fallback to sellableFor ordering if grouping missed (should not happen).
                if (! $batch) {
                    $batch = $lots->first();
                }
                $batch ??= $negativeStockLot($pid);
            }

            if (! $batch) {
                throw new RuntimeException("Product #{$line['product_id']} cannot be sold: no sellable lot at this branch.");
            }

            if ((int) $batch->product_id !== (int) $line['product_id']) {
                throw new RuntimeException("Lot #{$batch->id} does not belong to product #{$line['product_id']}.");
            }

            if ((int) $batch->branch_id !== (int) $branchId) {
                throw new RuntimeException("Lot {$batch->internal_batch_number} does not belong to this branch.");
            }

            if (! $batch->isActive() || (! $allowNegativeStock && (float) $batch->available_quantity <= 0)) {
                throw new RuntimeException("Lot {$batch->internal_batch_number} is not available for sale.");
            }

            if ($batch->sale_price === null) {
                throw new RuntimeException("Lot {$batch->internal_batch_number} has no price on file.");
            }

            if ($needsOverrideCheck) {
                $frontLotId = $frontIds[(int) $line['product_id']] ?? null;
                if ($frontLotId !== null && (int) $frontLotId !== (int) $batch->id) {
                    throw new RuntimeException(
                        "Lot {$batch->internal_batch_number} is not the next lot to sell from. "
                        ."Selecting another lot requires the 'override batch selection' permission."
                    );
                }
            }

            $line['batch_id'] = $batch->id;
            $line['unit_price'] = (float) $batch->sale_price;
            $line = $this->withUnopenedLot($line, $batch);
            unset($line['line_total'], $line['vat_amount'], $line['gross_total']);

            return $line;
        }, $lines);
    }

    /**
     * A quote prices a product never received here from the lot its sale would
     * open, which is not saved and so has no id. The lot rides on the line, so
     * the discount check can judge the line by it (Pos\DiscountLimitCheck).
     *
     * @param  array<string,mixed>  $line
     * @return array<string,mixed>
     */
    private function withUnopenedLot(array $line, StockBatch $batch): array
    {
        if (! $batch->exists) {
            $line['_unopened_lot'] = $batch;
        }

        return $line;
    }

    /**
     * Price a line from its lot — and nothing else.
     *
     * The lot, not the product, owns the selling price: `unit_price` is taken
     * from the selected `stock_batch`'s sale_price, so a checkout-UI number can
     * never set a real product's price. When the caller omits `batch_id` (a
     * channel without a lot picker, e.g. the back-office invoice form today),
     * the front sellable lot is taken — FEFO for expiry-tracked products,
     * FIFO otherwise, the same default the POS picker would pre-select and
     * one the server would accept without the override permission anyway. The
     * lot must belong to the stated product AND branch, be active, have
     * stock, and carry a price; anything else is refused outright. The
     * branch/product equality checks below — not BranchScope — are the access
     * enforcement: the lookup is BranchScope-exempt because the caller's
     * branch_id (already validated by the resource layer) is the contract,
     * and the context-branch filter would break legitimate cross-branch
     * service calls. `StockBatch` lookups remain tenant-scoped, so a
     * `batch_id` from another tenant (which the
     * `exists:stock_batches,id` request-validation rule alone would not
     * catch) resolves to null here and is rejected — the same cross-tenant
     * IDOR guard this method always had.
     *
     * @param  array<string,mixed>  $line
     * @return array<string,mixed>
     */
    private function withAuthoritativePrice(array $line, int $branchId): array
    {
        if (! empty($line['product_bundle_id']) || empty($line['product_id'])) {
            return $line;
        }

        $batchId = (int) ($line['batch_id'] ?? 0);

        $batch = $batchId
            ? StockBatch::withoutGlobalScope(BranchScope::class)->with('status:id,code')->find($batchId)
            : $this->batches->sellableFor((int) $line['product_id'], $branchId)->first();

        if (! $batch) {
            throw new RuntimeException("Product #{$line['product_id']} cannot be sold: no sellable lot at this branch.");
        }

        if ((int) $batch->product_id !== (int) $line['product_id']) {
            throw new RuntimeException("Lot #{$batch->id} does not belong to product #{$line['product_id']}.");
        }

        if ((int) $batch->branch_id !== (int) $branchId) {
            throw new RuntimeException("Lot {$batch->internal_batch_number} does not belong to this branch.");
        }

        if (! $batch->isActive() || (float) $batch->available_quantity <= 0) {
            throw new RuntimeException("Lot {$batch->internal_batch_number} is not available for sale.");
        }

        if ($batch->sale_price === null) {
            throw new RuntimeException("Lot {$batch->internal_batch_number} has no price on file.");
        }

        // The front lot is the default for everyone — FEFO for expiry-tracked
        // products, FIFO otherwise (see BatchService::frontLotId); selling
        // from any other lot is the `inventory_batches.override` privilege.
        if (! Auth::user()?->hasPermissionTo('inventory_batches.override')) {
            $frontLotId = $this->batches->frontLotId((int) $line['product_id'], $branchId);

            if ($frontLotId !== null && (int) $frontLotId !== $batch->id) {
                throw new RuntimeException(
                    "Lot {$batch->internal_batch_number} is not the next lot to sell from. "
                    ."Selecting another lot requires the 'override batch selection' permission."
                );
            }
        }

        $line['batch_id'] = $batch->id;
        $line['unit_price'] = (float) $batch->sale_price;

        // The caller may have pre-derived line_total/vat_amount/gross_total from
        // the tampered price above (e.g. a controller's own rough estimate) —
        // drop them so resolveLineTotals()/sellLine() recompute both fresh from
        // the corrected unit_price instead of trusting the stale figures.
        unset($line['line_total'], $line['vat_amount'], $line['gross_total']);

        return $line;
    }

    /**
     * Single source of truth for a line's final total: base price/quantity
     * minus any line-level discount (the cashier's manual one and the
     * automatic deal discount), with VAT computed on the discounted (net)
     * amount. Used both to compute the invoice header totals up front
     * and to persist the actual `InvoiceItem` in `sellLine()` — so the
     * header always matches the sum of its items even when discounts are
     * involved.
     *
     * @param  array<string,mixed>  $line
     * @return array{line_total: float, gross_total: float, discount_amount: float, deal_discount_amount: float, vat_amount: float}
     */
    private function resolveLineTotals(array $line): array
    {
        if (! empty($line['product_bundle_id'])) {
            $lineTotal = (float) ProductBundle::findOrFail($line['product_bundle_id'])->sale_price * (float) $line['quantity'];

            return ['line_total' => $lineTotal, 'gross_total' => $lineTotal, 'discount_amount' => 0.0, 'deal_discount_amount' => 0.0, 'vat_amount' => $this->vat->enabled() ? (float) ($line['vat_amount'] ?? 0) : 0.0];
        }

        $quantity = (float) $line['quantity'];
        $vatRate = $this->vatRate($line['vat_rate'] ?? 0);
        $grossTotal = (float) ($line['line_total'] ?? ($quantity * (float) $line['unit_price']));

        $discountAmount = $this->computeLineDiscount($grossTotal, $quantity, $line['discount_type'] ?? null, (float) ($line['discount_value'] ?? 0));
        // The deal's share is clamped to what the manual discount left of the
        // line, so the two together can never take a line below zero.
        $dealAmount = round(min(max((float) ($line['deal_discount_amount'] ?? 0), 0), max(0, $grossTotal - $discountAmount)), 2);
        $lineTotal = round($grossTotal - $discountAmount - $dealAmount, 2);

        return [
            'line_total' => $lineTotal,
            'gross_total' => round($grossTotal, 2),
            'discount_amount' => $discountAmount,
            'deal_discount_amount' => $dealAmount,
            'vat_amount' => round($lineTotal * $vatRate / 100, 2),
        ];
    }

    /**
     * The single choke point every VAT rate — from a product, a POS line, a
     * manual invoice line, or a sales-order conversion — passes through
     * before it can affect a total. While the tenant's VAT master switch is
     * off, this always returns 0, regardless of what the caller supplied: a
     * hidden control in the UI is not enough on its own (see the
     * loyalty/voucher enforcement pattern in Pos::completeCheckout()).
     */
    private function vatRate(mixed $rate): float
    {
        return $this->vat->enabled() ? (float) $rate : 0.0;
    }

    /**
     * Clamp a fixed/percentage discount to the amount it's taken off of — a
     * discount can never exceed (or invert the sign of) the line it applies to.
     */
    private function computeLineDiscount(float $amount, float $quantity, ?string $type, float $value): float
    {
        if (! $type || $value <= 0 || $amount <= 0) {
            return 0.0;
        }

        // A fixed discount is a per-unit amount: 100 Rs. on a 2-unit line is
        // 200 Rs. off, not 100 Rs. A percentage is already quantity-scaled
        // because $amount = quantity × unit price.
        $discount = $type === 'percentage' ? $amount * ($value / 100) : $value * $quantity;

        return round(min(max($discount, 0), $amount), 2);
    }

    /**
     * Sell a single cart line. A line without serials creates a single
     * `InvoiceItem`, exactly as before. A line that carries serials (data-
     * driven: `serial_ids` present) explodes into one `InvoiceItem` per serial
     * unit so every resulting row carries a single, unambiguous `stock_batch_id`
     * / `product_serial_id` — that is what lets `ReturnService` trace a return
     * straight back to the exact unit sold via `invoice_item_id`.
     *
     * @param  array<string,mixed>  $line
     */
    private function sellLine(
        array $line,
        int $branchId,
        Invoice $invoice,
        bool $enforceLotStock = false,
        bool $allowNegativeStock = false,
    ): void {
        if (! empty($line['product_bundle_id'])) {
            $this->sellBundleLine($line, $branchId, $invoice, $allowNegativeStock);

            return;
        }

        if (empty($line['product_id'])) {
            $grossTotal = (float) ($line['line_total'] ?? ((float) $line['quantity'] * (float) $line['unit_price']));
            $discountType = $line['discount_type'] ?? null;
            $discountValue = (float) ($line['discount_value'] ?? 0);
            $discountAmount = $this->computeLineDiscount($grossTotal, (float) $line['quantity'], $discountType, $discountValue);
            $lineTotal = round($grossTotal - $discountAmount, 2);
            $vatRate = $this->vatRate($line['vat_rate'] ?? 0);
            $isUnlisted = (bool) ($line['is_unlisted'] ?? false);

            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'unit_id' => $line['unit_id'] ?? null,
                // Marks the line as an "unlisted item" — goods sold before the
                // product/GRN existed. Purely descriptive: this branch already
                // moves no stock, so the flag changes nothing about the sale,
                // it just makes the off-book lines findable for reconciliation
                // instead of guessable from a null product_id (which a
                // made-to-order sales-order line also has).
                'is_unlisted' => $isUnlisted,
                // The gift voucher this line sold (PosCheckoutService::post()).
                'voucher_id' => $line['voucher_id'] ?? null,
                // Optional, and only an unlisted line has its own - a line with
                // none names no category column at all: see LineCategory.
                ...LineCategory::columns($isUnlisted, $line['main_category_id'] ?? null, $line['sub_category_id'] ?? null),
                // The unlisted item code it was rung up with ("*1"), for the
                // Unlisted Item Sales report - named only when there is one.
                ...UnlistedItemCode::lineColumns($isUnlisted, $line['unlisted_item_code_id'] ?? null),
                'product_name' => $line['product_name'],
                'product_sku' => $line['product_sku'] ?? null,
                'product_barcode' => $line['product_barcode'] ?? null,
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'vat_rate' => $vatRate,
                'vat_amount' => round($lineTotal * $vatRate / 100, 2),
                'gross_total' => round($grossTotal, 2),
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'discount_amount' => $discountAmount,
                'line_total' => $lineTotal,
            ]);

            return;
        }

        // Tracking and unit settings must reflect this tenant's current
        // product. A static cache survives later invoices and tenant changes.
        $product = Product::findOrFail((int) $line['product_id']);
        $unitId = $line['unit_id'] ?? null;

        // The printed invoice shows the unit of measure next to the quantity.
        // POS, the manual invoice form and sales-order conversion never send an
        // explicit unit, so fall back to the product's own base unit — a bare
        // number on paper reads as "units unknown", not "one unit".
        if ($unitId === null && $product !== null && $product->base_unit_id !== null) {
            $unitId = $product->base_unit_id;
        }

        $quantity = (float) $line['quantity'];
        $unitPrice = (float) $line['unit_price'];
        $vatRate = $this->vatRate($line['vat_rate'] ?? 0);

        $baseQty = ($product && $unitId)
            ? $this->units->toBaseUnit($product, (int) $unitId, $quantity)
            : $quantity;

        BranchStock::withoutGlobalScope(BranchScope::class)
            ->where('branch_id', $branchId)->where('product_id', $product->id)
            ->lockForUpdate()->first();

        $common = [
            'invoice_id' => $invoice->id,
            'product_id' => $product?->id,
            'unit_id' => $unitId,
            'product_name' => $line['product_name'],
            'product_sku' => $line['product_sku'] ?? null,
            'product_barcode' => $line['product_barcode'] ?? null,
            'vat_rate' => $vatRate,
            'product_bundle_id' => $line['_bundle_id'] ?? null,
            'bundle_group_key' => $line['_bundle_group_key'] ?? null,
        ];

        // ── A line that actually carries serial ids: one row per unit ────────
        $serialIds = SerialInput::ids($line['serial_ids'] ?? null);
        if ($serialIds !== []) {
            $expectedCount = (int) round($quantity);

            if (abs($quantity - $expectedCount) > 0.0001 || count($serialIds) !== $expectedCount) {
                throw StockReferenceException::serial(
                    $product->id,
                    "Product {$line['product_name']}: exactly {$expectedCount} serial number(s) must be selected for this line, ".count($serialIds).' given',
                );
            }

            // Line-level discounts (the cashier's manual one and the automatic deal
            // one) are each spread evenly across serial units, with the last unit
            // absorbing the rounding remainder so the sum always matches the
            // line's total exactly (mirrors the bundle component split below).
            $discountType = $line['discount_type'] ?? null;
            $discountValue = (float) ($line['discount_value'] ?? 0);
            $lineGrossTotal = round($unitPrice * $quantity, 2);
            $lineDiscountAmount = $this->computeLineDiscount($lineGrossTotal, $quantity, $discountType, $discountValue);
            $lineDealAmount = (float) ($line['deal_discount_amount'] ?? 0);
            $allocatedDiscount = 0.0;
            $allocatedDeal = 0.0;

            // Batch-fetch all serials for this line in one query (was N queries).
            $serialsById = ProductSerial::whereIn('id', $serialIds)->get()->keyBy('id');
            // The batch for this line's serials is the same lot — fetch once.
            $sharedBatch = null;
            $sharedBatchId = (int) ($line['batch_id'] ?? 0);
            if ($sharedBatchId) {
                $sharedBatch = StockBatch::withoutGlobalScope(BranchScope::class)->find($sharedBatchId);
            }

            foreach ($serialIds as $serialIndex => $serialId) {
                $serial = $serialsById->get($serialId);
                if (! $serial) {
                    throw new ModelNotFoundException("Serial #{$serialId} not found");
                }
                $this->serials->validateAvailable($serial);

                // Universal lots: every serial sits on the lot its receipt
                // created, and that lot must be the one the line was priced
                // against (withAuthoritativePrice validated it).
                $stockBatchId = $serial->stock_batch_id;
                if (! $stockBatchId) {
                    throw StockReferenceException::lot(
                        $product->id,
                        "Serial #{$serial->serial_number} has no lot on file",
                    );
                }
                $selectedBatchId = $sharedBatchId;
                if ($selectedBatchId && (int) $stockBatchId !== $selectedBatchId) {
                    throw StockReferenceException::serial(
                        $product->id,
                        "Serial #{$serial->serial_number} does not belong to the selected lot",
                    );
                }

                $unitBaseQty = $baseQty / $quantity;
                $costBatch = StockBatch::withoutGlobalScope(BranchScope::class)->findOrFail($stockBatchId);
                $cost = app(InvoiceCostService::class)->unitCost($costBatch);

                $this->stock->record(
                    branchId: $branchId,
                    productId: $product->id,
                    movementTypeCode: MovementType::SALE,
                    quantityChange: -$unitBaseQty,
                    unitCost: $cost,
                    referenceType: $invoice,
                    referenceNumber: $invoice->invoice_number,
                    stockBatchId: $stockBatchId,
                );

                if ($stockBatchId) {
                    $batchForConsume = $sharedBatch && (int) $sharedBatch->id === (int) $stockBatchId ? $sharedBatch : StockBatch::withoutGlobalScope(BranchScope::class)->findOrFail($stockBatchId);
                    $this->batches->consume($batchForConsume, $unitBaseQty);
                }

                $this->serials->assignToInvoice($serial, $invoice->id, (int) ($invoice->customer_id ?? 0));

                $unitGross = round($unitPrice, 2);
                $isLastSerial = $serialIndex === $expectedCount - 1;
                $unitDiscount = $isLastSerial
                    ? round($lineDiscountAmount - $allocatedDiscount, 2)
                    : round($lineDiscountAmount / $expectedCount, 2);
                $unitDeal = $isLastSerial
                    ? round($lineDealAmount - $allocatedDeal, 2)
                    : round($lineDealAmount / $expectedCount, 2);
                $allocatedDiscount += $unitDiscount;
                $allocatedDeal += $unitDeal;
                $unitNet = round($unitGross - $unitDiscount - $unitDeal, 2);

                InvoiceItem::create($common + [
                    'cogs_total' => $cost === null ? null : $cost * $unitBaseQty,
                    'quantity' => 1,
                    'unit_price' => $unitPrice,
                    'vat_amount' => round($unitNet * $vatRate / 100, 2),
                    'gross_total' => $unitGross,
                    'discount_type' => $discountType,
                    'discount_value' => $discountValue,
                    'discount_amount' => $unitDiscount,
                    'deal_id' => $line['deal_id'] ?? null,
                    'deal_name' => $line['deal_name'] ?? null,
                    'deal_discount_amount' => $unitDeal,
                    'line_total' => $unitNet,
                    'stock_batch_id' => $stockBatchId,
                    'product_serial_id' => $serialId,
                ]);
            }

            return;
        }

        // ── Allocate stock ──────────────────────────────────────────────────
        // Batch-tracked products sell from their selected lot. Non-batch
        // products price from their unified lot, but consume the combined
        // branch pool: transfers and imported legacy data can leave more than
        // one physical lot behind even though the POS presents one balance.
        $holdLotToItsStock = $enforceLotStock && $product && $product->is_batch_tracked;

        if ($holdLotToItsStock) {
            // The lot check below and the consume() after it must see one lot
            // balance, or two tills taking the last units of the same lot at
            // once would both pass - and a plain read would not even see the
            // other till's committed sale inside this transaction's snapshot.
            // So the lot row is read with a lock. The branch-stock row is
            // locked first, exactly as StockMovementService::record() locks it
            // on every sale of this product: lots are only ever locked after
            // it, so two sales splitting the same product across lots in
            // opposite order queue up behind each other instead of deadlocking.
            BranchStock::query()
                ->withoutGlobalScope(BranchScope::class)
                ->where('branch_id', $branchId)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();
        }

        $lotQuery = StockBatch::withoutGlobalScope(BranchScope::class);
        if ($holdLotToItsStock) {
            $lotQuery->lockForUpdate();
        }

        $batch = $lotQuery->findOrFail((int) ($line['batch_id'] ?? 0));
        if ((int) $batch->branch_id !== (int) $branchId) {
            throw new RuntimeException("Lot {$batch->internal_batch_number} does not belong to this branch.");
        }

        // A till line comes out of the lot the cashier picked, so that lot has to
        // hold it. StockMovementService only checks the branch total, which is
        // enough for a unified pool but not here: a sale of 3 from a lot
        // holding 2 would pass while another lot covers the branch, and leave
        // this one at -1 - the lot ledger no longer saying what is on the
        // shelf. Only till sales are held to this: back-office invoices and
        // sales-order conversions name no lot and fall back to the front lot
        // for the whole quantity, and bundle components draw their whole
        // quantity from the front lot by design (BundleService::expand()) -
        // older rules this does not change.
        if ($holdLotToItsStock && ! $allowNegativeStock && (float) $batch->available_quantity + 0.0001 < $baseQty) {
            $held = rtrim(rtrim(number_format((float) $batch->available_quantity, 4, '.', ''), '0'), '.') ?: '0';
            $wanted = rtrim(rtrim(number_format($baseQty, 4, '.', ''), '0'), '.');

            throw CheckoutRejected::because(
                CheckoutRejected::LOT,
                "Lot {$batch->internal_batch_number} of {$line['product_name']} holds only {$held}, but {$wanted} was asked for from it.",
                ['lot_id' => $batch->id, 'held' => (float) $batch->available_quantity, 'requested' => $baseQty],
            );
        }

        $allocations = $product && ! $product->is_batch_tracked
            ? $this->batches->allocateUnified($product->id, $branchId, $baseQty)
            : [['batch_id' => $batch->id, 'batch' => $batch, 'quantity' => $baseQty]];

        // Back-office and bundle lines may span lots. Keep one snapshot per
        // consumed lot rather than assigning the first lot's cost to all units.
        if ($product->is_batch_tracked && ! $holdLotToItsStock && (float) $batch->available_quantity < $baseQty) {
            $allocations = [];
            $remaining = $baseQty;
            $lots = $this->batches->sellableFor($product->id, $branchId)
                ->sortBy(fn ($lot) => $lot->id === $batch->id ? 0 : 1);
            foreach ($lots as $lot) {
                $take = min($remaining, max(0, (float) $lot->available_quantity));
                if ($take > 0) {
                    $allocations[] = ['batch_id' => $lot->id, 'batch' => $lot, 'quantity' => $take];
                    $remaining -= $take;
                }
                if ($remaining <= 0.000001) {
                    break;
                }
            }
        }

        if ($allowNegativeStock) {
            $allocated = array_sum(array_map(
                fn (array $allocation): float => (float) $allocation['quantity'],
                $allocations,
            ));
            $shortfall = $baseQty - $allocated;

            if ($shortfall > 0.0001) {
                // Keep the shortage visible on the lot used to price this line.
                $allocations[] = ['batch_id' => $batch->id, 'batch' => $batch, 'quantity' => $shortfall];
            }
        }

        $poolCost = $product->is_batch_tracked ? null : app(InvoiceCostService::class)->unitCost($batch);

        $allocatedBaseQty = array_sum(array_map(
            fn (array $allocation): float => (float) $allocation['quantity'],
            $allocations,
        ));
        if (! $allowNegativeStock && $allocatedBaseQty + 0.0001 < $baseQty) {
            throw new InsufficientStockException(
                branchId: $branchId,
                productId: (int) $product->id,
                available: $allocatedBaseQty,
                requested: $baseQty,
                message: "Product {$line['product_name']} does not have enough available stock at this branch.",
            );
        }

        // Line-level discounts (the cashier's manual one and the automatic deal
        // one) are each spread across batch chunks proportionally to the
        // chunk's share of the gross line total, with the last chunk
        // absorbing the rounding remainder (same convention as the serial
        // branch above and the bundle component split below).
        $discountType = $line['discount_type'] ?? null;
        $discountValue = (float) ($line['discount_value'] ?? 0);
        $lineGrossTotal = round($quantity * $unitPrice, 2);
        $lineDiscountAmount = $this->computeLineDiscount($lineGrossTotal, $quantity, $discountType, $discountValue);
        $lineDealAmount = (float) ($line['deal_discount_amount'] ?? 0);
        $allocatedDiscount = 0.0;
        $allocatedDeal = 0.0;
        $lastAllocationIndex = count($allocations) - 1;

        foreach ($allocations as $allocationIndex => $allocation) {
            $cost = $product->is_batch_tracked ? app(InvoiceCostService::class)->unitCost($allocation['batch']) : $poolCost;
            $chunkBaseQty = (float) $allocation['quantity'];
            $chunkQty = $baseQty > 0 ? $quantity * ($chunkBaseQty / $baseQty) : $quantity;
            $chunkGrossTotal = round($chunkQty * $unitPrice, 2);
            $isLastAllocation = $allocationIndex === $lastAllocationIndex;
            $chunkDiscount = $isLastAllocation
                ? round($lineDiscountAmount - $allocatedDiscount, 2)
                : round($lineDiscountAmount * ($lineGrossTotal > 0 ? $chunkGrossTotal / $lineGrossTotal : 0), 2);
            $chunkDeal = $isLastAllocation
                ? round($lineDealAmount - $allocatedDeal, 2)
                : round($lineDealAmount * ($lineGrossTotal > 0 ? $chunkGrossTotal / $lineGrossTotal : 0), 2);
            $allocatedDiscount += $chunkDiscount;
            $allocatedDeal += $chunkDeal;
            $chunkLineTotal = round($chunkGrossTotal - $chunkDiscount - $chunkDeal, 2);

            $this->stock->record(
                branchId: $branchId,
                productId: $product->id,
                movementTypeCode: MovementType::SALE,
                quantityChange: -$chunkBaseQty,
                unitCost: $cost,
                referenceType: $invoice,
                referenceNumber: $invoice->invoice_number,
                stockBatchId: $allocation['batch_id'],
                allowNegativeStock: $allowNegativeStock,
            );

            $this->batches->consume($allocation['batch'], $chunkBaseQty);

            InvoiceItem::create($common + [
                'cogs_total' => $cost === null ? null : $cost * $chunkBaseQty,
                'quantity' => $chunkQty,
                'unit_price' => $unitPrice,
                'vat_amount' => round($chunkLineTotal * $vatRate / 100, 2),
                'gross_total' => $chunkGrossTotal,
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'discount_amount' => $chunkDiscount,
                'deal_id' => $line['deal_id'] ?? null,
                'deal_name' => $line['deal_name'] ?? null,
                'deal_discount_amount' => $chunkDeal,
                'line_total' => $chunkLineTotal,
                'stock_batch_id' => $allocation['batch_id'],
            ]);
        }
    }

    /**
     * Expand a bundle into its components and sell each one through the
     * normal per-product path (so the per-serial-unit explosion still applies
     * to bundle components). The bundle's deal price is distributed across
     * components proportionally to their own retail price, with the last
     * component absorbing any rounding remainder so the lines always sum
     * exactly to the bundle price. Bundle stock is never tracked directly.
     *
     * @param  array<string,mixed>  $line
     */
    private function sellBundleLine(array $line, int $branchId, Invoice $invoice, bool $allowNegativeStock = false): void
    {
        $bundle = ProductBundle::with('items.product')->findOrFail($line['product_bundle_id']);

        // The purchase gate, enforced server-side on every channel (POS
        // checkout, held-sale resume, sales orders): a bundle that is
        // switched off, expired, or scheduled for a future date must never
        // be sold, whatever the client payload claims.
        if (! $bundle->isCurrentlyActive()) {
            throw new RuntimeException("Bundle \"{$bundle->name}\" is not currently available for sale.");
        }

        $qty = (float) $line['quantity'];

        $this->bundles->validateStock($bundle, $branchId, $qty, $allowNegativeStock);

        $componentsTotal = $this->bundles->componentsRetailTotal($bundle, $branchId, $allowNegativeStock);
        $bundlePrice = round((float) $bundle->sale_price * $qty, 2);
        $factor = $componentsTotal > 0 ? $bundlePrice / ($componentsTotal * $qty) : 1.0;

        $components = $this->bundles->expand($bundle, $qty, $branchId, $allowNegativeStock);
        $groupKey = (string) Str::ulid();
        $allocated = 0.0;
        $lastIndex = count($components) - 1;

        foreach ($components as $i => $component) {
            $retailLineTotal = $component['sale_price'] * $component['quantity'];
            $componentLineTotal = $i === $lastIndex
                ? round($bundlePrice - $allocated, 2)
                : round($retailLineTotal * $factor, 2);
            $allocated += $componentLineTotal;

            $componentUnitPrice = $component['quantity'] > 0 ? $componentLineTotal / $component['quantity'] : 0.0;
            $product = Product::find($component['product_id']);

            $this->sellLine([
                'product_id' => $component['product_id'],
                'unit_id' => $component['unit_id'],
                'quantity' => $component['quantity'],
                'unit_price' => $componentUnitPrice,
                'batch_id' => $component['batch_id'],
                'product_name' => $product?->name ?? "Product#{$component['product_id']}",
                'product_sku' => $product?->sku,
                'vat_rate' => $this->vatRate($product?->vat_rate ?? 0),
                'line_total' => $componentLineTotal,
                '_bundle_id' => $bundle->id,
                '_bundle_group_key' => $groupKey,
            ], $branchId, $invoice, allowNegativeStock: $allowNegativeStock);
        }
    }

    /**
     * Record a legacy (pre-system) invoice from the old paper books.
     *
     * Differs from create():
     *  - the caller supplies the date of the paper invoice, and optionally the
     *    time and the paper's own number (without one the invoice takes the
     *    next number of the system's sequence)
     *  - no stock movements are written — the goods left long before the system
     *  - line items are optional; without them the entered total stands alone
     *  - lines may carry a discount (a percentage, or an amount off each unit)
     *    and the bill may carry any number of discounts of its own, worked out
     *    by LegacyInvoiceTotals; `invoices.discount` is, as at the till, the
     *    total of them all
     *  - the amount the customer already settled becomes an opening settlement
     *    transaction, so only the true outstanding balance remains collectable
     *
     * @param  array{invoice_number?:?string,customer_id:int,branch_id:int,invoice_date:string,invoice_time?:?string,total?:float,discount?:float,bill_discounts?:array<int,array{label?:?string,type:string,value:float|string}>,note?:string}  $header  `discount` is a flat amount off the bill, kept for older callers
     * @param  array<int,array{product_id?:int|null,product_name:string,quantity:float,unit_price:float,discount_type?:?string,discount_value?:float}>  $lines
     */
    public function createLegacy(array $header, array $lines = [], float $settledAmount = 0): Invoice
    {
        return DB::transaction(function () use ($header, $lines, $settledAmount) {
            $billDiscounts = array_values($header['bill_discounts'] ?? []);
            if ((float) ($header['discount'] ?? 0) > 0) {
                array_unshift($billDiscounts, ['label' => 'Invoice discount', 'type' => LegacyInvoiceTotals::FIXED, 'value' => (float) $header['discount']]);
            }

            $totals = LegacyInvoiceTotals::calculate($lines, $billDiscounts, (float) ($header['total'] ?? 0));
            $subtotal = $totals['subtotal'];
            $discount = $totals['discount'];
            $netTotal = $totals['net_total'];
            $settledAmount = round(min($settledAmount, $netTotal), 2);

            if ($netTotal <= 0) {
                throw new RuntimeException('A legacy invoice must have a value greater than zero.');
            }

            // The paper's date, and its time when it is known; otherwise the
            // start of that day.
            $invoiceDate = Carbon::parse($header['invoice_date'])->startOfDay();
            if (filled($header['invoice_time'] ?? null)) {
                $invoiceDate->setTimeFromTimeString((string) $header['invoice_time']);
            }

            $invoice = new Invoice([
                'invoice_number' => filled(trim((string) ($header['invoice_number'] ?? '')))
                    ? trim((string) $header['invoice_number'])
                    : $this->numbers->next('invoice'),
                'branch_id' => $header['branch_id'],
                'customer_id' => $header['customer_id'],
                'channel' => 'legacy',
                'is_legacy' => true,
                'order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::DELIVERED),
                'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::UNPAID),
                'subtotal' => $subtotal,
                'vat_total' => 0,
                'total' => $subtotal,
                'discount' => $discount,
                'net_total' => $netTotal,
                'invoice_payable' => $netTotal,
                'paid_amount' => 0,
                'balance' => $netTotal,
                'note' => $header['note'] ?? null,
            ]);

            // Backdate to the paper date so ageing and reports stay truthful.
            $invoice->created_at = $invoiceDate;
            $invoice->updated_at = $invoiceDate;
            $invoice->save();

            foreach (array_values($lines) as $index => $line) {
                $product = isset($line['product_id']) ? Product::find($line['product_id']) : null;
                $priced = $totals['lines'][$index];

                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'product_id' => $line['product_id'] ?? null,
                    'unit_id' => $line['unit_id'] ?? $product?->base_unit_id,
                    'product_name' => $line['product_name'],
                    'quantity' => (float) $line['quantity'],
                    'unit_price' => (float) $line['unit_price'],
                    'vat_rate' => 0,
                    'vat_amount' => 0,
                    // As on every invoice: gross is before the line's discount,
                    // line_total is what it comes to after it.
                    'gross_total' => $priced['gross_total'],
                    'discount_type' => $priced['discount_type'],
                    'discount_value' => $priced['discount_value'],
                    'discount_amount' => $priced['discount_amount'],
                    'line_total' => $priced['line_total'],
                ]);
            }

            if ($settledAmount > 0.001) {
                $this->payments->recordLegacyOpeningSettlement($invoice->refresh(), $settledAmount);
            }

            AuditLog::record('invoice.legacy_created', $invoice, [
                'reference' => $invoice->invoice_number,
                'total' => (string) $netTotal,
                'already_settled' => (string) $settledAmount,
                'invoice_date' => $invoiceDate->format('Y-m-d H:i'),
                'line_discounts' => (string) $totals['line_discount_total'],
                // What each bill discount was for: the invoice itself only
                // keeps their sum.
                'bill_discounts' => $totals['bill_discounts'],
            ]);

            return $invoice->refresh();
        });
    }

    /**
     * Rebuild a sales-order invoice's lines and totals from its order.
     *
     * The counterpart to SalesOrderService::update() on a converted order: the
     * order is the living document and the invoice is its snapshot, so when
     * the order's lines, discounts or dates change, the invoice's items and
     * header totals are rewritten to match — with the money side untouched.
     * The paid amount, the claims behind it and the stock movements were
     * banked at conversion and cannot be "un-banked" by a line edit, so
     * recomputeInvoicePayment() re-derives paid/payment-status from those
     * unchanged claims.
     *
     * Refused outright when the order's new total can no longer absorb what
     * was banked against the old one — the excess would need a credit note,
     * not a line edit.
     *
     * @throws RuntimeException if the new total falls below the banked payments
     */
    public function resyncFromSalesOrder(Invoice $invoice, SalesOrder $order): Invoice
    {
        $items = $order->items()->get();

        $subtotal = round((float) $items->sum('gross_total'), 2);
        $lineDiscountTotal = round((float) $items->sum('discount_amount'), 2);
        $vatTotal = round((float) $items->sum('vat_amount'), 2);

        // The order-level discount only — line-level ones travel on the lines,
        // exactly as SalesOrderService passes the header at conversion.
        $headerDiscount = round((float) $order->discount - $lineDiscountTotal, 2);
        $discount = round($lineDiscountTotal + $headerDiscount, 2);
        $netTotal = round(max(0, $subtotal - $discount + $vatTotal), 2);

        $paid = (float) $invoice->paid_amount;
        if ($netTotal < $paid - 0.001) {
            throw new RuntimeException(
                'This order was paid Rs. '.number_format($paid, 2)
                .' but is now worth only Rs. '.number_format($netTotal, 2)
                .'. The invoice cannot be edited below what was banked — settle the excess with a credit note first.'
            );
        }

        return DB::transaction(function () use ($invoice, $order, $items, $subtotal, $vatTotal, $discount, $netTotal): Invoice {
            $originalGroups = $invoice->items()->get()->groupBy(fn ($line) => ($line->product_id ?? 'custom-'.$line->product_name).':'.$line->unit_id);

            $productIds = $items->pluck('product_id')->filter()->unique();
            $products = Product::whereIn('id', $productIds)->get()->keyBy('id');

            if (ReturnItem::fromActiveReturn()->where('invoice_id', $invoice->id)->exists()) {
                // Keep returned line IDs and their exact batch/serial cost
                // references. Price/discount edits can still refresh revenue.
                $newGroups = $items->groupBy(fn ($line) => ($line->product_id ?? 'custom-'.$line->product_name).':'.($line->unit_id ?? $products->get($line->product_id)?->base_unit_id));
                if ($newGroups->keys()->sort()->values()->all() !== $originalGroups->keys()->sort()->values()->all()) {
                    throw new RuntimeException('Products on an invoice with returns cannot be replaced.');
                }
                foreach ($originalGroups as $key => $originals) {
                    $replacement = $newGroups->get($key);
                    $quantity = (float) $originals->sum('quantity');
                    if (abs($quantity - (float) $replacement->sum('quantity')) > 0.000001) {
                        throw new RuntimeException('Quantities on an invoice with returns cannot be changed.');
                    }
                    $remaining = [];
                    foreach (['gross_total', 'line_total', 'vat_amount', 'discount_amount'] as $field) {
                        $remaining[$field] = round((float) $replacement->sum($field), 2);
                    }
                    $totals = $remaining;
                    foreach ($originals as $original) {
                        $attributes = ['unit_price' => (float) $replacement->sum('gross_total') / max(0.000001, $quantity)];
                        foreach ($totals as $field => $total) {
                            $attributes[$field] = $original->id === $originals->last()->id
                                ? $remaining[$field] : round($total * (float) $original->quantity / max(0.000001, $quantity), 2);
                            $remaining[$field] -= $attributes[$field];
                        }
                        $original->update($attributes);
                    }
                }
            } else {
                $invoice->items()->delete();
                foreach ($items as $item) {
                    $product = $item->product_id ? $products->get((int) $item->product_id) : null;
                    $unitId = $item->unit_id ?? $product?->base_unit_id;
                    $originals = $originalGroups->get(($item->product_id ?? 'custom-'.$item->product_name).':'.$unitId, collect());
                    $originalQty = (float) $originals->sum('quantity');
                    $ratio = $originalQty > 0 ? (float) $item->quantity / $originalQty : 0;
                    $known = $originals->isNotEmpty() && $originals->every(fn ($line) => $line->cogs_total !== null);
                    $hasRevenue = $originals->isNotEmpty() && $originals->every(fn ($line) => $line->original_net_sales !== null);

                    // Mirrors what conversion wrote: catalog lines keep their lot
                    // (for traceability), custom lines are free-form. No stock,
                    // serial, deal or payment writes — none of those belong to a
                    // re-snapshot.
                    InvoiceItem::create([
                        'invoice_id' => $invoice->id,
                        'cogs_total' => $known ? (float) $originals->sum('cogs_total') * $ratio : null,
                        'original_net_sales' => $hasRevenue ? (float) $originals->sum('original_net_sales') * $ratio : null,
                        'product_id' => $item->product_id,
                        'unit_id' => $unitId,
                        'is_unlisted' => (bool) $item->is_unlisted,
                        // Already settled when the order line was written, so copied
                        // as they stand rather than looked up again - and, as in
                        // sellLine(), only when there is a category to copy.
                        ...array_filter([
                            'main_category_id' => $item->main_category_id,
                            'sub_category_id' => $item->sub_category_id,
                        ], fn ($id): bool => $id !== null),
                        'stock_batch_id' => ($item->is_custom || $item->is_unlisted) ? null : $item->stock_batch_id,
                        'product_name' => $item->product_name,
                        'product_sku' => $item->product_sku,
                        'quantity' => (float) $item->quantity,
                        'unit_price' => (float) $item->unit_price,
                        'vat_rate' => $this->vatRate($item->vat_rate),
                        'vat_amount' => round((float) $item->vat_amount, 2),
                        'gross_total' => round((float) $item->gross_total, 2),
                        'discount_type' => $item->discount_type,
                        'discount_value' => (float) $item->discount_value,
                        'discount_amount' => round((float) $item->discount_amount, 2),
                        'line_total' => round((float) $item->line_total, 2),
                    ]);
                }
            }

            $invoice->update([
                'subtotal' => $subtotal,
                'vat_total' => $vatTotal,
                'total' => round($subtotal + $vatTotal, 2),
                'discount' => $discount,
                'net_total' => $netTotal,
                'invoice_payable' => $netTotal,
            ]);
            app(InvoiceCostService::class)->captureNetSales($invoice);

            // paid_amount / balance / payment_status_id are re-derived from the
            // claims, which this resync never touches.
            $this->payments->recomputeInvoicePayment($invoice);

            AuditLog::record('sales_order.resynced', $order->refresh(), [
                'reference' => $order->order_number,
                'invoice' => $invoice->invoice_number,
                'total' => (string) $netTotal,
            ]);

            return $invoice->refresh();
        });
    }

    /**
     * Reverse and soft-delete an invoice.
     *
     * Reverses all stock movements, settlement transactions, and consumed
     * customer credit. Blocks if a claimed credit note or a transaction
     * shared across multiple invoices would prevent a clean reversal.
     *
     * @throws RuntimeException if a fail-safe guard is triggered
     * @throws \InvalidArgumentException if the invoice is already deleted
     */
    public function delete(Invoice $invoice): void
    {
        if ($invoice->trashed()) {
            throw new \InvalidArgumentException('Invoice is already deleted.');
        }

        DB::transaction(function () use ($invoice) {
            $invoice->load(['items.product:id,name', 'items.stockBatch', 'items.serial', 'claims.transaction', 'customer', 'branch:id,name']);

            // ── Fail-safe 1: block if a claimed credit note exists ────────────
            $hasClaimedCn = CreditNote::query()
                ->where('claimed_invoice_id', $invoice->id)
                ->where('status_id', Status::idOf(Status::CTX_CREDIT_NOTE, Status::CLAIMED))
                ->exists();
            if ($hasClaimedCn) {
                throw new RuntimeException(
                    'Cannot delete invoice: a claimed credit note is linked to it. Reverse the credit note claim first.'
                );
            }

            // ── Fail-safe 2: block if any settlement transaction also claims other invoices ─
            foreach ($invoice->claims as $claim) {
                $txn = $claim->transaction;
                if (! $txn) {
                    continue;
                }
                // Claims tied to an already-deleted invoice don't count as "other
                // invoices settled" — whereHas('invoice') inherits Invoice's own
                // SoftDeletes scope and excludes them automatically.
                $otherClaims = $txn->claims()->where('invoice_id', '!=', $invoice->id)->whereHas('invoice')->count();
                if ($otherClaims > 0) {
                    throw new RuntimeException(
                        "Cannot delete invoice: transaction {$txn->transaction_number} also settles other invoices. Unallocate it manually first."
                    );
                }
            }

            // ── Step 1: reverse stock for every line with a product ───────────
            foreach ($invoice->items as $item) {
                if (! $item->product_id) {
                    continue;
                }
                $baseQty = $item->product && $item->unit_id
                    ? $this->units->toBaseUnit($item->product, (int) $item->unit_id, (float) $item->quantity)
                    : (float) $item->quantity;
                $originalCost = $item->cogs_total === null ? null : (float) $item->cogs_total / max(0.000001, $baseQty);
                $this->stock->record(
                    branchId: (int) $invoice->branch_id,
                    productId: (int) $item->product_id,
                    movementTypeCode: MovementType::INVOICE_REVERSAL,
                    quantityChange: $baseQty,
                    unitCost: $originalCost,
                    referenceType: $invoice,
                    referenceNumber: $invoice->invoice_number,
                    note: "Invoice deletion reversal of {$invoice->invoice_number}",
                    productName: $item->product?->name ?? "Product#{$item->product_id}",
                    branchName: $invoice->branch?->name,
                    stockBatchId: $item->stock_batch_id,
                );

                if ($item->stockBatch) {
                    $this->batches->restock($item->stockBatch, $baseQty, $originalCost);
                }

                if ($item->serial) {
                    $this->serials->reverseSale($item->serial, (int) $invoice->branch_id);
                }
            }

            // ── Step 2: soft-delete all settlement transactions ───────────────
            foreach ($invoice->claims as $claim) {
                $txn = $claim->transaction;
                if ($txn && ! $txn->trashed()) {
                    $txn->delete();
                }
            }

            // Drawer expectation is derived from the cash movement ledger.
            // Remove this sale's cash-in along with the reversed invoice.
            $this->cashMovements->removeReversedInvoiceCash($invoice);

            // ── Step 3: reverse any customer credit consumed by this invoice ──
            if ($invoice->customer_id) {
                $creditOutEntries = CustomerCreditLedger::query()
                    ->where('customer_id', $invoice->customer_id)
                    ->where('type', 'credit_out')
                    ->where('reference_type', Invoice::class)
                    ->where('reference_id', $invoice->id)
                    ->get();

                foreach ($creditOutEntries as $entry) {
                    $amount = (float) $entry->amount;
                    if ($amount > 0.001) {
                        $this->customerCredit->credit(
                            customer: $invoice->customer,
                            amount: $amount,
                            reference: $invoice,
                            note: "Credit reversal for deleted invoice {$invoice->invoice_number}",
                        );
                    }
                }
            }

            // ── Gift vouchers this invoice sold go back to Not issued (or the
            // void is refused, if one has been spent already) ──
            $this->vouchers->unissueGiftsOf($invoice);

            // ── Step 4: reverse any voucher redemptions tied to this invoice ──
            foreach (VoucherRedemption::where('invoice_id', $invoice->id)->where('is_reversed', false)->get() as $redemption) {
                $this->vouchers->reverse($redemption, "Invoice {$invoice->invoice_number} deleted.");
            }

            // ── Step 5: reverse any loyalty points earned/redeemed on this invoice ─
            $this->loyalty->reverse($invoice);

            AuditLog::record('invoice.deleted', $invoice, [
                'invoice_number' => $invoice->invoice_number,
                'customer' => $invoice->customer?->business_name,
                'net_total' => (string) $invoice->net_total,
                'claims_reversed' => $invoice->claims->count(),
            ]);

            $invoice->delete();
        });
    }
}
