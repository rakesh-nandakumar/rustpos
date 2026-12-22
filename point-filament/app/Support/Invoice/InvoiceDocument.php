<?php

namespace App\Support\Invoice;

use App\Models\Lookups\LoyaltyTransactionType;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\Invoice;
use App\Models\Scopes\BranchScope;
use App\Services\InvoiceService;
use App\Services\PosSettings;
use Throwable;

/**
 * A printable invoice, normalised into one shape that both paper layouts and
 * both call sites (the Master Control live preview and the real tenant-side
 * print) render from. Preview and print cannot drift because there is exactly
 * one builder and one pair of blades.
 *
 * Money is NOT recomputed here. Every figure is read from the persisted
 * invoice, because {@see InvoiceService} owns the arithmetic and
 * has one deliberate asymmetry a re-derivation would silently "fix": VAT is
 * charged on the line total after line discounts, but invoice-level discount
 * (header + voucher + loyalty) is subtracted after VAT is already fixed. A
 * print that recalculated tax on the net would disagree with the ledger.
 */
final class InvoiceDocument
{
    public function __construct(
        public readonly InvoiceBusiness $business,
        public readonly string $number,
        public readonly ?string $physicalReference,
        public readonly string $issuedAt,
        public readonly array $customer,
        public readonly array $meta,
        public readonly array $lines,
        public readonly array $vatBreakdown,
        public readonly array $discountBreakdown,
        public readonly array $payments,
        public readonly float $grossSubtotal,
        public readonly float $lineDiscountTotal,
        public readonly float $invoiceDiscountTotal,
        public readonly float $vatTotal,
        public readonly float $netTotal,
        public readonly float $paidAmount,
        public readonly float $balance,
        // POS cash overpayment snapshots: what the customer actually handed
        // over (tendered) and what was returned from the drawer (change). Null
        // for exact payments and for overpayments converted to store credit —
        // only a genuine cash-overpayment sale carries both.
        public readonly ?float $tenderedAmount,
        public readonly ?float $changeAmount,
        public readonly string $currencySymbol,
        public readonly ?string $note,
        public readonly bool $isSample = false,
        public readonly ?string $paymentStatus = null,
        public readonly ?string $orderStatus = null,
        public readonly ?string $amendedFrom = null,
        public readonly ?array $loyalty = null,
        public readonly ?array $employees = null,
        // A till exchange (App\Services\Returns\PosExchange): the sale the
        // goods came back from, what came back, the credit it gave, and what
        // was left to pay. Null for every other invoice.
        public readonly ?array $exchange = null,
    ) {}

    /**
     * Build from a persisted invoice. Relations are eager-loaded by the caller;
     * anything missing degrades to a blank line rather than throwing, because a
     * print must never be the thing that fails at the counter.
     */
    public static function fromInvoice(Invoice $invoice, InvoiceBusiness $business, string $currencySymbol = 'Rs.'): self
    {
        $lines = [];

        foreach ($invoice->items as $item) {
            $lines[] = InvoiceDocumentLine::fromItem($item);
        }

        $grossSubtotal = (float) $invoice->subtotal;
        $lineDiscountTotal = 0.0;
        foreach ($lines as $line) {
            $lineDiscountTotal += $line->discountAmount;
        }

        // `invoices.discount` is the sum of line + header + voucher + loyalty
        // discounting. The line portion is already shown per row, so the
        // summary block only carries the remainder.
        $invoiceDiscountTotal = round((float) $invoice->discount - $lineDiscountTotal, 2);

        return new self(
            business: $business,
            number: (string) $invoice->invoice_number,
            physicalReference: $invoice->physical_reference,
            issuedAt: self::issuedAt($invoice),
            customer: self::customerBlock($invoice),
            meta: self::metaBlock($invoice),
            lines: $lines,
            vatBreakdown: self::vatBreakdown($lines),
            discountBreakdown: self::discountBreakdown($invoice, $invoiceDiscountTotal),
            payments: self::payments($invoice),
            grossSubtotal: $grossSubtotal,
            lineDiscountTotal: round($lineDiscountTotal, 2),
            invoiceDiscountTotal: max(0, $invoiceDiscountTotal),
            vatTotal: (float) $invoice->vat_total,
            netTotal: (float) $invoice->net_total,
            paidAmount: (float) $invoice->paid_amount,
            balance: (float) $invoice->balance,
            tenderedAmount: $invoice->tendered_amount !== null ? (float) $invoice->tendered_amount : null,
            changeAmount: $invoice->change_amount !== null ? (float) $invoice->change_amount : null,
            currencySymbol: $currencySymbol,
            note: $invoice->note,
            paymentStatus: $invoice->paymentStatus?->name,
            orderStatus: $invoice->orderStatus?->name,
            amendedFrom: $invoice->amendedFrom?->invoice_number,
            loyalty: self::loyaltyBlock($invoice),
            employees: self::employeeBlock($invoice),
            exchange: self::exchangeBlock($invoice, $lines),
        );
    }

