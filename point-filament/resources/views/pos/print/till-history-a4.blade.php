{{--
    A4 till activity report for a date range: a summary table with one row
    per session and the period totals, then each session in full on its own
    page (see partials/till-a4-session). Built from the Till History list's
    current filters (TillSessionResource::activityReportAction()).

    Expects $business, $report (TillHistoryService::report()), $currencySymbol,
    $period, $filters (list of "Label: value" strings), $showActivity and
    $forPdf.
--}}
@php
    $totals = $report['totals'];
    $money = fn ($v): string => $currencySymbol.' '.number_format((float) $v, 2);
    $num = fn ($v): string => number_format((float) $v, 2);
@endphp

@include('pos.print.partials.till-a4-styles')

<div class="till-a4">
    @include('pos.print.partials.till-a4-letterhead', [
        'title' => 'Till Activity Report',
        'subtitle' => array_merge(['Period: '.$period], $filters),
    ])

    <table class="section">
        <tr>
            <td class="col">
                <h3>Period totals</h3>
                <table class="kv box">
                    <tr><td class="k">Till sessions</td><td class="v">{{ number_format($totals['sessions']) }}{{ $totals['open'] > 0 ? ' ('.$totals['open'].' still open)' : '' }}</td></tr>
                    <tr><td class="k">Invoices</td><td class="v">{{ number_format($totals['invoice_count']) }}</td></tr>
                    <tr><td class="k">Cash sales</td><td class="v">+{{ $money($totals['sales_cash']) }}</td></tr>
                    <tr><td class="k">Cash refunds</td><td class="v">-{{ $money(abs($totals['refunds'])) }}</td></tr>
                    <tr><td class="k">Manual cash in</td><td class="v">+{{ $money($totals['cash_in']) }}</td></tr>
                    <tr><td class="k">Manual cash out</td><td class="v">-{{ $money(abs($totals['cash_out'])) }}</td></tr>
                    @if ($totals['voucher_payouts'] > 0)
                        <tr><td class="k">Voucher cash-outs</td><td class="v">-{{ $money($totals['voucher_payouts']) }}</td></tr>
                    @endif
                    @if ($totals['vouchers_applied_count'] > 0)
                        <tr><td class="k">Vouchers applied ({{ number_format($totals['vouchers_applied_count']) }})</td><td class="v">{{ $money($totals['vouchers_applied_total']) }}</td></tr>
                    @endif
                    <tr class="total"><td class="k">Net variance (closed tills)</td><td class="v">{{ $totals['variance'] > 0 ? '+' : '' }}{{ $money($totals['variance']) }}</td></tr>
                </table>
            </td>
            <td class="col-gap"></td>
            <td class="col">
                <h3>Sales by payment method</h3>
                <table class="kv box">
                    @forelse ($totals['by_method'] as $method)
                        <tr><td class="k">{{ $method['name'] }}</td><td class="v">{{ $money($method['amount']) }}</td></tr>
                    @empty
                        <tr><td class="k muted">No payments taken</td><td class="v">—</td></tr>
                    @endforelse
                    <tr class="total"><td class="k">Total sales</td><td class="v">{{ $money($totals['sales_total']) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="section">
        <h3>Sessions</h3>
        <table class="grid">
            <thead>
                <tr>
                    <th>Opened → closed</th>
                    <th>Till / cashier</th>
                    <th class="r">Opening</th>
                    <th class="r">Cash sales</th>
                    <th class="r">Refunds</th>
                    <th class="r">In</th>
                    <th class="r">Out</th>
                    <th class="r">Voucher out</th>
                    <th class="r">Expected</th>
                    <th class="r">Counted</th>
                    <th class="r">Variance</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($report['sessions'] as $row)
                    @php
                        $s = $row['session'];
                        $r = $row['detail']['reconciliation'];
                        $v = $r['variance'];
                    @endphp
                    <tr>
                        <td class="nowrap">
                            {{ $s->opened_at?->format('d/m/y H:i') }}<br />
                            <span class="muted">{{ $row['detail']['is_open'] ? 'still open' : '→ '.$s->closed_at?->format('d/m/y H:i') }}</span>
                        </td>
                        <td>
                            <span class="b">{{ $s->till?->name ?? '—' }}</span>@if ($s->branch) <span class="muted">· {{ $s->branch->name }}</span>@endif<br />
                            <span class="muted">{{ $s->openedBy?->name ?? '—' }}@if (! $row['detail']['is_open'] && $s->closedBy && $s->closedBy->id !== $s->openedBy?->id) → {{ $s->closedBy->name }}@endif</span>
                        </td>
                        <td class="r nowrap">{{ $num($r['opening_balance']) }}</td>
                        <td class="r nowrap">{{ $num($r['sales_cash']) }}</td>
                        <td class="r nowrap">{{ $num($r['refunds']) }}</td>
                        <td class="r nowrap">{{ $num($r['cash_in']) }}</td>
                        <td class="r nowrap">{{ $num($r['cash_out']) }}</td>
                        <td class="r nowrap">{{ $num($r['voucher_payouts'] ?? 0) }}</td>
                        <td class="r nowrap">{{ $num($r['expected_balance']) }}</td>
                        <td class="r nowrap">{{ $r['counted_balance'] !== null ? $num($r['counted_balance']) : '—' }}</td>
                        <td class="r nowrap {{ $v !== null && $v < -0.001 ? 'neg' : '' }}">{{ $v !== null ? (($v > 0.001 ? '+' : '').$num($v)) : '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="muted">No till sessions in this period.</td></tr>
                @endforelse
            </tbody>
            @if ($report['sessions'] !== [])
                <tbody>
                    <tr class="totals">
                        <td colspan="2">Totals</td>
                        <td class="r"></td>
                        <td class="r nowrap">{{ $num($totals['sales_cash']) }}</td>
                        <td class="r nowrap">{{ $num($totals['refunds']) }}</td>
                        <td class="r nowrap">{{ $num($totals['cash_in']) }}</td>
                        <td class="r nowrap">{{ $num($totals['cash_out']) }}</td>
                        <td class="r nowrap">{{ $num($totals['voucher_payouts']) }}</td>
                        <td class="r"></td>
                        <td class="r"></td>
                        <td class="r nowrap">{{ ($totals['variance'] > 0.001 ? '+' : '').$num($totals['variance']) }}</td>
                    </tr>
                </tbody>
            @endif
        </table>
        <p class="note muted">Opening, expected and counted cash belong to one drawer each, so they are not totalled. Amounts in {{ $currencySymbol }}</p>
    </div>

    @foreach ($report['sessions'] as $row)
        <div class="page-break"></div>
        @include('pos.print.partials.till-a4-session', [
            'session' => $row['session'],
            'detail' => $row['detail'],
            'showActivity' => $showActivity,
        ])
    @endforeach

    <p class="footer">Generated {{ now()->format('d M Y, H:i') }}</p>
</div>
