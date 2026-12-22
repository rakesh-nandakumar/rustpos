@php
    $till = $session->till;
    $branch = $till?->branch;
    $money = fn (float $v) => $currencySymbol.' '.number_format($v, 2);
    $variance = $reconciliation['variance'] ?? null;
    $hasVariance = $variance !== null && abs((float) $variance) > 0.001;
    $cashierClose = $cashierClose ?? false;
    $isOpen = ! $cashierClose && $session->closed_at === null;
    $vouchersApplied = $reconciliation['vouchers_applied'] ?? [];
    $voucherEncashments = $reconciliation['voucher_encashments'] ?? [];
    // Printed whenever the business uses vouchers, "none" included, so a
    // missing list is never mistaken for a till that took no vouchers.
    $showVouchers = $vouchersApplied !== [] || $voucherEncashments !== [] || app(\App\Services\PosSettings::class)->vouchersEnabled();
    // Extended close report flag is passed from the controller
    $showExtendedCloseReport = $showExtendedCloseReport ?? false;
    // Report date for daily reports
    $reportDate = $reportDate ?? ($session->opened_at?->format('d M Y') ?? now()->format('d M Y'));
@endphp

<style>
    .till-80 { width: 72mm; margin: 0 auto; background: #fff; color: #000;
        font-family: "Cascadia Mono", "DejaVu Sans Mono", "Liberation Mono", Consolas, monospace;
        font-size: 8.5pt; line-height: 1.35; padding: 3mm 2mm 6mm; }
    .till-80 * { box-sizing: border-box; }
    .till-80 p { margin: 0; }
    .till-80 .c { text-align: center; }
    .till-80 .b { font-weight: 700; }
    .till-80 .shop { font-size: 11pt; font-weight: 700; line-height: 1.2; }
    .till-80 .small { font-size: 7.5pt; }
    .till-80 .rule { border-top: 1px dashed #000; margin: 2mm 0; }
    .till-80 .rule-solid { border-top: 1px solid #000; margin: 2mm 0; }
    .till-80 .kv { display: flex; justify-content: space-between; gap: 4mm; }
    .till-80 .kv span:last-child { text-align: right; white-space: nowrap; }
    .till-80 .grand { font-size: 10.5pt; font-weight: 700; }
    .till-80 .variance-box { margin-top: 2mm; padding: 1.5mm; border: 1px solid #000; }
    .till-80 .note { font-size: 7.5pt; margin-top: 1.5mm; word-break: break-word; }
    .till-80 .lines { margin: 1mm 0 1mm 2mm; font-size: 7pt; line-height: 1.3; }
    .till-80 .lines .ln { display: flex; justify-content: space-between; gap: 2mm; }
    .till-80 .lines .ln span:last-child { text-align: right; white-space: nowrap; }
    .till-80 .lines .sub { color: #000; word-break: break-word; }
</style>

<div class="till-80">
    @if ($business->logo !== null)
        <img src="{{ $business->logo }}" alt="" style="display:block;margin:0 auto 2mm;max-width:34mm;max-height:16mm;object-fit:contain;filter:grayscale(1) contrast(1.4);" />
    @endif

    <p class="c shop">{{ $business->displayName() }}</p>

    @if ($branch?->address)
        <p class="c small">{{ $branch->address }}</p>
    @elseif ($business->address !== null)
        <p class="c small">{{ $business->address }}</p>
    @endif

    <div class="rule-solid"></div>

    <p class="c b">{{ $reportTitle ?? ($cashierClose ? 'CASHIER CLOSING REPORT' : ($isOpen ? 'TILL STATUS REPORT' : 'TILL CLOSING REPORT')) }}</p>
    <p class="c small">Report Date: {{ $reportDate }}</p>
    @if ($isOpen)
        <p class="c small">Shift still open — not yet counted</p>
    @endif

    @if ($showTillInfo ?? true)
    <div class="kv small"><span>Till</span><span class="b">{{ $till?->name ?? '—' }}</span></div>
    <div class="kv small"><span>Branch</span><span>{{ $branch?->name ?? '—' }}</span></div>
    <div class="kv small"><span>Opened by</span><span>{{ $session->openedBy?->name ?? '—' }}</span></div>
    <div class="kv small"><span>Opened at</span><span>{{ $session->opened_at?->format('d/m/y H:i') }}</span></div>
    @unless ($isOpen)
        <div class="kv small"><span>Closed by</span><span>{{ ($cashierClose ? $session->cashierClosedBy : $session->closedBy)?->name ?? '—' }}</span></div>
        <div class="kv small"><span>Closed at</span><span>{{ ($cashierClose ? $session->cashier_closed_at : $session->closed_at)?->format('d/m/y H:i') }}</span></div>
    @endunless

    @if ($session->opening_note)
        <p class="note">Opening note: {{ $session->opening_note }}</p>
    @endif
    @endif

    @unless ($showExtendedCloseReport)
        <div class="rule-solid"></div>

        {{-- Standard cash movement section - only shown when extended report is disabled --}}
        <div class="kv"><span>Opening Float</span><span>{{ $money((float) $reconciliation['opening_balance']) }}</span></div>
        {{-- Printed at a till by someone without pos.view_till_cash (TillCash):
             the drawer figures are left off — the count was blind. --}}
        @if (! empty($reconciliation['cash_hidden']))
            @unless ($isOpen)
                <div class="kv grand"><span>{{ $cashierClose ? 'Cashier count' : 'Counted (Actual)' }}</span><span>{{ $money((float) (($cashierClose ? $session->cashier_counted_balance : $session->closing_balance) ?? 0)) }}</span></div>
                @if ($cashierClose ? $session->cashier_close_note : $session->close_note)
                    <p class="note">Reason: {{ $cashierClose ? $session->cashier_close_note : $session->close_note }}</p>
                @endif
            @endunless
            <p class="small">Drawer figures are kept for the manager.</p>
        @else
        <div class="kv"><span>Cash Sales</span><span>+{{ $money((float) $reconciliation['sales_cash']) }}</span></div>
        <div class="kv"><span>Cash Refunds</span><span>-{{ $money(abs((float) $reconciliation['refunds'])) }}</span></div>
        <div class="kv"><span>Manual Cash In</span><span>+{{ $money((float) $reconciliation['cash_in']) }}</span></div>
        @if (! empty($reconciliation['cash_in_lines']))
            <div class="lines">
                @foreach ($reconciliation['cash_in_lines'] as $line)
                    <div class="ln"><span>{{ $line['time'] ?? '' }} {{ $line['reason'] ?? 'Cash In' }}</span><span>+{{ $money((float) $line['amount']) }}</span></div>
                    @if (! empty($line['note']))
                        <div class="sub">{{ $line['note'] }}</div>
                    @endif
                @endforeach
            </div>
        @endif
        <div class="kv"><span>Manual Cash Out</span><span>-{{ $money(abs((float) $reconciliation['cash_out'])) }}</span></div>
        @if (! empty($reconciliation['cash_out_lines']))
            <div class="lines">
                @foreach ($reconciliation['cash_out_lines'] as $line)
                    <div class="ln"><span>{{ $line['time'] ?? '' }} {{ $line['reason'] ?? 'Cash Out' }}</span><span>-{{ $money((float) $line['amount']) }}</span></div>
                    @if (! empty($line['note']))
                        <div class="sub">{{ $line['note'] }}</div>
                    @endif
                @endforeach
            </div>
        @endif
        @if ((float) ($reconciliation['voucher_payouts'] ?? 0) > 0)
            <div class="kv"><span>Voucher Cash-outs</span><span>-{{ $money((float) $reconciliation['voucher_payouts']) }}</span></div>
        @endif

        <div class="rule"></div>

        <div class="kv grand"><span>Expected Balance</span><span>{{ $money((float) $reconciliation['expected_balance']) }}</span></div>

        @unless ($isOpen)
        @if ($reconciliation['counted_balance'] !== null)
        <div class="kv grand"><span>{{ $cashierClose ? 'Cashier count' : 'Counted (Actual)' }}</span><span>{{ $money((float) $reconciliation['counted_balance']) }}</span></div>
        @endif

        @if ($variance !== null)
        <div class="variance-box">
            <div class="kv b"><span>Variance</span><span>{{ $variance > 0 ? '+' : '' }}{{ $money((float) $variance) }}</span></div>
            <p class="small">{{ $hasVariance ? ($variance > 0 ? 'Overage — more cash than expected' : 'Shortage — less cash than expected') : ($cashierClose ? 'No variance — cashier count balanced' : 'No variance — drawer balanced') }}</p>
            @if ($cashierClose ? $session->cashier_close_note : $session->close_note)
                <p class="note">Reason: {{ $cashierClose ? $session->cashier_close_note : $session->close_note }}</p>
            @endif
        </div>
        @endif
        @endunless
        @endif
    @endunless

    @if (! $showExtendedCloseReport)
        <div class="rule-solid"></div>
    @endif

    @if ($showExtendedCloseReport)
        {{-- Extended format - replaces the standard Total Sales section --}}
        <div class="rule-solid"></div>
        <div class="kv"><span>Opening Balance</span><span>{{ $money((float) $reconciliation['opening_balance']) }}</span></div>
        <div class="kv"><span>Cash Received</span><span>{{ $money((float) $reconciliation['sales_cash']) }}</span></div>
        <div class="rule"></div>
        <div class="kv"><span>Gross Sales Amount</span><span>{{ $money($reconciliation['gross_sales'] ?? 0) }}</span></div>
        <div class="kv"><span>Item Discount</span><span>-{{ $money($reconciliation['item_discount'] ?? 0) }}</span></div>
        <div class="kv"><span>Overall Discount</span><span>-{{ $money($reconciliation['overall_discount'] ?? 0) }}</span></div>
        <div class="kv"><span>Customer Points</span><span>{{ $reconciliation['loyalty_points'] ?? 0 }}</span></div>
        <div class="rule"></div>
        <div class="kv"><span>Cash Sale Amount</span><span>{{ $money($reconciliation['sales_cash'] ?? 0) }}</span></div>
        {{-- Card Sale Amount - use sales_card if available, otherwise calculate from payment methods --}}
        @php
            $cardAmount = $reconciliation['sales_card'] ?? null;
            if ($cardAmount === null) {
                $cardAmount = collect($reconciliation['payment_methods'] ?? [])
                    ->filter(fn ($m) => str_contains(strtolower($m['name']), 'card'))
                    ->sum('amount');
            }
        @endphp
        <div class="kv"><span>Card Sale Amount</span><span>{{ $money($cardAmount) }}</span></div>
        <div class="kv"><span>Advance Sale Amount</span><span>{{ $money($reconciliation['advance_sales'] ?? 0) }}</span></div>
        <div class="kv"><span>Net Amount</span><span>{{ $money($reconciliation['total_sales'] ?? 0) }}</span></div>
        <div class="rule"></div>
        {{-- Card Collection by card machine --}}
        @if (!empty($reconciliation['card_machines']))
            @foreach ($reconciliation['card_machines'] as $machine)
                <div class="kv"><span>{{ $machine['name'] }}</span><span>{{ $money($machine['net']) }}</span></div>
            @endforeach
        @endif
        <div class="rule"></div>
        <div class="kv"><span>Cash Out</span><span>-{{ $money(abs((float) ($reconciliation['cash_out'] ?? 0))) }}</span></div>
        <div class="kv"><span>Cash In</span><span>+{{ $money($reconciliation['cash_in'] ?? 0) }}</span></div>
        <div class="rule"></div>
        <div class="kv"><span>Number of Sale Returned</span><span>{{ $reconciliation['returned_bills_count'] ?? 0 }}</span></div>
        <div class="kv"><span>Sales Return Amount</span><span>{{ $money($reconciliation['returned_bills_amount'] ?? 0) }}</span></div>
        <div class="kv"><span>Sale Refunds Amount</span><span>-{{ $money(abs((float) ($reconciliation['refunds'] ?? 0))) }}</span></div>
        <div class="rule"></div>
        <div class="kv"><span>Cancel Bill Count</span><span>{{ $reconciliation['cancelled_bills_count'] ?? 0 }}</span></div>
        <div class="kv"><span>Cancel Bill Amount</span><span>{{ $money($reconciliation['cancelled_bills_amount'] ?? 0) }}</span></div>
        <div class="rule"></div>
        <div class="kv"><span>Onhold Bill Count</span><span>{{ $reconciliation['onhold_bills_count'] ?? 0 }}</span></div>
        <div class="kv"><span>Onhold Bill Amount</span><span>{{ $money($reconciliation['onhold_bills_amount'] ?? 0) }}</span></div>
        <div class="rule"></div>
        <div class="kv"><span>Cash Balance</span><span>{{ $money($reconciliation['expected_balance'] ?? 0) }}</span></div>
        <div class="kv"><span>Cash Bill Count</span><span>{{ $reconciliation['cash_bill_count'] ?? 0 }}</span></div>
    @else
        {{-- Standard format --}}
        @if (isset($reconciliation['total_sales']))
            <div class="kv"><span>Total Sales</span><span>{{ $money($reconciliation['total_sales']) }}</span></div>
            @if ($reconciliation['sales_cash'] !== null)
                <div class="kv"><span>Cash Sales</span><span>{{ $money($reconciliation['sales_cash']) }}</span></div>
            @endif
            @if (!empty($reconciliation['payment_methods']))
                @foreach ($reconciliation['payment_methods'] as $method)
                    <div class="kv"><span>{{ $method['name'] }}</span><span>{{ $money($method['amount']) }}</span></div>
                @endforeach
            @endif
            {{-- The shift's card takings by card machine — what each machine's
                 settlement slip should show (CardMachineService::sessionBreakdown). --}}
            @if (!empty($reconciliation['card_machines']))
                @foreach ($reconciliation['card_machines'] as $machine)
                    <div class="kv small"><span>&nbsp;&nbsp;{{ $machine['name'] }} ({{ $machine['count'] }})</span><span>{{ $money($machine['net']) }}</span></div>
                @endforeach
            @endif
            <div class="kv"><span>Total Paid</span><span>{{ $money($reconciliation['total_paid']) }}</span></div>
            <div class="kv"><span>Total Balance</span><span>{{ $money($reconciliation['total_balance']) }}</span></div>
            <div class="rule"></div>
        @endif
    @endif

    @if ($vouchersApplied !== [] || $voucherEncashments !== [])
        <p class="c b small">VOUCHERS APPLIED</p>
        @forelse ($vouchersApplied as $voucher)
            <div class="kv small"><span>{{ $voucher['time'] ?? '' }} {{ $voucher['code'] }}</span><span>-{{ $money((float) $voucher['amount']) }}</span></div>
            <div class="lines" style="margin-top:0"><div class="sub">{{ $voucher['type'] ?? 'Voucher' }} · {{ $voucher['invoice'] }}</div></div>
        @empty
            <p class="small">None</p>
        @endforelse
        @if ($vouchersApplied !== [])
            <div class="kv b"><span>{{ count($vouchersApplied) }} voucher{{ count($vouchersApplied) === 1 ? '' : 's' }}</span><span>{{ $money((float) $reconciliation['vouchers_applied_total']) }}</span></div>
        @endif

        @if ($voucherEncashments !== [])
            <div class="rule"></div>
            <p class="c b small">VOUCHERS CASHED OUT</p>
            @foreach ($voucherEncashments as $voucher)
                <div class="kv small"><span>{{ $voucher['time'] ?? '' }} {{ $voucher['code'] }}</span><span>{{ $money((float) $voucher['face_value']) }}</span></div>
                <div class="lines" style="margin-top:0">
                    <div class="ln"><span>{{ $voucher['type'] ?? 'Voucher' }}@if (! empty($voucher['holder'])) · {{ $voucher['holder'] }}@endif</span><span></span></div>
                    <div class="ln"><span>Commission</span><span>{{ $money((float) $voucher['commission']) }}</span></div>
                    @if ($voucher['payout'] !== null)
                        <div class="ln"><span>Cash paid</span><span>-{{ $money((float) $voucher['payout']) }}</span></div>
                    @endif
                </div>
            @endforeach
            <div class="kv b"><span>Value to claim</span><span>{{ $money((float) $reconciliation['voucher_encashed_value']) }}</span></div>
            <div class="kv"><span>Commission kept</span><span>{{ $money((float) $reconciliation['voucher_commission']) }}</span></div>
        @endif
        <div class="rule"></div>
    @endif

    <p class="c small" style="margin-top:2mm">Printed {{ now()->format('d M Y, H:i') }}</p>
</div>
