{{--
    One till session on A4: who opened and closed it, the cash reconciliation
    (the same figures as the 80mm Z-report), what was sold by payment method,
    and the full open-to-close activity log with the drawer balance after
    each movement.

    Expects $session, $detail (TillHistoryService::detail()), $currencySymbol,
    and optionally $showActivity (default true) and $showSignatures (default
    true). The date-range report turns the activity log off when a summary is
    all that was asked for.
--}}
@php
    $r = $detail['reconciliation'];
    $sales = $detail['sales'];
    $isOpen = $detail['is_open'];
    $money = fn ($v): string => $currencySymbol.' '.number_format((float) $v, 2);
    $variance = $r['variance'];
    $hasVariance = $variance !== null && abs((float) $variance) > 0.001;
    $till = $session->till;
    $branch = $session->branch ?? $till?->branch;
@endphp

<div class="till-a4-session">
    <table class="session-head">
        <tr>
            <td>
                <h2>{{ $till?->name ?? 'Till' }} — {{ $session->opened_at?->format('D, d M Y') }}</h2>
                <p class="muted">Session #{{ $session->id }}@if ($till?->identifier) · {{ $till->identifier }}@endif @if ($branch) · {{ $branch->name }}@endif</p>
            </td>
            <td class="r nowrap">
                <span class="badge {{ $isOpen ? 'open' : '' }}">{{ $isOpen ? 'Open' : 'Closed' }}</span>
            </td>
        </tr>
    </table>

    <table class="info section">
        <tr>
            <td><p class="lbl">Opened by</p><p>{{ $session->openedBy?->name ?? '—' }}</p></td>
            <td><p class="lbl">Opened at</p><p>{{ $session->opened_at?->format('d M Y, H:i') ?? '—' }}</p></td>
            <td><p class="lbl">Closed by</p><p>{{ $isOpen ? 'Still open' : ($session->closedBy?->name ?? '—') }}</p></td>
            <td><p class="lbl">Closed at</p><p>{{ $isOpen ? '—' : ($session->closed_at?->format('d M Y, H:i') ?? '—') }}</p></td>
        </tr>
        <tr>
            <td><p class="lbl">{{ $isOpen ? 'Open for' : 'Duration' }}</p><p>{{ $detail['duration'] ?? '—' }}</p></td>
            <td><p class="lbl">Invoices</p><p>{{ number_format($sales['invoice_count']) }}</p></td>
            <td><p class="lbl">Cash movements</p><p>{{ number_format($r['movement_count']) }}</p></td>
            <td><p class="lbl">Branch</p><p>{{ $branch?->name ?? '—' }}</p></td>
        </tr>
    </table>

    @if ($session->opening_note)
        <p class="note"><span class="b">Opening note:</span> {{ $session->opening_note }}</p>
    @endif

    <table class="section avoid-break">
        <tr>
            <td class="col">
                <h3>Cash reconciliation</h3>
                <table class="kv box">
                    <tr><td class="k">Opening float</td><td class="v">{{ $money($r['opening_balance']) }}</td></tr>
                    <tr><td class="k">Cash sales</td><td class="v">+{{ $money($r['sales_cash']) }}</td></tr>
                    <tr><td class="k">Cash refunds</td><td class="v">-{{ $money(abs($r['refunds'])) }}</td></tr>
                    <tr><td class="k">Manual cash in</td><td class="v">+{{ $money($r['cash_in']) }}</td></tr>
                    @foreach ($r['cash_in_lines'] as $line)
                        <tr class="sub"><td class="k">{{ $line['time'] ?? '' }} {{ $line['reason'] ?? 'Cash in' }}@if (! empty($line['note'])) — {{ $line['note'] }}@endif</td><td class="v">+{{ $money($line['amount']) }}</td></tr>
                    @endforeach
                    <tr><td class="k">Manual cash out</td><td class="v">-{{ $money(abs($r['cash_out'])) }}</td></tr>
                    @foreach ($r['cash_out_lines'] as $line)
                        <tr class="sub"><td class="k">{{ $line['time'] ?? '' }} {{ $line['reason'] ?? 'Cash out' }}@if (! empty($line['note'])) — {{ $line['note'] }}@endif</td><td class="v">-{{ $money($line['amount']) }}</td></tr>
                    @endforeach
                    @if ((float) ($r['voucher_payouts'] ?? 0) > 0)
                        <tr><td class="k">Voucher cash-outs</td><td class="v">-{{ $money($r['voucher_payouts']) }}</td></tr>
                    @endif
                    <tr class="total"><td class="k">Expected in drawer</td><td class="v">{{ $money($r['expected_balance']) }}</td></tr>
                    @unless ($isOpen)
                        <tr class="total"><td class="k">Counted (actual)</td><td class="v">{{ $money($r['counted_balance'] ?? 0) }}</td></tr>
                    @endunless
                </table>

                @if ($isOpen)
                    <div class="variance">
                        <p class="b">Shift still open</p>
                        <p class="note">The drawer has not been counted yet, so there is no variance to report.</p>
                    </div>
                @else
                    <div class="variance {{ $hasVariance ? ($variance > 0 ? 'over' : 'short') : '' }}">
                        <table>
                            <tr>
                                <td class="b">Variance</td>
                                <td class="r b nowrap">{{ $hasVariance && $variance > 0 ? '+' : '' }}{{ $money($variance ?? 0) }}</td>
                            </tr>
                        </table>
                        <p class="note">{{ $hasVariance ? ($variance > 0 ? 'Overage — more cash than expected' : 'Shortage — less cash than expected') : 'No variance — drawer balanced' }}</p>
                        @if ($session->close_note)
                            <p class="note"><span class="b">Reason:</span> {{ $session->close_note }}</p>
                        @endif
                    </div>
                @endif
            </td>
            <td class="col-gap"></td>
            <td class="col">
                <h3>Sales on this shift</h3>
                <table class="kv box">
                    <tr><td class="k">Invoices</td><td class="v">{{ number_format($sales['invoice_count']) }}</td></tr>
                    @forelse ($sales['by_method'] as $method)
                        <tr><td class="k">{{ $method['name'] }}</td><td class="v">{{ $money($method['amount']) }}</td></tr>
                    @empty
                        <tr><td class="k muted">No payments taken</td><td class="v">—</td></tr>
                    @endforelse
                    <tr class="total"><td class="k">Total sales</td><td class="v">{{ $money($sales['total']) }}</td></tr>
                </table>
                @if (! empty($r['card_machines'] ?? []))
                    <h3>Card by card machine</h3>
                    <table class="kv box">
                        @foreach ($r['card_machines'] as $machine)
                            <tr>
                                <td class="k">{{ $machine['name'] }} <span class="muted">({{ $machine['count'] }})</span></td>
                                <td class="v">{{ $money($machine['net']) }}</td>
                            </tr>
                        @endforeach
                    </table>
                    <p class="note muted">Card sales less reversals and card refunds, per machine — what each machine's settlement should show for this shift.</p>
                @endif
                <p class="note muted">Sales count every tender. Only the cash part goes through the drawer, and only that part appears in the reconciliation.</p>
            </td>
        </tr>
    </table>

    @php
        $vouchersApplied = $r['vouchers_applied'] ?? [];
        $voucherEncashments = $r['voucher_encashments'] ?? [];
    @endphp
    @if ($vouchersApplied !== [] || $voucherEncashments !== [] || app(\App\Services\PosSettings::class)->vouchersEnabled())
        <div class="section avoid-break">
            <h3>Vouchers applied on this shift</h3>
            <table class="grid">
                <thead>
                    <tr>
                        <th style="width: 10%">Time</th>
                        <th style="width: 22%">Code</th>
                        <th>Type</th>
                        <th style="width: 20%">Invoice</th>
                        <th class="r" style="width: 14%">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($vouchersApplied as $voucher)
                        <tr>
                            <td class="nowrap">{{ $voucher['time'] ?? '—' }}</td>
                            <td class="nowrap b">{{ $voucher['code'] }}</td>
                            <td>{{ $voucher['type'] ?? '—' }}</td>
                            <td class="nowrap">{{ $voucher['invoice'] }}</td>
                            <td class="r nowrap">{{ number_format($voucher['amount'], 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="muted">No vouchers were applied.</td></tr>
                    @endforelse
                </tbody>
                @if ($vouchersApplied !== [])
                    <tbody>
                        <tr class="totals">
                            <td colspan="4">{{ count($vouchersApplied) }} voucher{{ count($vouchersApplied) === 1 ? '' : 's' }}</td>
                            <td class="r nowrap">{{ number_format($r['vouchers_applied_total'], 2) }}</td>
                        </tr>
                    </tbody>
                @endif
            </table>

            @if ($voucherEncashments !== [])
                <h3 style="margin-top: 4mm">Vouchers cashed out</h3>
                <table class="grid">
                    <thead>
                        <tr>
                            <th style="width: 10%">Time</th>
                            <th style="width: 20%">Code</th>
                            <th>Type / holder</th>
                            <th class="r" style="width: 13%">Value</th>
                            <th class="r" style="width: 13%">Commission</th>
                            <th class="r" style="width: 13%">Cash paid</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($voucherEncashments as $voucher)
                            <tr>
                                <td class="nowrap">{{ $voucher['time'] ?? '—' }}</td>
                                <td class="nowrap b">{{ $voucher['code'] }}</td>
                                <td>{{ $voucher['type'] ?? '—' }}@if (! empty($voucher['holder'])) · {{ $voucher['holder'] }}@endif</td>
                                <td class="r nowrap">{{ number_format($voucher['face_value'], 2) }}</td>
                                <td class="r nowrap">{{ number_format($voucher['commission'], 2) }}</td>
                                <td class="r nowrap">{{ $voucher['payout'] !== null ? number_format($voucher['payout'], 2) : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tbody>
                        <tr class="totals">
                            <td colspan="3">Value to claim from the issuer</td>
                            <td class="r nowrap">{{ number_format($r['voucher_encashed_value'], 2) }}</td>
                            <td class="r nowrap">{{ number_format($r['voucher_commission'], 2) }}</td>
                            <td class="r nowrap">{{ $r['voucher_payouts'] !== null ? number_format($r['voucher_payouts'], 2) : '—' }}</td>
                        </tr>
                    </tbody>
                </table>
            @endif
        </div>
    @endif

    @if ($showActivity ?? true)
        <div class="section">
            <h3>Activity — open to {{ $isOpen ? 'now' : 'close' }}</h3>
            <table class="grid">
                <thead>
                    <tr>
                        <th style="width: 14%">Time</th>
                        <th style="width: 14%">Activity</th>
                        <th>Details</th>
                        <th style="width: 13%">By</th>
                        <th class="r" style="width: 11%">In</th>
                        <th class="r" style="width: 11%">Out</th>
                        <th class="r" style="width: 12%">Drawer</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($detail['activity'] as $event)
                        @php $isEvent = in_array($event['kind'], ['opened', 'closed'], true); @endphp
                        <tr class="{{ $isEvent ? 'event' : '' }}">
                            <td class="nowrap">{{ $event['at']?->format('d/m H:i:s') ?? '—' }}</td>
                            <td>{{ $event['label'] }}</td>
                            <td>{{ $event['detail'] ?? '' }}</td>
                            <td>{{ $event['by'] ?? '—' }}</td>
                            <td class="r nowrap">{{ $event['in'] !== null ? number_format($event['in'], 2) : '' }}</td>
                            <td class="r nowrap">{{ $event['out'] !== null ? number_format($event['out'], 2) : '' }}</td>
                            <td class="r nowrap">{{ $event['balance'] !== null ? number_format($event['balance'], 2) : '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p class="note muted">The first row is the opening float{{ $isOpen ? '' : ' and the last row is the counted cash at close' }}. Drawer is the cash that should be in the till after each row.</p>
        </div>
    @endif

    @if (($showSignatures ?? true) && ! $isOpen)
        <table class="signatures avoid-break">
            <tr>
                <td><div class="line">Cashier — {{ $session->closedBy?->name ?? $session->openedBy?->name ?? '' }}</div></td>
                <td class="gap"></td>
                <td><div class="line">Checked by (supervisor)</div></td>
            </tr>
        </table>
    @endif
</div>