    /**
     * The exchange this sale was paid towards, if it was one: read from the
     * return the checkout booked with it (returns.exchange_invoice_id).
     *
     * @param  array<int, InvoiceDocumentLine>  $lines  the replacement goods
     * @return array{originalInvoice: ?string, returnNumber: string, returned: array<int, array{name: string, quantity: float}>, replacement: array<int, array{name: string, quantity: float}>, amount: float, replacementTotal: float, payable: float, cashBack: float}|null
     */
    private static function exchangeBlock(Invoice $invoice, array $lines): ?array
    {
        if (! $invoice->exists) {
            return null;
        }

        try {
            $return = ReturnDoc::query()
                ->withoutGlobalScope(BranchScope::class)
                ->with(['items.invoiceItem:id,invoice_id,product_name', 'items.product:id,name', 'items.invoice:id,invoice_number'])
                ->where('exchange_invoice_id', $invoice->id)
                ->first();
        } catch (Throwable) {
            // A print must never be the thing that fails at the counter.
            return null;
        }

        if ($return === null) {
            return null;
        }

        $amount = round((float) $return->refund_amount, 2);
        $replacementTotal = round((float) $invoice->net_total, 2);

        return [
            'originalInvoice' => $return->items->first()?->invoice?->invoice_number,
            'returnNumber' => (string) $return->return_number,
            'returned' => $return->items->map(fn ($item): array => [
                'name' => (string) ($item->invoiceItem?->product_name ?: ($item->product?->name ?? 'Item')),
                'quantity' => (float) $item->quantity,
            ])->values()->all(),
            'replacement' => array_map(fn (InvoiceDocumentLine $line): array => [
                'name' => $line->name,
                'quantity' => $line->quantity,
            ], $lines),
            'amount' => $amount,
            'replacementTotal' => $replacementTotal,
            'payable' => round(max(0, $replacementTotal - $amount), 2),
            // What the replacement did not cover, given back in cash.
            'cashBack' => round((float) $return->exchange_cash_back, 2),
        ];
    }

    /** Quantity as printed: no trailing zeros ("2", "1.5"). */
    public static function quantityText(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
    }

    /**
     * When the invoice was issued, as printed. A legacy invoice keyed in
     * without a time is stored at the start of its day, so it prints the date
     * alone rather than a made-up "00:00".
     */
    public static function issuedAt(Invoice $invoice): string
    {
        $at = $invoice->created_at;

        if ($at === null) {
            return '';
        }

        if ($invoice->is_legacy && $at->format('H:i:s') === '00:00:00') {
            return $at->format('d/m/Y');
        }

        return $at->format('d/m/Y H:i');
    }

    /** @return array<string, string|null> */
    private static function customerBlock(Invoice $invoice): array
    {
        $customer = $invoice->customer;

        if ($customer === null) {
            return ['name' => 'Walk-in customer', 'isRegistered' => false];
        }

        $address = implode(', ', array_filter([
            $customer->street_line1,
            $customer->street_line2,
            $customer->city?->name ?? $customer->legacy_city,
        ], fn ($v): bool => filled($v)));

        return [
            'name' => $customer->business_name,
            'phone' => $customer->phone,
            'email' => $customer->email,
            'nic' => $customer->nic,
            'address' => $address === '' ? null : $address,
            'deliveryAddress' => $invoice->deliveryAddress?->street_line1,
            'isRegistered' => true,
        ];
    }

    /** @return array<string, string|null> */
    private static function metaBlock(Invoice $invoice): array
    {
        return [
            'branch' => $invoice->branch?->name,
            'branchAddress' => $invoice->branch?->address,
            'branchPhone' => $invoice->branch?->phone,
            'channel' => $invoice->channel,
            'till' => $invoice->till?->name,
            'rep' => $invoice->rep?->name,
            // Only a sale that reached the server late carries these: the
            // customer was handed a provisional receipt quoting the reference
            // (OFF-…), and `issuedAt` is when it was posted, not when it was
            // sold — so the real moment is printed beside it.
            'offlineReference' => $invoice->offline_reference,
            'offlineSoldAt' => $invoice->offline_sold_at?->format('d/m/Y H:i'),
        ];
    }

