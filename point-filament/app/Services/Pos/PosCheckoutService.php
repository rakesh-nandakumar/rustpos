<?php

namespace App\Services\Pos;

use App\Exceptions\CheckoutRejected;
use App\Http\Controllers\Concerns\AppliesCheckoutCredit;
use App\Models\Catalog\Product;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\PaymentMethod;
use App\Models\People\Employee;
use App\Models\Promotions\Deal;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\CardMachine;
use App\Models\Sales\Invoice;
use App\Models\Sales\Quotation;
use App\Models\Scopes\BranchScope;
use App\Models\Settings\ApprovalPassword;
use App\Models\User;
use App\Services\ApprovalPasswords;
use App\Services\AuditLog;
use App\Services\CardMachineService;
use App\Services\CartDiscountService;
use App\Services\CashierMaxDiscount;
use App\Services\CashMovementService;
use App\Services\CreditNoteService;
use App\Services\CustomerCreditService;
use App\Services\DealService;
use App\Services\DiscountAuthorizationService;
use App\Services\DiscountLimits;
use App\Services\InvoiceService;
use App\Services\NegativeStockLots;
use App\Services\PosSessionService;
use App\Services\PosSettings;
use App\Services\QuotationService;
use App\Services\Returns\PosExchange;
use App\Services\VatSettings;
use App\Services\VoucherService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Turns a POS cart payload into an invoice.
 *
 * This is the body of Pos::completeCheckout() lifted out of the Livewire page,
 * unchanged in what it validates, enforces and books, so that the same sale
 * can be posted from three places without three copies of the rules:
 *
 *   - the terminal page, while the cashier waits (Pos::completeCheckout);
 *   - the sale-sync endpoint, for an instant sale rung up earlier
 *     (QueuedSaleProcessor);
 *   - the manager's resolver, for a sale the server first refused
 *     (QueuedSaleResolver, with {@see ResolutionOverrides}).
 *
 * Every refusal is a {@see CheckoutRejected} (a RuntimeException, so existing
 * callers that catch RuntimeException keep working) carrying a reason code.
 *
 * **Idempotent by sale id.** When the context carries a uuid, posting a sale
 * whose uuid already exists returns that invoice instead of creating another —
 * a double-click, a retry after a timeout and two tabs flushing the same
 * outbox all converge on one invoice.
 */
class PosCheckoutService
{
    use AppliesCheckoutCredit;

    /** What authorizeDiscounts() says when an approval password, not a code, allowed the sale. */
    public const PASSWORD_HINT = 'password';

    /**
     * @param  array<string, mixed>  $payload  the terminal's checkout payload
     *
     * @throws CheckoutRejected
     * @throws RuntimeException
     */
    public function checkout(array $payload, PosCheckoutContext $ctx): Invoice
    {
        if ($ctx->uuid !== null && ($existing = $this->existingInvoice($ctx->uuid))) {
            return $existing;
        }

        $user = $ctx->user;
        $overrides = $ctx->overrides;

        if (! $user->hasPermissionTo('pos.checkout')) {
            throw CheckoutRejected::because(CheckoutRejected::PERMISSION, 'You do not have permission to check out.');
        }

        if (collect($payload['items'] ?? [])->contains(fn ($item) => ! empty($item['price_override']))
            && ! $user->hasPermissionTo('pos.edit_price')) {
            throw CheckoutRejected::because(CheckoutRejected::PERMISSION, 'You do not have permission to edit POS unit prices.');
        }

        $payload['items'] = $this->withResolverChoices($payload['items'] ?? [], $overrides);

        // A manager posting a refused sale without the voucher / points that
        // are no longer valid. Honouring the receipt total (below) then gives
        // the customer the same price they paid, as a discount.
        if ($overrides?->dropVouchers) {
            $payload['voucher_codes'] = [];
        }
        if ($overrides?->dropPoints) {
            $payload['redeem_points'] = 0;
        }

        // Field-level enforcement (not just hidden UI controls): a user without
        // the matching `pos.*_discount` / `pos.voucher` / `pos.loyalty_redeem`
        // permission cannot smuggle any discount through the payload even
        // though the frontend never renders the control for them. Each
        // discount type carries its own permission, so a user with only the
        // line-discount grant can discount lines but never the whole cart.
        // A manager approving a refused sale may waive this for that sale.
        if (! $overrides?->skipDiscountPermissions) {
            $discountErrors = $this->discountPermissionErrors($payload, $ctx);
            if ($discountErrors !== []) {
                throw new CheckoutRejected($discountErrors, CheckoutRejected::PERMISSION);
            }
        }

        // Every code currently accepted by this tenant — built-ins the
        // operator hasn't toggled off, plus any active custom methods.
        $activeCodes = PaymentMethod::where('is_active', true)
            ->whereNotIn('code', PaymentMethod::SYSTEM)
            ->pluck('code')
            ->all();

        $settings = app(PosSettings::class);
        if (! $settings->employeeCommissionEnabled()) {
            // A sale queued while the switch was on must not award new points
            // after the tenant turns the feature off.
            $payload['employee_ids'] = [];
        } elseif (empty($payload['employee_ids'])) {
            // When employee commission is enabled but no employee is selected,
            // use "General" as the default employee
            $payload['employee_ids'] = ['GENERAL'];
        }

        $validator = Validator::make($payload, [
            'employee_ids' => 'nullable|array',
            'employee_ids.*' => 'required|string|max:30|distinct',
            'payments' => 'nullable|array',
            'payments.*.method' => ['required', Rule::in($activeCodes)],
            'payments.*.amount' => 'required|numeric|min:0.01|max:99999999.99',
            'payments.*.cheque_number' => 'nullable|string|max:50',
            'payments.*.cheque_bank' => 'nullable|string|max:100',
            'payments.*.cheque_branch' => 'nullable|string|max:100',
            'payments.*.cheque_date' => 'nullable|date',
            'payments.*.reference' => 'nullable|string|max:100',
            // A card tender's last 4 digits only — never a full card number.
            'payments.*.card_number' => ['nullable', 'string', 'regex:/^\d{4}$/'],
            // The card machine a card tender was taken on (CardMachineService).
            'payments.*.card_machine_id' => 'nullable|integer|min:1',
            'payments.*.custom_fields' => 'nullable|array',
            'discount' => 'nullable|numeric|min:0|max:99999999.99',
            'customer_id' => 'nullable|integer|exists:customers,id',
            ...$this->itemRules(),
            'order_notes' => 'nullable|string|max:500',
            'is_ta_invoice' => 'nullable|boolean',
            'credit_note_ids' => 'nullable|array',
            'credit_note_ids.*' => 'integer|exists:credit_notes,id',
            'voucher_codes' => 'nullable|array',
            'voucher_codes.*' => 'string|max:50',
            'redeem_points' => 'nullable|numeric|min:0',
            'overpay_action' => 'nullable|in:cash,credit_note',
            'overpay_amount' => 'nullable|numeric|min:0.01|max:99999999.99',
            'quotation_id' => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            throw new CheckoutRejected($validator->errors()->all(), CheckoutRejected::VALIDATION);
        }

        $selectedEmployeeIds = $payload['employee_ids'] ?? [];
        // Filter out 'GENERAL' as it's a special case
        $actualEmployeeIds = array_filter($selectedEmployeeIds, fn ($id) => $id !== 'GENERAL');
        $employeeIds = Employee::query()
            ->whereIn('employee_id', $actualEmployeeIds)
            ->pluck('id', 'employee_id');
        if ($employeeIds->count() !== count($actualEmployeeIds)) {
            throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'Select valid employees for this sale.');
        }
        // Add 'GENERAL' back to the employee IDs mapping
        if (in_array('GENERAL', $selectedEmployeeIds)) {
            $employeeIds['GENERAL'] = 0; // 0 represents General
        }

        $this->assertPaymentMethodFields($payload);
        $this->assertCardMachines($payload, $ctx);
        $sellsGiftVouchers = $this->assertGiftVoucherLines($payload, $ctx);

        // Master-control feature switches: the frontend never renders these
        // controls while a feature is off, but a crafted payload must still be
        // refused here — the same "hidden control, enforced server-side" rule
        // as the discount check above.
        if (! $settings->vouchersEnabled() && collect($payload['voucher_codes'] ?? [])->filter(fn ($code) => trim((string) $code) !== '')->isNotEmpty()) {
            throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'Vouchers are disabled for this workspace.');
        }