    /**
     * Tax grouped by rate — a legal requirement on a VAT invoice where more
     * than one rate appears, and this schema allows exactly that (rate is
     * per-product).
     *
     * @param  list<InvoiceDocumentLine>  $lines
     * @return list<array{rate: float, base: float, vat: float}>
     */
    private static function vatBreakdown(array $lines): array
    {
        $groups = [];

        foreach ($lines as $line) {
            $key = number_format($line->vatRate, 2, '.', '');
            $groups[$key] ??= ['rate' => $line->vatRate, 'base' => 0.0, 'vat' => 0.0];
            $groups[$key]['base'] += $line->lineTotal;
            $groups[$key]['vat'] += $line->vatAmount;
        }

        $groups = array_values(array_map(fn (array $g): array => [
            'rate' => $g['rate'],
            'base' => round($g['base'], 2),
            'vat' => round($g['vat'], 2),
        ], $groups));

        usort($groups, fn (array $a, array $b): int => $a['rate'] <=> $b['rate']);

        return $groups;
    }

    /**
     * Splits the single `discount` column back into its sources. Vouchers and
     * loyalty are recoverable from their own ledgers; the cart-value rule
     * comes from the invoice's own snapshot columns; whatever is left over is
     * the manually keyed header discount.
     *
     * @return list<array{label: string, amount: float}>
     */
    private static function discountBreakdown(Invoice $invoice, float $invoiceDiscountTotal): array
    {
        if ($invoiceDiscountTotal <= 0) {
            return [];
        }

        $rows = [];
        $accounted = 0.0;

        foreach ($invoice->voucherRedemptions ?? [] as $redemption) {
            if ($redemption->is_reversed) {
                continue;
            }

            $amount = (float) $redemption->redeemed_amount;
            $accounted += $amount;
            $rows[] = [
                'label' => 'Voucher '.($redemption->voucher?->code ?? ''),
                'amount' => $amount,
            ];
        }

        foreach ($invoice->loyaltyTransactions ?? [] as $transaction) {
            // Redemptions are the negative rows; earnings don't discount.
            // Clawback rows are also negative but should not be shown as a discount.
            if ($transaction->is_reversed || (float) $transaction->points >= 0) {
                continue;
            }

            // Skip clawback transactions
            if ($transaction->type?->code === 'clawback') {
                continue;
            }

            $points = abs((float) $transaction->points);
            $rate = (float) ($transaction->program?->redemption_rate ?? 0);

            // The ledger stores points, not money — InvoiceService derives the
            // discount as points / redemption_rate, so the print must too.
            $amount = $rate > 0 ? round($points / $rate, 2) : 0.0;

            if ($amount <= 0) {
                continue;
            }

            $accounted += $amount;
            $rows[] = [
                'label' => 'Loyalty points redeemed ('.rtrim(rtrim(number_format($points, 2, '.', ''), '0'), '.').' pts)',
                'amount' => $amount,
            ];
        }

        // The automatic cart-value rule ("Spend & Save") rides on the
        // invoice's own snapshot columns — there is no per-invoice ledger row
        // to reconstruct it from, so the amounts are stored at sale time.
        $cartDiscount = (float) $invoice->cart_discount_amount;
        if ($cartDiscount > 0) {
            $accounted += $cartDiscount;
            $rows[] = [
                'label' => 'Cart discount'.($invoice->cart_discount_name ? " ({$invoice->cart_discount_name})" : ''),
                'amount' => $cartDiscount,
            ];
        }

        $remainder = round($invoiceDiscountTotal - $accounted, 2);

        if ($remainder > 0) {
            $rows[] = ['label' => 'Invoice discount', 'amount' => $remainder];
        }

        return $rows;
    }

    /**
     * @return list<array{method: string, reference: string|null, amount: float, status: string|null, pending: bool}>
     */
    private static function payments(Invoice $invoice): array
    {
        $rows = [];

        foreach ($invoice->claims as $claim) {
            $transaction = $claim->transaction;

            // A soft-deleted (reversed) payment resolves to null through the
            // relation. PaymentService has already taken it back out of
            // paid_amount, so printing it as a tender would overstate what the
            // customer handed over.
            if ($transaction === null) {
                continue;
            }

            $status = $transaction->status?->name;

            $cardNumber = is_array($transaction->custom_fields) ? ($transaction->custom_fields['card_number'] ?? null) : null;

            $reference = implode(' · ', array_filter([
                $transaction->reference,
                $transaction->cheque_number !== null ? 'Cheque '.$transaction->cheque_number : null,
                $transaction->cheque_bank,
                filled($cardNumber) ? 'Card ****'.$cardNumber : null,
            ], fn ($v): bool => filled($v)));

            $rows[] = [
                'method' => $transaction->method?->name ?? 'Payment',
                'reference' => $reference === '' ? null : $reference,
                'amount' => (float) $claim->amount,
                'status' => $status,
                // A cheque sits PENDING and does not reduce the balance until
                // it clears, so the print has to say so rather than implying
                // the invoice is settled.
                'pending' => $status !== null && ! in_array(strtolower($status), ['approved', 'utilized'], true),
            ];
        }

        return $rows;
    }