        if (! $settings->loyaltyEnabled() && (float) ($payload['redeem_points'] ?? 0) > 0) {
            throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'Loyalty points are disabled for this workspace.');
        }

        if (! $settings->unlistedItemsEnabled() && $this->hasUnlistedLine($payload)) {
            throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'Unlisted items are disabled for this workspace.');
        }

        // Refund With Exchange: a return staged on the bill pays towards it.
        // Checked and valued now (read-only); booked with the sale below.
        $exchange = $this->exchangeFor($payload, $user);
        if ($exchange !== null) {
            $exchange['_cash_back'] = $this->exchangeCashBack($payload['exchange'], $user);
        }

        // A quotation sent to the POS (QuotationService::sendToPos()): checked
        // now, and again under lock when the sale is booked.
        $quotation = ! empty($payload['quotation_id'])
            ? app(QuotationService::class)->forTill((int) $payload['quotation_id'], $ctx->branchId)
            : null;

        $customerId = ! empty($payload['customer_id']) ? (int) $payload['customer_id'] : null;
        $discountInput = (float) ($payload['discount'] ?? 0);
        // Hidden control, enforced server-side (same rule as vouchers/loyalty
        // above): InvoiceService::create() re-zeroes this regardless, but
        // building the lines with it already off keeps this method's own
        // numbers consistent with what actually gets charged.
        $vatEnabled = app(VatSettings::class)->enabled();

        // Batch product names to avoid N Product::find queries (one per line).
        $productIdsForNames = collect($payload['items'])
            ->filter(fn ($i) => empty($i['bundle_id']) && empty($i['name']) && ! empty($i['product_id']))
            ->pluck('product_id')
            ->unique()
            ->values()
            ->all();
        $productNames = $productIdsForNames
            ? Product::whereIn('id', $productIdsForNames)->pluck('name', 'id')->all()
            : [];

        $lines = array_map(fn (array $item): array => $this->buildLine($item, $vatEnabled, $productNames), $payload['items']);
        $quotedPrices = $quotation ? $this->quotedPrices($payload['items'], $lines, $quotation) : null;

        $subtotal = array_sum(array_column($lines, 'line_total'));

        // Rough estimate only (InvoiceService::create() is the authoritative
        // source for the real totals) — just enough to keep the credit-note
        // cap from ballooning past what a heavily line-discounted sale
        // actually owes. Live deals are included, evaluated against the
        // SAME server-side lookup InvoiceService will use, and VAT is taken
        // on the discounted line, as InvoiceService does.
        $dealsByProduct = app(DealService::class)->activeDealsForProducts(array_column($lines, 'product_id'), $ctx->soldAt);
        $lineDiscountEstimate = 0.0;
        $vatTotal = 0.0;
        foreach ($payload['items'] as $index => $item) {
            // A quoted line carries no deal (InvoiceService::createForQuotation()).
            $estimate = $this->lineDiscountEstimate($item, isset($quotedPrices[$index]) ? [] : $dealsByProduct);
            $lineDiscountEstimate += $estimate;
            $vatTotal += max(0.0, (float) $lines[$index]['line_total'] - $estimate) * ((float) $lines[$index]['vat_rate'] / 100);
        }

        // Same eligible base the engine evaluates cart-value rules against
        // (net subtotal + VAT, pre-invoice-discount), so the credit cap
        // keeps step with the automatic "Spend & Save" discount too. A
        // quotation's sale gets none.
        $cartRuleEstimate = 0.0;
        $cartRuleBase = $subtotal - $lineDiscountEstimate + $vatTotal;
        $cartRule = $quotation ? null : app(CartDiscountService::class)->bestRule($cartRuleBase);
        if ($cartRule) {
            $cartRuleEstimate = app(CartDiscountService::class)->computeDiscount($cartRule, $cartRuleBase);
        }
        $owedBeforeCredit = max(0, $subtotal - $discountInput - $lineDiscountEstimate - $cartRuleEstimate + $vatTotal);

        // The exchange pays its part first, so credit notes (and an
        // overpayment's credit note) are measured against what is left.
        if ($exchange !== null) {
            $owedBeforeCredit = max(0, $owedBeforeCredit - (float) $exchange['amount']);
        }

        $creditNoteIds = array_map('intval', $payload['credit_note_ids'] ?? []);

        if (count($creditNoteIds) > 0 && $settings->walkinOnly()) {
            throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'Credit notes are disabled in walk-in only mode.');
        }

        $credit = $this->resolveCheckoutCredit(
            $customerId,
            $creditNoteIds,
            $owedBeforeCredit,
            app(CustomerCreditService::class),
        );

        // An "overpayment" credit note is only real when the sale itself is
        // fully covered by the tendered splits — otherwise a crafted payload
        // could pay Rs. 400 on a Rs. 4000 sale and mint a Rs. 3600 credit
        // note out of thin air. The frontend computes overpay as
        // tendered − payable, so it never hits this; the guard is the
        // server-side backstop.
        $overpayRequested = (float) ($payload['overpay_amount'] ?? 0);
        $wantsOverpayCreditNote = $customerId
            && ($payload['overpay_action'] ?? null) === 'credit_note'
            && $overpayRequested > 0.001;

        if ($wantsOverpayCreditNote && $settings->walkinOnly()) {
            throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'Credit notes are disabled in walk-in only mode.');
        }

        if ($wantsOverpayCreditNote
            && array_sum(array_map(fn (array $p): float => (float) $p['amount'], $payload['payments'] ?? [])) + 0.001 < max(0, $owedBeforeCredit - $credit['applied'])
        ) {
            throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'The sale is not fully paid, so an overpayment credit note cannot be issued.');
        }

        $splits = array_map(fn (array $p): array => [
            'method' => $p['method'],
            'amount' => (float) $p['amount'],
            'reference' => $p['reference'] ?? null,
            'cheque_number' => $p['cheque_number'] ?? null,
            'cheque_bank' => $p['cheque_bank'] ?? null,
            'cheque_branch_code' => $p['cheque_branch'] ?? null,
            'cheque_date' => $p['cheque_date'] ?? null,
            // The card's last 4 digits ride with the payment's own fields, so
            // the transaction and the receipt both name the card.
            'custom_fields' => filled($p['card_number'] ?? null) && $p['method'] === PaymentMethod::CARD
                ? [...($p['custom_fields'] ?? []), 'card_number' => (string) $p['card_number']]
                : ($p['custom_fields'] ?? null),
            // Checked by assertCardMachines() above; PaymentService books the
            // card onto the machine's ledger.
            'card_machine_id' => $p['method'] === PaymentMethod::CARD && ! empty($p['card_machine_id'])
                ? (int) $p['card_machine_id']
                : null,
        ], $payload['payments'] ?? []);

        // Credit is a tender, so it joins the other splits rather than
        // being folded into the discount: the sale is still worth what it
        // rang up to, and the notes are how part of it was paid.
        // PaymentService draws each note down as it books them, inside the
        // same transaction as the invoice — so a losing request in a
        // concurrent double-submit (same note spent twice) can never leave
        // an invoice committed against credit that was never drawn.
        $splits = array_merge($splits, $credit['splits']);

        $session = $ctx->session;
        $detached = (bool) $overrides?->detachFromShift;

        // How far below their price the goods may go, and who may take them
        // there. A manager approving a refused sale's discount waives it.
        $check = $overrides?->skipDiscountPermissions ? null : $this->discountCheck($payload, $ctx);

        // A code is tried against the cart before the transaction that would
        // spend it: a wrong one has to count as a wrong guess, and everything
        // inside that transaction is undone when the sale is refused.
        if ($check !== null && filled($payload['discount_code'] ?? null)) {
            $this->tryDiscounts($payload, $ctx);
        }

        $header = [
            'employee_record_ids' => $employeeIds->filter(fn ($id) => $id !== 0)->values()->all(),
            'channel' => 'till',
            'branch_id' => $ctx->branchId,
            'customer_id' => $customerId,
            'till_id' => $session?->till_id,
            'pos_session_id' => $detached ? null : $session?->id,
            'amended_from_invoice_id' => $ctx->amendedFromInvoiceId,
            'discount' => $discountInput,
            'voucher_codes' => $payload['voucher_codes'] ?? [],
            'redeem_points' => (float) ($payload['redeem_points'] ?? 0),
            'note' => $payload['order_notes'] ?? null,
            'is_ta_invoice' => $this->taInvoiceStatus($payload),
            // Selling gift vouchers: no automatic discount, no points earned.
            'gift_voucher_sale' => $sellsGiftVouchers,
            'uuid' => $ctx->uuid,
            // The "next lot to sell" rule is waived for a manager-approved sale
            // AND wherever the tenant lets cashiers pick any lot (Master
            // Control -> POS, on by default): the lot named on each line is the
            // cashier's own choice, validated for branch, status, stock and
            // price by InvoiceService either way.
            'allow_lot_override' => (bool) $overrides?->allowAnyLot || $settings->freeLotSelection(),
            'allow_over_credit_limit' => (bool) $overrides?->allowOverCreditLimit,
            // Read and removed by post(); InvoiceService never sees them.
            '_quotation_id' => $quotation?->id,
            '_quoted_prices' => $quotedPrices,
        ];

        // Offline bookkeeping is recorded only when the sale genuinely reached
        // the server late; an instant sale that posted within seconds looks
        // exactly like any other till sale.
        if ($ctx->soldAt !== null && $ctx->soldAt->diffInSeconds(now(), true) > 10) {
            $header['offline_reference'] = $ctx->offlineReference;
            $header['offline_sold_at'] = $ctx->soldAt;
        } elseif ($ctx->offlineReference !== null) {
            $header['offline_reference'] = $ctx->offlineReference;
        }

        if ($ctx->expectedNetTotal !== null) {
            $header['expected_net_total'] = $ctx->expectedNetTotal;
        }

        // What the till recorded as left owing — checked for a sale rung up
        // earlier, unless a manager chose to leave the difference on account.
        $expectedBalance = $overrides?->leaveBalanceOnAccount ? null : $ctx->expectedBalance;

        try {
            try {
                $invoice = $this->post($header, $lines, $splits, $ctx, $expectedBalance, $check, $exchange);
            } catch (CheckoutRejected $e) {
                if ($e->reason !== CheckoutRejected::PRICE_CHANGED || ! $overrides?->honourReceiptTotal
                    || ! $overrides->honoursGap((float) ($e->context['server_total'] ?? 0), (float) ($e->context['expected_total'] ?? 0))) {
                    throw $e;
                }

                // The price difference a manager is honouring is not the
                // cashier's discount, so it is not held to their limit.
                $invoice = $this->postHonouringReceiptTotal($e, $header, $lines, $splits, $ctx, $expectedBalance);
            }
        } catch (UniqueConstraintViolationException $e) {
            // Two requests carrying the same sale id raced; the loser's insert
            // hit the unique index. The winner's invoice IS this sale.
            if ($ctx->uuid !== null && ($existing = $this->existingInvoice($ctx->uuid))) {
                return $existing;
            }

            throw $e;
        }

        if ($wantsOverpayCreditNote) {
            app(CreditNoteService::class)->issueForCheckoutOverpayment($customerId, (float) $payload['overpay_amount'], $invoice);
        }

        // A cash overpayment means the customer handed over more than the
        // payable figure and the excess is returned from the drawer. The
        // settlement splits above were capped at the balance
        // (buildSplits() client-side, PaymentService server-side), so the
        // invoice would otherwise only ever carry the settled portion —
        // never what was actually tendered or the change handed back. A
        // credit-note overpayment is the opposite: nothing returns as
        // cash, the excess becomes store credit instead. Change is only
        // real on a settled sale, so the snapshot also requires a zero
        // balance — a crafted payload claiming an overpay on an unpaid
        // invoice never gets a tendered/change story printed.
        if ($overpayRequested > 0.001
            && ($payload['overpay_action'] ?? null) !== 'credit_note'
            && $invoice->isFullyPaid()
        ) {
            $tendered = array_sum(array_map(fn (array $s): float => (float) $s['amount'], $splits)) + $overpayRequested;
            $invoice->update([
                'tendered_amount' => round($tendered, 2),
                'change_amount' => round($overpayRequested, 2),
            ]);
        }

        return $invoice;
    }

    /**
     * Whether a cart's discounts may be given with the code on it
     * (`discount_code`, a code or an approval password), without selling
     * anything. Returns what the terminal shows the sale was authorized with:
     * the code's last digits as `hint`, or PASSWORD_HINT with the `approver`
     * whose password it was; `hint` null when they need neither.
     *
     * @param  array<string, mixed>  $payload  the terminal's checkout payload
     * @return array{hint: string|null, approver?: string|null}
     *
     * @throws CheckoutRejected
     */
    public function authorizeDiscounts(array $payload, PosCheckoutContext $ctx): array
    {
        $validator = Validator::make($payload, [
            'discount' => 'nullable|numeric|min:0|max:99999999.99',
            ...$this->itemRules(),
        ]);

        if ($validator->fails()) {
            throw new CheckoutRejected($validator->errors()->all(), CheckoutRejected::VALIDATION);
        }

        $check = $this->tryDiscounts($payload, $ctx);

        $approver = $check?->approver();

        return $approver !== null
            ? ['hint' => self::PASSWORD_HINT, 'approver' => $approver->user?->name]
            : ['hint' => $check?->authorization()?->code_hint];
    }

    /** @param  array<string, mixed>  $payload  validated */
    private function tryDiscounts(array $payload, PosCheckoutContext $ctx): ?DiscountLimitCheck
    {
        $check = $this->discountCheck($payload, $ctx);

        if ($check === null) {
            return null;
        }

        $vatEnabled = app(VatSettings::class)->enabled();
        $items = $this->withResolverChoices($payload['items'] ?? [], $ctx->overrides);
        $names = Product::whereKey(array_filter(array_column($items, 'product_id')))->pluck('name', 'id')->all();
        $lines = array_map(fn (array $item): array => $this->buildLine($item, $vatEnabled, $names), array_values($items));

        $check->snapshot($lines);
        $quotation = ! empty($payload['quotation_id'])
            ? app(QuotationService::class)->forTill((int) $payload['quotation_id'], $ctx->branchId)
            : null;
        $quote = app(InvoiceService::class)->quoteLines(
            $lines,
            $ctx->branchId,
            (bool) $ctx->overrides?->allowAnyLot || app(PosSettings::class)->freeLotSelection(),
            $quotation ? $this->quotedPrices(array_values($items), $lines, $quotation) : null,
        );
        $check->assertAllowed($quote['lines'], $quote['totals'], (float) ($payload['discount'] ?? 0));

        return $check;
    }

    /**
     * The unit price each quoted line sells at, by line key: a product line
     * naming one of the quotation's own lines for the same product. A line
     * whose price the cashier changed is sold at that price instead, as any
     * other price edit; quantities are the cashier's to change.
     *
     * @param  array<int|string, array<string, mixed>>  $items  the payload's items
     * @param  array<int|string, array<string, mixed>>  $lines  built from them, by the same keys
     * @return array<int|string, float>
     */
    private function quotedPrices(array $items, array $lines, Quotation $quotation): array
    {
        $quoteItems = $quotation->items->keyBy('id');
        $prices = [];

        foreach ($items as $key => $item) {
            $quoteItem = $quoteItems->get((int) ($item['quotation_item_id'] ?? 0));
            $line = $lines[$key] ?? [];

            if (! $quoteItem || $quoteItem->is_unlisted || ! empty($item['bundle_id']) || ! empty($line['_pos_price_override'])
                || empty($line['product_id']) || (int) $quoteItem->product_id !== (int) $line['product_id']) {
                continue;
            }

            $prices[$key] = (float) $quoteItem->unit_price;
        }

        return $prices;
    }

    /**
     * The shape of the cart lines, and of the code that came with them.
     *
     * @return array<string, mixed>
     */
    private function itemRules(): array
    {
        return [
            'items' => 'required|array|min:1',
            // Three line shapes now: a catalog product, a bundle, or an
            // unlisted item (no product at all — see
            // PosSettings::unlistedItemsEnabled()). An unlisted line is the
            // only one allowed to arrive with neither id, and it must bring
            // its own name because there is nothing to look one up from.
            'items.*.is_unlisted' => 'nullable|boolean',
            'items.*.product_id' => 'required_without_all:items.*.bundle_id,items.*.is_unlisted|nullable|integer|exists:products,id',
            'items.*.bundle_id' => 'required_without_all:items.*.product_id,items.*.is_unlisted|nullable|integer|exists:product_bundles,id',
            'items.*.name' => 'required_if:items.*.is_unlisted,true|nullable|string|max:255',
            'items.*.unit_id' => 'nullable|integer|exists:unit_of_measures,id',
            // An unlisted line's optional categories. Shape only: whether an id
            // still resolves is LineCategory's call, and an unknown one means
            // "uncategorised", never a refused sale.
            'items.*.main_category_id' => 'nullable|integer|min:1',
            'items.*.sub_category_id' => 'nullable|integer|min:1',
            // The unlisted item code the line was rung up with ("*1"), if any.
            // Shape only, like the categories: UnlistedItemCode::lineColumns()
            // drops an id that does not resolve.
            'items.*.unlisted_item_code_id' => 'nullable|integer|min:1',
            'items.*.quantity' => 'required|numeric|min:0.01|max:1000000',
            'items.*.price' => 'nullable|numeric|min:0|max:99999999.99',
            'items.*.price_override' => 'nullable|boolean',
            'items.*.price_approval_password' => 'nullable|string|max:20',
            'items.*.vat_rate' => 'nullable|numeric|min:0|max:100',
            // The lot IS the price (InvoiceService reprices from it
            // authoritatively). A channel without a lot picker may omit
            // `batch_id`: the service then falls back to the FEFO-front
            // sellable lot, and hard-fails when none exists. Bundle lines
            // carry no lot of their own, hence nullable.
            'items.*.batch_id' => 'nullable|integer|exists:stock_batches,id',
            'items.*.serial_ids' => 'nullable|array',
            'items.*.serial_ids.*' => 'integer|exists:product_serials,id',
            'items.*.discount_type' => 'nullable|in:fixed,percentage',
            'items.*.discount_value' => 'nullable|numeric|min:0|max:99999999.99',
            // The quotation line this one was rung up from (with `quotation_id`).
            'items.*.quotation_item_id' => 'nullable|integer|min:1',
            // A gift voucher sold on this bill (assertGiftVoucherLines()).
            'items.*.gift_voucher_code' => 'nullable|string|max:50',
            // What it is issued with: its print run's defaults, as the cashier
            // confirmed or changed them. Checked in full by settleGiftTerms().
            'items.*.gift_voucher_terms' => 'nullable|array',
            'items.*.gift_voucher_terms.value' => 'nullable|numeric',
            'items.*.gift_voucher_terms.discount_type' => 'nullable|string|max:20',
            'items.*.gift_voucher_terms.maximum_discount' => 'nullable|numeric',
            'items.*.gift_voucher_terms.minimum_purchase' => 'nullable|numeric',
            'items.*.gift_voucher_terms.valid_until' => 'nullable|string|max:10',
            'discount_code' => 'nullable|string|max:50',
        ];
    }

    /**
     * Null when this workspace does not hold its tills to discount limits.
     *
     * @param  array<string, mixed>  $payload
     */
    private function discountCheck(array $payload, PosCheckoutContext $ctx): ?DiscountLimitCheck
    {
        $limits = app(DiscountLimits::class);

        if (! $limits->enabled()) {
            return null;
        }

        return new DiscountLimitCheck(
            limits: $limits,
            codes: app(DiscountAuthorizationService::class),
            cashier: $ctx->user,
            branchId: $ctx->branchId,
            code: filled($payload['discount_code'] ?? null) ? (string) $payload['discount_code'] : null,
            amendedFromInvoiceId: $ctx->amendedFromInvoiceId,
        );
    }

    /**
     * The invoice already created for this sale id, if any.
     *
     * Looked up across branches (an idempotent retry must find its sale even
     * if the terminal's branch changed since) but still inside the tenant.
     */
    public function existingInvoice(string $uuid): ?Invoice
    {
        return Invoice::withoutGlobalScope(BranchScope::class)->where('uuid', $uuid)->first();
    }

    /**
     * The exchange staged on this bill, checked against its sale and valued
     * (PosExchange::quote()), or null when the bill carries none.
     *
     * The terminal sends the credit it showed the cashier; the sale is refused
     * if the goods are now worth something else (another till returned some
     * of them meanwhile, say), rather than charging the customer a figure
     * nobody quoted them.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     *
     * @throws CheckoutRejected
     */
    private function exchangeFor(array $payload, User $user): ?array
    {
        if (empty($payload['exchange'])) {
            return null;
        }

        if (! is_array($payload['exchange'])) {
            throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'The exchange on this bill is not readable. Remove it and take the return again.');
        }

        // Taking goods back is the Returns module's own grant, at the till as
        // anywhere else (InteractsWithReturnFlow).
        if (! $user->hasPermissionTo('isms_returns.create')) {
            throw CheckoutRejected::because(CheckoutRejected::PERMISSION, 'You do not have permission to take returns, so this bill\'s exchange cannot go through.');
        }

        try {
            $quote = app(PosExchange::class)->quote($payload['exchange']);
        } catch (RuntimeException $e) {
            throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'Exchange: '.$e->getMessage());
        }

        $shown = $payload['exchange']['amount'] ?? null;

        if (is_numeric($shown) && abs((float) $shown - (float) $quote['amount']) > 0.01) {
            throw CheckoutRejected::because(
                CheckoutRejected::VALIDATION,
                'The returned goods now give back '.number_format((float) $quote['amount'], 2).', not the '
                    .number_format((float) $shown, 2).' on the bill. Remove the exchange and take the return again.',
            );
        }

        return $quote;
    }

    /**
     * The cash back the cashier asked for on this exchange, with the approval
     * it carries, or null when the replacement is meant to cover the return.
     *
     * @param  array<string, mixed>  $exchange  as sent (PosExchange::rules())
     * @return array{amount: float, password: ?ApprovalPassword}|null
     *
     * @throws CheckoutRejected
     */
    private function exchangeCashBack(array $exchange, User $user): ?array
    {
        $amount = round((float) ($exchange['cash_back'] ?? 0), 2);

        if ($amount < 0.01) {
            return null;
        }

        $passwords = app(ApprovalPasswords::class);

        if (! $passwords->asks(ApprovalPasswords::POS_EXCHANGE_CASH_BACK, $user)) {
            return ['amount' => $amount, 'password' => null];
        }

        try {
            $password = $passwords->approverFor(ApprovalPasswords::POS_EXCHANGE_CASH_BACK, (string) ($exchange['cash_back_password'] ?? ''));
        } catch (RuntimeException $e) {
            throw CheckoutRejected::because(CheckoutRejected::EXCHANGE_CASH_BACK, $e->getMessage());
        }

        if ($password === null) {
            throw CheckoutRejected::because(CheckoutRejected::EXCHANGE_CASH_BACK, 'Giving cash back on an exchange needs a valid 4-digit Return approval or Administrator password.');
        }

        return ['amount' => $amount, 'password' => $password];
    }

    /**
     * The replacement should cover the whole return amount. Where it does not,
     * the rest is given back in cash if that was asked for and approved, for
     * exactly this amount; otherwise the sale is refused, saying how much more
     * has to be bought. Returns who approved the cash, if any was given.
     *
     * @param  array{amount: float, password: ?ApprovalPassword}|null  $cashBack
     *
     * @throws CheckoutRejected
     */
    private function settleExchangeShortfall(ReturnDoc $return, Invoice $invoice, ?array $cashBack, PosCheckoutContext $ctx, int $lineCount): ?string
    {
        $worth = round((float) $return->refund_amount, 2);
        $replacement = round((float) $invoice->net_total, 2);
        $short = max(0.0, round($worth - $replacement, 2));
        // The same cent a line the till's own total is allowed to differ by.
        $tolerance = ($ctx->expectedNetTotal !== null ? 0.01 * max(1, $lineCount) : 0.0) + 0.0001;

        if ($cashBack === null) {
            if ($short > $tolerance) {
                throw CheckoutRejected::because(
                    CheckoutRejected::VALIDATION,
                    'The replacement comes to '.number_format($replacement, 2).', so '.number_format($short, 2).' more has to be bought to cover the '
                        .number_format($worth, 2).' the returned goods are worth.',
                );
            }

            return null;
        }

        if (abs($short - $cashBack['amount']) > $tolerance) {
            throw CheckoutRejected::because(
                CheckoutRejected::EXCHANGE_CASH_BACK,
                'The cash to give back on this exchange is now '.number_format($short, 2).', not the '.number_format($cashBack['amount'], 2).' that was approved.',
            );
        }

        if ($short < 0.01) {
            return null;
        }

        if ($ctx->session === null || $ctx->overrides?->detachFromShift) {
            throw CheckoutRejected::because(CheckoutRejected::SESSION, 'Cash back on an exchange comes out of the drawer, so it needs an open till shift.');
        }

        app(PosExchange::class)->giveCashBack($return, $ctx->session, $short);

        if ($cashBack['password'] === null) {
            return $ctx->user->name;
        }

        $passwords = app(ApprovalPasswords::class);
        $passwords->markUsed($cashBack['password']);
        AuditLog::record('approval_password.used', $return, $passwords->auditContext($cashBack['password']) + [
            'purpose' => ApprovalPasswords::purposeLabel(ApprovalPasswords::POS_EXCHANGE_CASH_BACK),
            'amount' => (string) $short,
        ], $ctx->user->id, 'Approved cash back on an exchange.');

        return $cashBack['password']->user?->name;
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, array<string, mixed>>  $splits
     */
    private function post(array $header, array $lines, array $splits, PosCheckoutContext $ctx, ?float $expectedBalance = null, ?DiscountLimitCheck $check = null, ?array $exchange = null): Invoice
    {
        return DB::transaction(function () use ($header, $lines, $splits, $ctx, $expectedBalance, $check, $exchange): Invoice {
            if ($ctx->session !== null && ! $ctx->overrides?->detachFromShift) {
                try {
                    app(PosSessionService::class)->lockCashierOpen((int) $ctx->session->id);
                } catch (RuntimeException $e) {
                    throw CheckoutRejected::because(CheckoutRejected::SESSION, $e->getMessage());
                }
            }

            // The exchange's return is booked first, in this same transaction:
            // its goods are back on the shelf before the replacement is sold
            // (a size swap of the same product sells the unit just returned),
            // and a sale refused below takes the return down with it.
            $exchangeReturn = null;
            $exchangeAmount = 0.0;

            if ($exchange !== null) {
                $exchangeReturn = app(PosExchange::class)->book($exchange, (int) $ctx->branchId, $header['pos_session_id'] ?? null);
                $exchangeAmount = round((float) $exchangeReturn->refund_amount, 2);

                if (abs($exchangeAmount - (float) $exchange['amount']) > 0.01) {
                    throw CheckoutRejected::because(
                        CheckoutRejected::VALIDATION,
                        'The returned goods now give back '.number_format($exchangeAmount, 2).', not the '
                            .number_format((float) $exchange['amount'], 2).' on the bill. Remove the exchange and take the return again.',
                    );
                }

                // InvoiceService books no more of it than the replacement comes
                // to; settleExchangeShortfall() deals with the rest.
                //
                // A way of paying, like a credit note: the replacement is still
                // worth what it rang up to, and the return is how part of it
                // was paid. Never cash, so the drawer is left alone.
                $splits = [[
                    'method' => PaymentMethod::EXCHANGE,
                    'amount' => $exchangeAmount,
                    'reference' => $exchangeReturn->return_number,
                    'note' => 'Exchange: goods returned from '.$exchange['invoice_number'].' ('.$exchangeReturn->return_number.')',
                ], ...$splits];
            }

            // A quotation's sale: locked so two tills cannot both complete it.
            $quotedPrices = $header['_quoted_prices'] ?? null;
            $quotation = ! empty($header['_quotation_id'])
                ? app(QuotationService::class)->forTill((int) $header['_quotation_id'], (int) $ctx->branchId, lock: true)
                : null;
            unset($header['_quotation_id'], $header['_quoted_prices']);
            if ($quotation) {
                $header['note'] = trim(($header['note'] ?? '')."\nQuotation ".$quotation->quotation_number);
            }

            $lines = $this->withOpenedLots($lines, $ctx, $quotation ? ($quotedPrices ?? []) : null);

            // Read before a price edit on this very sale is saved to its lot.
            $check?->snapshot($lines);
            $header['discount_check'] = $check;

            $borrowedPrices = $this->applyPriceChanges($lines, $ctx, $quotation !== null);

            // The gift vouchers this sale issues, locked so that two tills
            // cannot both sell the same one; each line names its voucher.
            $gifts = [];
            foreach ($lines as $index => $line) {
                if (filled($line['gift_voucher_code'] ?? null)) {
                    try {
                        $voucher = app(VoucherService::class)->giftForIssue($line['gift_voucher_code'], (int) $ctx->branchId, lock: true);
                    } catch (RuntimeException $e) {
                        throw CheckoutRejected::because(CheckoutRejected::VOUCHER, $e->getMessage());
                    }
                    $lines[$index]['voucher_id'] = $voucher->id;
                    $gifts[] = [$voucher, (float) $line['unit_price'], $line['gift_voucher_terms'] ?? null];
                }
            }

            $invoice = $quotation
                ? app(InvoiceService::class)->createForQuotation($header, $lines, $quotedPrices ?? [], $splits, confirmShortfall: true)
                : app(InvoiceService::class)->create(
                    header: $header,
                    lines: $lines,
                    splits: $splits,
                    confirmShortfall: true,
                );
            $this->restoreLotPrices($borrowedPrices);
            $check?->spend($invoice);

            foreach ($gifts as [$voucher, $price, $terms]) {
                try {
                    app(VoucherService::class)->issueGift($voucher, $price, $invoice, $terms);
                } catch (RuntimeException $e) {
                    throw CheckoutRejected::because(CheckoutRejected::VOUCHER, $e->getMessage());
                }
            }

            if ($quotation) {
                app(QuotationService::class)->markInvoiced($quotation, $invoice);
            }

            if ($exchangeReturn !== null) {
                $approver = $this->settleExchangeShortfall($exchangeReturn, $invoice->refresh(), $exchange['_cash_back'] ?? null, $ctx, count($lines));
                app(PosExchange::class)->link($exchangeReturn, $invoice, $exchangeAmount, $approver);
            }

            $employeeRecordIds = $header['employee_record_ids'];
            $contributorCount = count($employeeRecordIds);
            // The commission rate in force now stays with the sale, so a later
            // change in Master Control never alters what this sale earned.
            $commissionRate = $employeeRecordIds === [] ? null : app(PosSettings::class)->employeeCommissionRate();
            $invoice->employees()->attach(collect($employeeRecordIds)->mapWithKeys(fn (int $id): array => [
                $id => ['tenant_id' => $invoice->tenant_id, 'contributor_count' => $contributorCount, 'commission_rate' => $commissionRate],
            ])->all());

            // The customer left with a receipt saying what they paid and what
            // (if anything) they still owe. If the server would book something
            // else — a credit note spent elsewhere in the meantime, say — the
            // sale is refused here, inside the transaction, so nothing is kept.
            if ($expectedBalance !== null) {
                $balance = round((float) $invoice->refresh()->balance, 2);
                $tolerance = 0.01 * max(1, count($lines));

                if (abs($balance - round($expectedBalance, 2)) > $tolerance + 0.0001) {
                    throw new CheckoutRejected(
                        [$balance > $expectedBalance
                            ? 'The receipt shows '.number_format($expectedBalance, 2).' left owing, but the customer\'s credit notes or credit now cover less, so '.number_format($balance, 2).' would be owing.'
                            : 'The receipt shows '.number_format($expectedBalance, 2).' left owing, but the server would leave '.number_format($balance, 2).'.'],
                        CheckoutRejected::CREDIT,
                        ['server_balance' => $balance, 'expected_balance' => round($expectedBalance, 2)],
                    );
                }
            }

            return $invoice;
        });
    }

    /**
     * Where the workspace sells into negative stock, opens a lot for each
     * product on the sale that has never had one at this branch, priced from
     * its supplier prices ({@see NegativeStockLots}), and points the product's
     * lines at it. Done first, so the discount check reads that lot's price
     * levels and a price edit has a lot to be saved to, as for any other sale.
     *
     * A quotation's sale (`$quotedPrices` not null) always sells into
     * negative stock; a product with no supplier price either goes on sale at
     * the price the quotation agreed for it.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int|string, float>|null  $quotedPrices
     * @return array<int, array<string, mixed>>
     */
    private function withOpenedLots(array $lines, PosCheckoutContext $ctx, ?array $quotedPrices = null): array
    {
        if ($quotedPrices === null && ! app(PosSettings::class)->allowNegativeStock()) {
            return $lines;
        }

        $isGoods = fn (array $line): bool => ! empty($line['product_id'])
            && empty($line['product_bundle_id']) && empty($line['_bundle_id']) && empty($line['is_unlisted']);

        $productIds = [];
        $quotedPriceOf = [];
        foreach ($lines as $key => $line) {
            if ($isGoods($line) && empty($line['batch_id'])) {
                $productIds[] = (int) $line['product_id'];
                if (isset($quotedPrices[$key])) {
                    $quotedPriceOf[(int) $line['product_id']] ??= (float) $quotedPrices[$key];
                }
            }
        }

        $negativeStockLots = app(NegativeStockLots::class);
        $opened = [];
        foreach ($negativeStockLots->productsWithoutLots($productIds, $ctx->branchId) as $productId) {
            $lot = $negativeStockLots->lotFor($productId, $ctx->branchId, open: true, fallbackPrice: $quotedPriceOf[$productId] ?? null);

            if ($lot?->exists && $lot->isActive()) {
                $opened[$productId] = (int) $lot->id;
            }
        }

        if ($opened === []) {
            return $lines;
        }

        return array_map(function (array $line) use ($opened, $isGoods): array {
            if ($isGoods($line) && empty($line['batch_id']) && isset($opened[(int) $line['product_id']])) {
                $line['batch_id'] = $opened[(int) $line['product_id']];
            }

            return $line;
        }, $lines);
    }

    /**
     * Save explicit POS price edits in the same transaction as the invoice.
     * InvoiceService will then read the new lot price as its authority; a
     * failed checkout rolls the price change back with the sale.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function applyPriceChanges(array $lines, PosCheckoutContext $ctx, bool $forQuotation = false): array
    {
        $changes = [];
        // Lots a "this sale only" price borrowed: their own price and limit, put back once the sale is posted.
        $restore = [];
        $allowNegativeStock = $forQuotation || app(PosSettings::class)->allowNegativeStock();

        foreach ($lines as $line) {
            if (empty($line['_pos_price_override'])) {
                continue;
            }

            if (! $ctx->user->hasPermissionTo('pos.edit_price')) {
                throw CheckoutRejected::because(CheckoutRejected::PERMISSION, 'You do not have permission to edit POS unit prices.');
            }

            $passwords = app(ApprovalPasswords::class);
            if ($passwords->enabled()) {
                try {
                    $approver = $passwords->approverFor(
                        ApprovalPasswords::POS_PRICE_CHANGE,
                        (string) ($line['price_approval_password'] ?? ''),
                    );
                } catch (RuntimeException $exception) {
                    throw CheckoutRejected::because(CheckoutRejected::PRICE_CHANGE_APPROVAL, $exception->getMessage());
                }

                if ($approver === null) {
                    throw CheckoutRejected::because(CheckoutRejected::PRICE_CHANGE_APPROVAL, 'Enter a valid 4-digit Price Change approval password.');
                }

                $passwords->markUsed($approver);
                AuditLog::record('approval_password.used', null, $passwords->auditContext($approver) + [
                    'purpose' => ApprovalPasswords::purposeLabel(ApprovalPasswords::POS_PRICE_CHANGE),
                ], $ctx->user->id, 'Approved a POS unit price change.');
            }

            $productId = (int) ($line['product_id'] ?? 0);
            $submittedPrice = (float) ($line['unit_price'] ?? 0);
            $price = round($submittedPrice, 2);
            if ($productId <= 0 || $price < 0.01 || $price > 99999999.99 || abs($submittedPrice - $price) >= 0.0001) {
                throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'A product price must be between 0.01 and 99,999,999.99.');
            }

            $product = Product::find($productId);
            if (! $product) {
                throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'The product for a price edit no longer exists.');
            }

            $batchId = (int) ($line['batch_id'] ?? 0);
            if ($product->is_batch_tracked && $batchId <= 0) {
                throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'Select a batch before editing its price.');
            }

            $saleOnly = ! empty($line['_pos_price_sale_only']);
            $key = ($product->is_batch_tracked ? "batch:{$batchId}" : "product:{$productId}").($saleOnly ? ':sale' : '');
            if (isset($changes[$key])) {
                if (abs($changes[$key]['price'] - $price) >= 0.005) {
                    throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'The same product or batch has conflicting prices in this cart.');
                }

                continue;
            }

            $lots = StockBatch::withoutGlobalScope(BranchScope::class)
                ->where('branch_id', $ctx->branchId)
                ->where('product_id', $productId)
                ->active()
                ->when($product->is_batch_tracked, fn ($query) => $query->whereKey($batchId))
                ->lockForUpdate()
                ->get();

            if ($lots->isEmpty() || (! $allowNegativeStock && $lots->sum('available_quantity') <= 0)
                || ($product->is_batch_tracked && $lots->count() !== 1)) {
                throw CheckoutRejected::because(CheckoutRejected::VALIDATION, 'The selected stock batch is not available at this branch.');
            }

            $changes[$key] = compact('product', 'lots', 'price', 'saleOnly');
        }

        $limits = app(DiscountLimits::class);

        foreach ($changes as $key => $change) {
            $previous = $change['lots']->first()->sale_price;
            $levels = $limits->enabled() ? $limits->forLots($change['lots']) : [];
            $updated = 0;

            foreach ($change['lots'] as $lot) {
                if (abs((float) $lot->sale_price - $change['price']) < 0.005) {
                    continue;
                }

                // A lowered price keeps the limit it had. Worked out again from
                // the lower price it would come down too, and a cashier could
                // walk a price to its minimum one sale at a time.
                $limit = ($levels[$lot->id] ?? null)?->limit;
                $keep = $limit !== null && $lot->discount_limit_price === null && $change['price'] < (float) $lot->sale_price
                    ? ['discount_limit_price' => $limit]
                    : [];

                if ($change['saleOnly']) {
                    $restore[$lot->id] ??= ['sale_price' => $lot->sale_price, 'discount_limit_price' => $lot->discount_limit_price, 'updated_by' => $lot->updated_by];
                }

                $lot->update(['sale_price' => $change['price'], 'updated_by' => $ctx->user->id] + $keep);
                $updated++;
            }

            if ($updated > 0 && ! $change['saleOnly']) {
                AuditLog::record('product.price_updated', $change['product'], [
                    'name' => $change['product']->name,
                    'code' => $change['product']->sku,
                    'from' => $previous,
                    'to' => $change['price'],
                    'branch_id' => $ctx->branchId,
                    'batch_id' => str_starts_with($key, 'batch:') ? $change['lots']->first()->id : null,
                    'lots_repriced' => $updated,
                    'source' => 'pos_checkout',
                ], actorId: $ctx->user->id);
            }
        }

        return $restore;
    }

    /** @param array<int, array<string, mixed>> $restore */
    private function restoreLotPrices(array $restore): void
    {
        foreach ($restore as $lotId => $original) {
            StockBatch::withoutGlobalScope(BranchScope::class)->whereKey($lotId)->update($original);
        }
    }

    /**
     * Posts a sale whose authoritative total is not the one the customer
     * paid, at exactly what the customer paid.
     *
     *  - System dearer than the receipt: the gap is given as a discount on the
     *    invoice (labelled in its note) — the customer was told that price.
     *  - System cheaper than the receipt: the customer was overcharged. The
     *    tender is cut back to what the invoice owes; the cash part of the
     *    difference is put into the drawer as a cash-in so the shift still
     *    balances, and the note says it must be returned or credited.
     *
     * Only reachable with ResolutionOverrides::honourReceiptTotal, i.e. a
     * manager explicitly choosing it for one refused sale.
     *
     * @param  array<string, mixed>  $header
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, array<string, mixed>>  $splits
     */
    private function postHonouringReceiptTotal(CheckoutRejected $e, array $header, array $lines, array $splits, PosCheckoutContext $ctx, ?float $expectedBalance = null): Invoice
    {
        $server = (float) ($e->context['server_total'] ?? 0);
        $expected = (float) ($e->context['expected_total'] ?? 0);
        $difference = round($server - $expected, 2);

        unset($header['expected_net_total']);

        $reference = $ctx->offlineReference ?? 'offline sale';
        $overcharge = 0.0;
        $overchargeInCash = 0.0;

        if ($difference > 0) {
            $header['discount'] = (float) ($header['discount'] ?? 0) + $difference;
            $header['note'] = trim(($header['note'] ?? '')."\nPrice adjustment of {$difference} applied so the invoice matches the receipt issued ({$reference}).");
        } else {
            $overcharge = abs($difference);
            [$splits, $overchargeInCash] = $this->cutSplits($splits, $overcharge);
            $header['note'] = trim(($header['note'] ?? '')."\nThe customer was charged {$overcharge} more than the system price ({$reference}); return or credit it.");
        }

        $invoice = $this->post($header, $lines, $splits, $ctx, $expectedBalance);

        if ($overchargeInCash > 0.001 && $ctx->session?->isOpen() && ! $ctx->overrides?->detachFromShift) {
            app(CashMovementService::class)->cashIn(
                $ctx->session,
                round($overchargeInCash, 2),
                "Price difference on {$invoice->invoice_number} ({$reference}) — return or credit to customer",
            );
        }

        return $invoice;
    }

    /**
     * Takes `$amount` off the end of the tender, last split first, and reports
     * how much of it came out of cash splits.
     *
     * @param  array<int, array<string, mixed>>  $splits
     * @return array{0: array<int, array<string, mixed>>, 1: float}
     */
    private function cutSplits(array $splits, float $amount): array
    {
        $left = $amount;
        $fromCash = 0.0;

        for ($i = count($splits) - 1; $i >= 0 && $left > 0.001; $i--) {
            $take = min((float) $splits[$i]['amount'], $left);
            $splits[$i]['amount'] = round((float) $splits[$i]['amount'] - $take, 2);
            $left = round($left - $take, 2);

            if (($splits[$i]['method'] ?? null) === PaymentMethod::CASH) {
                $fromCash += $take;
            }
        }

        return [array_values(array_filter($splits, fn (array $s): bool => (float) $s['amount'] > 0.001)), $fromCash];
    }

    /**
     * Applies the manager's per-line lot and serial choices (by cart line
     * position) on top of what the cashier rang up.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function withResolverChoices(array $items, ?ResolutionOverrides $overrides): array
    {
        if ($overrides === null) {
            return $items;
        }

        foreach ($overrides->lotByLine as $index => $batchId) {
            if (isset($items[$index])) {
                $items[$index]['batch_id'] = (int) $batchId;
            }
        }

        foreach ($overrides->serialsByLine as $index => $serialIds) {
            if (isset($items[$index])) {
                $items[$index]['serial_ids'] = array_values(array_map('intval', $serialIds));
            }
        }

        return $items;
    }

    /**
     * One cart line in the shape InvoiceService::create() takes.
     *
     * @param  array<string, mixed>  $item
     * @param  array<int, string>  $productNames
     * @return array<string, mixed>
     */
    private function buildLine(array $item, bool $vatEnabled, array $productNames): array
    {
        if (! empty($item['bundle_id'])) {
            return [
                'product_bundle_id' => (int) $item['bundle_id'],
                'quantity' => (float) $item['quantity'],
                'unit_price' => (float) $item['price'],
                'vat_rate' => 0,
                'vat_amount' => 0,
                'line_total' => (float) $item['price'] * (float) $item['quantity'],
            ];
        }

        $vatRate = $vatEnabled ? (float) ($item['vat_rate'] ?? 0) : 0.0;

        // A gift voucher sold at its value: no product, no stock, no VAT and
        // no discount. The line names the voucher (post()).
        if (filled($item['gift_voucher_code'] ?? null)) {
            $code = VoucherService::normaliseCode($item['gift_voucher_code']);

            return [
                'is_unlisted' => false,
                'gift_voucher_code' => $code,
                // As confirmed at the till (VoucherService::settleGiftTerms()).
                'gift_voucher_terms' => is_array($item['gift_voucher_terms'] ?? null) ? $item['gift_voucher_terms'] : null,
                'product_name' => 'Gift Voucher '.$code,
                'quantity' => 1.0,
                'unit_price' => (float) ($item['price'] ?? 0),
                'vat_rate' => 0.0,
                'vat_amount' => 0.0,
                'line_total' => (float) ($item['price'] ?? 0),
                'discount_type' => null,
                'discount_value' => 0.0,
            ];
        }

        // An unlisted line carries no product, so it skips repricing,
        // lot resolution, serials, deals and every stock write —
        // InvoiceService::sellLine() already sells a product-less line
        // as free-form. All it needs is what the operator typed.
        if (! empty($item['is_unlisted'])) {
            $unlistedPrice = (float) ($item['price'] ?? 0);
            $unlistedQty = (float) $item['quantity'];

            return [
                'is_unlisted' => true,
                'product_name' => trim((string) ($item['name'] ?? '')) ?: 'Unlisted item',
                'unit_id' => ! empty($item['unit_id']) ? (int) $item['unit_id'] : null,
                // Passed through as sent: InvoiceService::sellLine() is the one
                // place they are checked and stored.
                'main_category_id' => $item['main_category_id'] ?? null,
                'sub_category_id' => $item['sub_category_id'] ?? null,
                'unlisted_item_code_id' => $item['unlisted_item_code_id'] ?? null,
                'quantity' => $unlistedQty,
                'unit_price' => $unlistedPrice,
                'vat_rate' => $vatRate,
                'vat_amount' => $unlistedPrice * $unlistedQty * ($vatRate / 100),
                'line_total' => $unlistedPrice * $unlistedQty,
                'discount_type' => $item['discount_type'] ?? null,
                'discount_value' => (float) ($item['discount_value'] ?? 0),
            ];
        }

        return [
            'product_id' => (int) $item['product_id'],
            'product_name' => $item['name'] ?? $productNames[(int) ($item['product_id'] ?? 0)] ?? 'Unknown',
            'quantity' => (float) $item['quantity'],
            'unit_price' => (float) $item['price'],
            'vat_rate' => $vatRate,
            'vat_amount' => (float) $item['price'] * (float) $item['quantity'] * ($vatRate / 100),
            'line_total' => (float) $item['price'] * (float) $item['quantity'],
            '_pos_price_override' => ! empty($item['price_override']),
            '_pos_price_sale_only' => ! empty($item['price_override']) && ! empty($item['price_sale_only']),
            'price_approval_password' => $item['price_approval_password'] ?? null,
            'batch_id' => isset($item['batch_id']) ? (int) $item['batch_id'] : null,
            'serial_ids' => $item['serial_ids'] ?? null,
            'discount_type' => $item['discount_type'] ?? null,
            'discount_value' => (float) ($item['discount_value'] ?? 0),
        ];
    }

    /**
     * What a line's own discount and live deal take off it — an estimate for
     * the credit cap, never the booked figure.
     *
     * @param  array<string, mixed>  $item
     * @param  array<int, Deal>  $dealsByProduct
     */
    private function lineDiscountEstimate(array $item, array $dealsByProduct): float
    {
        if (! empty($item['bundle_id'])) {
            return 0.0;
        }

        $gross = (float) $item['price'] * (float) $item['quantity'];
        $type = $item['discount_type'] ?? null;
        $value = (float) ($item['discount_value'] ?? 0);
        $estimate = 0.0;

        if ($type && $value > 0 && $gross > 0) {
            $amount = $type === 'percentage' ? $gross * ($value / 100) : $value * (float) $item['quantity'];
            $estimate += min(max($amount, 0), $gross);
        }

        $deal = $dealsByProduct[(int) ($item['product_id'] ?? 0)] ?? null;
        if ($deal) {
            $estimate += app(DealService::class)->computeDiscount($deal, $gross, (float) $item['quantity']);
        }

        return $estimate;
    }

    /**
     * Custom-method "required field" rules, checked against one pre-fetched
     * method map instead of a query per split.
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertPaymentMethodFields(array $payload): void
    {
        if (empty($payload['payments'])) {
            return;
        }

        $methodCodes = collect($payload['payments'])->pluck('method')->filter()->unique()->values()->all();
        $methodsByCode = PaymentMethod::whereIn('code', $methodCodes)->where('is_active', true)->get()->keyBy('code');

        foreach ($payload['payments'] as $payment) {
            $code = $payment['method'] ?? '';
            $method = $methodsByCode->get($code);

            if (! $method) {
                continue;
            }

            if (! in_array($code, PaymentMethod::BUILT_IN, true) && $method->fields) {
                foreach ($method->fields as $field) {
                    if (empty($field['required'])) {
                        continue;
                    }
                    $value = ($payment['custom_fields'] ?? [])[$field['key']] ?? null;
                    if ($value === null || trim((string) $value) === '') {
                        throw CheckoutRejected::because(CheckoutRejected::VALIDATION, "\"{$field['label']}\" is required for {$method->name}.");
                    }
                }
            }

            if ($method->requires_reference && trim((string) ($payment['reference'] ?? '')) === '') {
                throw CheckoutRejected::because(CheckoutRejected::VALIDATION, "A reference is required for {$method->name}.");
            }

            if ($method->requires_cheque_fields) {
                foreach (['cheque_number' => 'Cheque number', 'cheque_bank' => 'Bank', 'cheque_date' => 'Cheque date'] as $key => $label) {
                    if (trim((string) ($payment[$key] ?? '')) === '') {
                        throw CheckoutRejected::because(CheckoutRejected::VALIDATION, "{$label} is required for {$method->name}.");
                    }
                }
            }
        }
    }

    /**
     * Every card tender names a card machine of this branch, once the branch
     * has any (CardMachineService::machineForPayment()). With none set up, a
     * card is taken exactly as before.
     *
     * Card machine selection is now mandatory for all card payments when the
     * branch has active card machines, including queued sales.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws CheckoutRejected
     */
    private function assertCardMachines(array $payload, PosCheckoutContext $ctx): void
    {
        $machines = app(CardMachineService::class);

        foreach ($payload['payments'] ?? [] as $payment) {
            if (($payment['method'] ?? null) !== PaymentMethod::CARD) {
                continue;
            }

            try {
                $machines->machineForPayment($payment['card_machine_id'] ?? null, $ctx->branchId, required: true);
            } catch (RuntimeException $e) {
                throw CheckoutRejected::because(CheckoutRejected::VALIDATION, $e->getMessage());
            }
        }
    }

    private function taInvoiceStatus(array $payload): bool
    {
        $cardPayments = collect($payload['payments'] ?? [])->filter(
            fn (array $payment): bool => ($payment['method'] ?? null) === PaymentMethod::CARD
                && (float) ($payment['amount'] ?? 0) > 0.001,
        );

        if ($cardPayments->isEmpty()) {
            return (bool) ($payload['is_ta_invoice'] ?? false);
        }

        $machineIds = $cardPayments->pluck('card_machine_id')
            ->filter(fn ($id): bool => filled($id) && (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all();

        return $machineIds !== [] && CardMachine::withoutGlobalScope(BranchScope::class)
            ->whereKey($machineIds)
            ->where('is_ta_machine', true)
            ->exists();
    }

    /**
     * A bill that sells gift vouchers sells nothing else, and sells them at
     * their full value: one of each voucher, not yet issued, good at this
     * branch, no discount of any kind. True when the bill sells any.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws CheckoutRejected
     */
    private function assertGiftVoucherLines(array $payload, PosCheckoutContext $ctx): bool
    {
        $items = $payload['items'] ?? [];
        $gifts = array_values(array_filter($items, fn (array $item): bool => filled($item['gift_voucher_code'] ?? null)));

        if ($gifts === []) {
            return false;
        }

        $refuse = fn (string $message) => throw CheckoutRejected::because(CheckoutRejected::VALIDATION, $message);

        if (count($gifts) !== count($items)) {
            $refuse('A gift voucher is sold on a bill of its own. Ring the other items up on a separate bill.');
        }

        $codes = array_map(fn (array $item): string => (string) VoucherService::normaliseCode($item['gift_voucher_code']), $gifts);
        if (count(array_unique($codes)) !== count($codes)) {
            $refuse('The same gift voucher is on this bill twice.');
        }

        foreach ($gifts as $index => $item) {
            if (abs((float) $item['quantity'] - 1) > 0.0001) {
                $refuse("Gift voucher {$codes[$index]} is sold one at a time.");
            }
            if ((float) ($item['price'] ?? 0) < 0.01) {
                $refuse("Enter the amount of gift voucher {$codes[$index]}.");
            }
            if (! empty($item['discount_type']) && (float) ($item['discount_value'] ?? 0) > 0) {
                $refuse("Gift voucher {$codes[$index]} is sold at its full value, without a discount.");
            }
        }

        if ((float) ($payload['discount'] ?? 0) > 0
            || collect($payload['voucher_codes'] ?? [])->filter(fn ($code) => trim((string) $code) !== '')->isNotEmpty()
            || (float) ($payload['redeem_points'] ?? 0) > 0
            || ! empty($payload['exchange']) || ! empty($payload['quotation_id'])) {
            $refuse('A gift voucher is sold at its full value: take the discount, voucher, points or exchange off this bill.');
        }

        foreach ($codes as $index => $code) {
            try {
                $voucher = app(VoucherService::class)->giftForIssue($code, $ctx->branchId);
                $terms = $gifts[$index]['gift_voucher_terms'] ?? null;
                app(VoucherService::class)->settleGiftTerms($voucher, (float) $gifts[$index]['price'], is_array($terms) ? $terms : null);
            } catch (RuntimeException $e) {
                throw CheckoutRejected::because(CheckoutRejected::VOUCHER, $e->getMessage());
            }
        }

        return true;
    }

    /**
     * Whether the payload claims any unlisted line. Used to enforce the master
     * switch on both write paths: the terminal never renders the control while
     * the feature is off, but a crafted payload must be refused too — the same
     * rule the voucher and loyalty switches follow.
     *
     * @param  array<string, mixed>  $payload
     */
    public function hasUnlistedLine(array $payload): bool
    {
        foreach ($payload['items'] ?? [] as $item) {
            // A gift voucher rides as a product-less line, but it is not an
            // unlisted item.
            if (! empty($item['is_unlisted']) && blank($item['gift_voucher_code'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The per-type discount permission errors in a checkout or hold payload.
     *
     * Every way a payload can carry a discount is gated by its own
     * permission, so a user with only the line-discount grant can discount
     * lines but never the whole cart, apply a voucher, or redeem loyalty
     * points. Automatic discounts (deals, cart-value rules, bundle pricing)
     * are not checked here — they come from the configured promotions
     * catalog, not from anything in the payload.
     *
     * Shared with Pos::holdSale() so a discount a user cannot apply at
     * checkout can also never be parked on a held sale.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, string>
     */
    public function discountPermissionErrors(array $payload, PosCheckoutContext $ctx): array
    {
        return $this->discountErrorsFor($payload, $ctx->user);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, string>
     */
    public function discountErrorsFor(array $payload, User $user): array
    {
        $errors = [];

        $hasCartDiscount = (float) ($payload['discount'] ?? 0) > 0
            || (float) ($payload['discount_value'] ?? 0) > 0;

        if ($hasCartDiscount && ! $user->hasPermissionTo('pos.cart_discount')) {
            $errors[] = 'You do not have permission to apply a cart (invoice) discount.';
        }

        // An unlisted line is priced by whoever types it - there is no list
        // price to protect, and "500 less 50" is the same sale as "450" - so
        // its discount asks for no line-discount grant. A gift voucher rides
        // as an unlisted line too, but carries no discount at all.
        $lineDiscounts = collect($payload['items'] ?? [])
            ->filter(fn ($item) => is_array($item) && (float) ($item['discount_value'] ?? 0) > 0)
            ->reject(fn (array $item): bool => ! empty($item['is_unlisted']) && blank($item['gift_voucher_code'] ?? null));

        // The Max. Cashier Discount the till takes off by itself is the
        // business's own price, not the cashier's choice.
        if ($lineDiscounts->isNotEmpty() && ! $user->hasPermissionTo('pos.line_discount')
            && ! $this->onlyMaxCashierDiscounts($lineDiscounts->all())) {
            $errors[] = 'You do not have permission to apply a line-item discount.';
        }

        $hasVoucher = collect($payload['voucher_codes'] ?? [])
            ->filter(fn ($code) => trim((string) $code) !== '')
            ->isNotEmpty();

        if ($hasVoucher && ! $user->hasPermissionTo('pos.voucher')) {
            $errors[] = 'You do not have permission to apply a voucher.';
        }

        if ((float) ($payload['redeem_points'] ?? 0) > 0 && ! $user->hasPermissionTo('pos.loyalty_redeem')) {
            $errors[] = 'You do not have permission to redeem loyalty points.';
        }

        return $errors;
    }

    /**
     * Whether every one of these discounted lines takes no more off each unit
     * than its lot's Max. Cashier Discount ({@see CashierMaxDiscount}).
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function onlyMaxCashierDiscounts(array $items): bool
    {
        $lotIds = array_values(array_unique(array_map(fn (array $item): int => (int) ($item['batch_id'] ?? 0), $items)));

        if (in_array(0, $lotIds, true)) {
            return false;
        }

        $lots = StockBatch::query()->withoutGlobalScope(BranchScope::class)->whereKey($lotIds)->get();
        $allowed = app(CashierMaxDiscount::class)->forLots($lots);
        $prices = $lots->mapWithKeys(fn (StockBatch $lot): array => [$lot->id => (float) $lot->sale_price]);

        foreach ($items as $item) {
            $lotId = (int) $item['batch_id'];

            if (! isset($allowed[$lotId]) || filled($item['bundle_id'] ?? null)) {
                return false;
            }

            $value = (float) $item['discount_value'];
            $each = ($item['discount_type'] ?? null) === 'percentage'
                ? (float) ($item['price'] ?? $prices[$lotId] ?? 0) * $value / 100
                : $value;

            if ($each > $allowed[$lotId] + 0.005) {
                return false;
            }
        }

        return true;
    }
}