    /**
     * Build loyalty data for receipt display: points earned, balance, tier, expiry.
     */
    private static function loyaltyBlock(Invoice $invoice): ?array
    {
        if (! $invoice->customer) {
            return null;
        }

        $loyaltyTransactions = $invoice->loyaltyTransactions ?? [];
        if ($loyaltyTransactions->isEmpty()) {
            return null;
        }

        // Get positive non-reversed EARN transactions (an already-loaded
        // collection, so the type is checked on each row, not in SQL)
        $earnTransactions = $loyaltyTransactions
            ->where('is_reversed', false)
            ->where('points', '>', 0)
            ->filter(fn ($transaction) => $transaction->type?->code === LoyaltyTransactionType::EARN);

        if ($earnTransactions->isEmpty()) {
            return null;
        }

        $earned = (float) $earnTransactions->sum('points');
        $balance = null;
        $tier = null;
        $expiresAt = null;

        // Get current balance and tier
        $balanceRecord = $invoice->customer->loyaltyBalance;
        if ($balanceRecord) {
            $balance = (float) $balanceRecord->points_balance;
            $tier = $balanceRecord->tier?->name;
        }

        // Get earliest expiry from earn transactions
        $earliestExpiry = $earnTransactions
            ->whereNotNull('expires_at')
            ->sortBy('expires_at')
            ->first();

        if ($earliestExpiry) {
            $expiresAt = $earliestExpiry->expires_at;
        }

        return [
            'earned' => $earned,
            'balance' => $balance,
            'tier' => $tier,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Build employee data for receipt display when employee commission is enabled.
     * Returns array of employee names who made this sale.
     */
    private static function employeeBlock(Invoice $invoice): ?array
    {
        $employees = $invoice->employees;
        $employeeCommissionEnabled = app(PosSettings::class)->employeeCommissionEnabled();

        // If employee commission is enabled but no employees are attached, show "General"
        if ($employeeCommissionEnabled && $employees->isEmpty()) {
            return [['name' => 'General', 'id' => 0]];
        }

        if ($employees->isEmpty()) {
            return null;
        }

        return $employees->map(fn ($employee) => [
            'name' => $employee->full_name,
            'id' => $employee->employee_id,
        ])->toArray();
    }

    public function money(float $amount): string
    {
        return $this->currencySymbol.' '.number_format($amount, 2);
    }

    /**
     * The net total written out in words — long-standing practice on a
     * commercial invoice because it makes the payable figure impossible to
     * alter after issue.
     */
    public function amountInWords(): string
    {
        $rupees = (int) floor($this->netTotal);
        $cents = (int) round(($this->netTotal - $rupees) * 100);

        $words = ucfirst(self::spell($rupees));

        if ($cents > 0) {
            $words .= ' and '.self::spell($cents).' cents';
        }

        return $words.' only';
    }

    private static function spell(int $number): string
    {
        if ($number === 0) {
            return 'zero';
        }

        $units = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine',
            'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen',
            'seventeen', 'eighteen', 'nineteen'];
        $tens = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];

        // Indian numbering: the tenant base is Sri Lanka, where amounts are read
        // in lakhs and crores rather than millions.
        $scales = [10000000 => 'crore', 100000 => 'lakh', 1000 => 'thousand', 100 => 'hundred'];

        foreach ($scales as $value => $name) {
            if ($number >= $value) {
                $leading = intdiv($number, $value);
                $remainder = $number % $value;

                return trim(self::spell($leading).' '.$name.($remainder > 0 ? ' '.self::spell($remainder) : ''));
            }
        }

        if ($number < 20) {
            return $units[$number];
        }

        $remainder = $number % 10;

        return $tens[intdiv($number, 10)].($remainder > 0 ? '-'.$units[$remainder] : '');
    }

    /**
     * Lines regrouped so bundle components print under a single bundle heading
     * instead of appearing as unexplained loose parts.
     *
     * @return list<array{bundle: string|null, lines: list<InvoiceDocumentLine>}>
     */
    public function groupedLines(): array
    {
        $groups = [];

        foreach ($this->lines as $line) {
            $key = $line->bundleGroupKey ?? 'line-'.count($groups);

            if (! isset($groups[$key])) {
                $groups[$key] = ['bundle' => $line->bundleGroupKey !== null ? $line->bundleName : null, 'lines' => []];
            }

            $groups[$key]['lines'][] = $line;
        }

        return array_values($groups);
    }

    public function netSubtotal(): float
    {
        return round($this->grossSubtotal - $this->lineDiscountTotal, 2);
    }

    public function totalDiscount(): float
    {
        return round($this->lineDiscountTotal + $this->invoiceDiscountTotal, 2);
    }

    /**
     * Get detailed discount information for items that have discounts.
     * Returns array of items with product name, discount amount, before discount total, and after discount total.
     *
     * @return list<array{name: string, discount_amount: float, before_discount: float, after_discount: float}
     */
    public function discountDetails(): array
    {
        $details = [];

        foreach ($this->lines as $line) {
            if ($line->discountAmount > 0.001) {
                $details[] = [
                    'name' => $line->name,
                    'discount_amount' => $line->discountAmount,
                    'before_discount' => $line->grossTotal,
                    'after_discount' => $line->lineTotal,
                ];
            }
        }

        return $details;
    }

    public function hasVatBreakdown(): bool
    {
        return $this->business->vatEnabled && count($this->vatBreakdown) > 0 && $this->vatTotal > 0;
    }

    public function hasPendingTender(): bool
    {
        foreach ($this->payments as $payment) {
            if ($payment['pending']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether cash change was handed back on this invoice — a genuine POS cash
     * overpayment. Deliberately distinct from `balance`, which is money still
     * owed: when change is given the invoice is settled and the balance is
     * zero.
     */
    public function hasChangeReturned(): bool
    {
        return $this->changeAmount !== null && $this->changeAmount > 0.005;
    }

    /**
     * Whether the invoice is settled — every tender that clears has been
     * received. A pending tender (e.g. an uncleared cheque) never reduces the
     * balance until it clears, so a zero balance can only mean every tender
     * has settled — the only invoices that earn the ink PAID seal on the
     * printed document. Mirrors PaymentService::recomputeInvoicePayment() and
     * Invoice::isFullyPaid(): only a zero (or sub-cent) balance reports as
     * fully paid.
     */
    public function isFullyPaid(): bool
    {
        return $this->balance <= 0.001;
    }

    /**
     * The branch row the letterhead prints for THIS invoice: only the branch
     * the sale was made from — never the landlord's full branch list. The
     * landlord's per-branch rows are matched by label when they exist; a row
     * the landlord never entered falls back to the branch record itself
     * (meta.branch / branchAddress / branchPhone), so a label mismatch can
     * never resurrect the other branches onto a customer's receipt. Callers
     * only print the address (index 0's `address`) — name and phone are kept
     * in the row for the landlord-list match, not for display.
     *
     * @return list<array{label: string|null, address: string|null, phone: string|null}>
     */
    public function printedBranches(): array
    {
        $name = $this->meta['branch'] ?? null;
        if ($name === null || $name === '') {
            return [];
        }

        $needle = strtolower(trim($name));
        $matches = array_values(array_filter(
            $this->business->branches,
            fn (array $branch): bool => strtolower(trim((string) ($branch['label'] ?? ''))) === $needle,
        ));

        if ($matches !== []) {
            return $matches;
        }

        $row = [
            'label' => $name,
            'address' => $this->meta['branchAddress'] ?? null,
            'phone' => $this->meta['branchPhone'] ?? null,
        ];

        if (array_filter($row, fn ($value): bool => $value !== null && $value !== '') === []) {
            return [];
        }

        return [$row];
    }

    /** A VAT-registered seller must head the document "Tax Invoice". */
    public function title(): string
    {
        return $this->business->vatEnabled && $this->business->taxRegistrationNo !== null
            ? 'Tax Invoice'
            : 'Invoice';
    }

    /**
     * A CODE128 barcode of the invoice number, embedded inline (not
     * hot-linked, unlike the product barcode route) so it renders identically
     * on the Master Control sample preview, which has no persisted invoice to
     * link an image route to. Lets the invoice be scanned back up at a
     * counter or in a returns queue instead of typed in by hand.
     *
     * A print must never be the thing that fails at the counter, so a bad
     * value degrades to no barcode rather than an exception.
     */
    public function barcodeSvg(): string
    {
        if (blank($this->number)) {
            return '';
        }

        // Digits only, without the number's I or T (InvoiceCode), sized so a
        // thermal printer draws bars a scanner can read (InvoiceBarcode).
        try {
            return InvoiceBarcode::svg($this->number);
        } catch (Throwable) {
            return '';
        }
    }
}
