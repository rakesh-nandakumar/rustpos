@php
    $t = $profit['totals'];
    $money = fn ($value, $deduction = false) => \App\Support\Reports\ProfitPresentation::amount((float) $value, $deduction);
    $currency = app(\App\Services\CurrentContext::class)->currencyCode();
@endphp
<div class="profit-dashboard" data-profit-report="{{ $profit['kind'] }}">
    <header class="profit-hero">
        <div>
            <p class="profit-eyebrow">BUSINESS PERFORMANCE / {{ $period }}</p>
            <h2>{{ $profit['title'] }} <span>at a glance</span></h2>
            <p>Follow the money from sales to {{ $profit['kind'] === 'net' ? 'the final result' : 'gross profit' }}. Every deduction, subtotal and ratio is explained below.</p>
        </div>
        <div class="profit-hero-status">
            <span class="profit-badge {{ $profit['estimated'] ? 'profit-badge-warning' : 'profit-badge-success' }}">{{ $profit['estimated'] ? 'Estimated / Provisional' : 'Recorded costs verified' }}</span>
            <span>{{ $currency }} · VAT excluded</span>
            <span>Saved data · refreshes every 30 seconds</span>
        </div>
    </header>

    @if ($profit['estimated'] || $profit['warnings'] !== [])
        <div class="profit-notice" role="status">
            <strong>{{ $profit['estimated'] ? 'Profit and ratios are provisional.' : 'Recorded data notice' }}</strong>
            @if ($profit['missing_costs'])<p>Assumed COGS is based on original net selling amounts when purchase costs are missing.</p>@endif
            @foreach ($profit['warnings'] as $warning)
                @if (! str_starts_with($warning, 'Estimated / Provisional.'))<p>{{ $warning }}</p>@endif
            @endforeach
            @if ($profit['missing_costs'] && \App\Filament\Pages\Reports\MissingCostReport::canAccess())
                <a href="{{ \App\Filament\Pages\Reports\MissingCostReport::getUrl() }}">Review missing costs →</a>
            @endif
        </div>
    @endif

    <div class="profit-kpis">
        @foreach ([['label' => 'NET SALES', 'value' => $t['net_sales'], 'note' => 'After discounts & returns'], ['label' => 'COST OF GOODS SOLD', 'value' => -$t['cogs'], 'note' => 'Original costs, net of reversals'], ['label' => ($profit['estimated'] ? 'ESTIMATED ' : '').strtoupper($profit['title']), 'value' => $profit['profit'], 'note' => $profit['kind'] === 'net' ? 'After all recorded costs' : 'Sales less goods sold']] as $card)
            <section class="profit-kpi">
                <p>{{ $card['label'] }}</p>
                <strong @class(['profit-negative' => $card['value'] < 0])>{{ $money($card['value']) }}</strong>
                <span>{{ $card['note'] }}</span>
            </section>
        @endforeach
        <section class="profit-kpi profit-kpi-accent">
            <p>{{ $profit['kind'] === 'net' ? 'NET PROFIT MARGIN' : 'GROSS MARGIN' }}</p>
            <strong @class(['profit-negative' => $profit['margin'] !== null && $profit['margin'] < 0])>{{ \App\Support\Reports\ProfitPresentation::measure($profit['margin']) }}</strong>
            <span>Profit retained per 100 of net sales</span>
        </section>
    </div>

    <section class="profit-card" aria-labelledby="net-sales-breakdown">
        <div class="profit-card-heading"><div><p class="profit-eyebrow">SALES CALCULATION</p><h3 id="net-sales-breakdown">How net sales is calculated</h3></div><span>{{ $currency }} · VAT excluded</span></div>
        <table class="profit-statement">
            <thead><tr><th scope="col">Component</th><th scope="col">Amount</th></tr></thead>
            <tbody>
                @foreach (array_slice($profit['statement'], 0, 4) as $row)
                    <tr @class(['profit-subtotal' => $row['kind'] === 'subtotal'])>
                        <td>{{ $row['label'] }}<small>{{ $row['formula'] }}</small></td>
                        <td @class(['profit-negative' => $row['amount'] < 0])>{{ $money($row['amount'], $row['deduction']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="profit-footnote">Includes saved unpaid and part-paid sales. Discounts include line, deal and allocated invoice discounts, counted once. Returns are included on their return date. Historical sales without item details use their recorded net amount.</p>
    </section>

    <div class="profit-primary-grid">
        <section class="profit-card profit-sheet">
            <div class="profit-card-heading"><div><p class="profit-eyebrow">THE CALCULATION</p><h3>{{ $profit['title'] }} Statement</h3></div><span>{{ $currency }}</span></div>
            @include('filament.pages.reports.profit-statement')
            <p class="profit-footnote">Red parentheses mean a deduction or loss. Indented COGS details are already included in the COGS total. Amounts display to two decimals; cost calculations retain their saved precision.</p>
        </section>
        <aside class="profit-card profit-assessments">
            <div class="profit-card-heading"><div><p class="profit-eyebrow">WHAT THE NUMBERS SAY</p><h3>Business assessment</h3></div></div>
            @foreach ($profit['assessments'] as $assessment)
                <article class="profit-assessment profit-assessment-{{ $assessment['tone'] }}">
                    <span class="profit-assessment-dot" aria-hidden="true"></span>
                    <div><h4>{{ $assessment['label'] }}</h4><p>{{ $assessment['text'] }}</p></div>
                </article>
            @endforeach
            <div class="profit-definition"><strong>Margin ≠ markup</strong><p>Margin compares profit with selling revenue. Markup compares the same profit with purchase cost. A 20% margin is a 25% markup.</p></div>
            <p class="profit-footnote">{{ $profit['kind'] === 'net' ? 'Based on saved sales, other income and recorded expenses, including unpaid entries.' : 'Includes saved unpaid sales and related goods costs. Operating expenses are not deducted from Gross Profit.' }} Profit is not cash in the till. Unrecorded business expenses are excluded.</p>
        </aside>
    </div>

    <section class="profit-ratios" aria-label="Financial ratios and calculations">
        <div class="profit-section-title"><div><p class="profit-eyebrow">MEASURE &amp; UNDERSTAND</p><h3>Financial ratios</h3></div><span>{{ $profit['estimated'] ? 'All measures are Estimated' : 'For the selected scope' }}</span></div>
        <div class="profit-ratio-grid">
            @foreach ($profit['metrics'] as $metric)
                <article class="profit-card profit-ratio">
                    <h4>{{ $metric['label'] }}</h4>
                    <strong @class(['profit-negative' => $metric['value'] !== null && $metric['value'] < 0])>{{ \App\Support\Reports\ProfitPresentation::measure($metric['value'], $metric['unit']) }}</strong>
                    <p>{{ $metric['formula'] }}</p>
                    <details><summary>Show calculation</summary>
                        <p>{{ $money($metric['numerator']) }} ÷ {{ $money($metric['denominator']) }}{{ $metric['unit'] === '%' ? ' × 100' : '' }}
                            = {{ $metric['value'] === null ? 'N/A — no meaningful positive base or cost composition.' : \App\Support\Reports\ProfitPresentation::measure($metric['value'], $metric['unit']) }}</p>
                    </details>
                </article>
            @endforeach
        </div>
        <p class="profit-footnote">N/A means a ratio has no meaningful positive base, including zero-cost markup and zero or negative net sales. Cost shares also require non-negative cost components. Returns follow their return date, so this period may reverse sales from an earlier period.</p>
    </section>

    <div class="profit-chart-grid">
        @include('filament.pages.reports.profit-trend')
        <section class="profit-card">
            <div class="profit-card-heading"><div><p class="profit-eyebrow">FROM REVENUE TO RESULT</p><h3>Profit bridge</h3></div></div>
            @php
                $bridgeValues = [0];
                foreach ($profit['bridge'] as $step) { $bridgeValues[] = $step['start']; $bridgeValues[] = $step['end']; }
                $bridgeMin = min($bridgeValues); $bridgeRange = max(1, max($bridgeValues) - $bridgeMin);
                $bridgePosition = fn ($v) => ($v - $bridgeMin) / $bridgeRange * 100;
            @endphp
            <div class="profit-bridge" aria-label="Running profit calculation">
                @foreach ($profit['bridge'] as $step)
                    <div class="profit-bridge-row" title="{{ $step['label'] }}: {{ $money($step['amount'], $step['deduction']) }}; running result {{ $money($step['end']) }}">
                        <span>{{ str_replace(['Less: ', 'Add: '], '', $step['label']) }}</span>
                        <div class="profit-bridge-track"><i style="left: {{ $bridgePosition(0) }}%" class="profit-bridge-zero"></i><b @class(['profit-bridge-total' => in_array($step['kind'], ['subtotal', 'result']), 'profit-bridge-loss' => $step['amount'] < 0]) style="left: {{ $bridgePosition(min($step['start'], $step['end'])) }}%; width: {{ abs($step['end'] - $step['start']) / $bridgeRange * 100 }}%"></b></div>
                        <strong @class(['profit-negative' => $step['end'] < 0])>{{ $money($step['end']) }}</strong>
                    </div>
                @endforeach
            </div>
            <p class="profit-footnote">Each value is the running result. Blue bars are totals, teal bars add income, and red bars deduct costs. Hover a row for its adjustment.</p>
        </section>

        <section class="profit-card">
            <div class="profit-card-heading"><div><p class="profit-eyebrow">PURCHASE COST TRACEABILITY</p><h3>Verified vs Assumed COGS</h3></div></div>
            @if ($profit['composition'] !== [])
                @php $costTotal = array_sum($profit['composition']); $verifiedShare = $profit['composition']['Verified COGS'] / $costTotal; @endphp
                <div class="profit-cost-mix">
                    <svg viewBox="0 0 180 180" role="img" aria-label="Verified COGS {{ number_format($verifiedShare * 100, 2) }} percent of positive net COGS">
                        <circle cx="90" cy="90" r="68" fill="none" stroke="#f59e0b" stroke-width="19" />
                        <circle cx="90" cy="90" r="68" fill="none" stroke="#0d9488" stroke-width="19" stroke-dasharray="{{ $verifiedShare * 427.26 }} 427.26" transform="rotate(-90 90 90)" />
                        <text x="90" y="87" text-anchor="middle" class="profit-donut-number">{{ number_format($verifiedShare * 100, 1) }}%</text><text x="90" y="109" text-anchor="middle" class="profit-axis-text">verified cost</text>
                    </svg>
                    <dl><div><dt><i style="background:#0d9488"></i>Verified COGS</dt><dd>{{ $money($t['verified_cogs']) }}</dd></div><div><dt><i style="background:#f59e0b"></i>Assumed COGS</dt><dd>{{ $money($t['assumed_cogs']) }}</dd></div></dl>
                </div>
            @else
                <p class="profit-empty">No positive cost composition to display. Net return credits and zero costs are shown in the statement instead.</p>
            @endif
            <p class="profit-footnote">This chart describes the composition of recorded COGS, not a guarantee that every business cost has been entered.</p>
        </section>

        @if ($profit['kind'] === 'net')
            @include('filament.pages.reports.profit-bars', ['chartTitle' => 'Income vs Expenses', 'chartNote' => 'All recorded income compared with all costs, including COGS.', 'chartValues' => ['Total income' => $t['total_income'], 'Total costs incl. COGS' => -$t['total_expenses'], 'Net Profit' => $t['net_profit']]])
            @include('filament.pages.reports.profit-bars', ['chartTitle' => 'Recorded Expense Distribution', 'chartNote' => 'Expense categories, excluding COGS. Largest categories first.', 'chartValues' => collect($profit['categories'])->mapWithKeys(fn ($c) => [$c['name'] => -$c['cents'] / 100])->all()])
        @endif
        @include('filament.pages.reports.profit-bars', ['chartTitle' => 'Product Profit Contribution', 'chartNote' => 'The six largest product-name contributions by absolute value, including losses. Matching product names are combined.', 'chartValues' => $profit['contributions']])
    </div>

    <section class="profit-card">
        <div class="profit-card-heading"><div><p class="profit-eyebrow">THE DRIVERS BEHIND YOUR RESULT</p><h3>Product-wise gross profit</h3></div><span>{{ count($profit['products']) }} product groups</span></div>
        <div class="profit-table-scroll"><table class="profit-products">
            <thead><tr><th>Product</th><th>Net Sales</th><th>COGS</th><th>Gross Profit</th><th>Margin</th><th>Cost status</th></tr></thead>
            <tbody>@forelse ($profit['products'] as $product)
                @php $productMargin = \App\Support\Reports\ProfitPresentation::ratio($product['gross_profit'], $product['net_sales']); @endphp
                <tr><th scope="row">{{ $product['product'] }}</th><td>{{ $money($product['net_sales']) }}</td><td @class(['profit-negative' => $product['cogs'] > 0])>{{ $money(-$product['cogs']) }}</td><td @class(['profit-negative' => $product['gross_profit'] < 0])><strong>{{ $money($product['gross_profit']) }}</strong></td><td>{{ $productMargin === null ? 'N/A' : number_format($productMargin, 2).'%' }}</td><td><span class="profit-badge {{ $product['missing_cost'] ? 'profit-badge-warning' : 'profit-badge-success' }}">{{ $product['missing_cost'] ? 'Estimated' : 'Verified' }}</span></td></tr>
            @empty<tr><td colspan="6" class="profit-empty">No sales or returns in this period.</td></tr>@endforelse</tbody>
        </table></div>
    </section>
    <details class="profit-card profit-method"><summary>How this report is calculated</summary>
        <p>Net Sales includes saved unpaid and part-paid invoices, after all line, deal and invoice-level discounts and excluding VAT. Invoice-level discounts are allocated once. Saleable returns reverse original sales and COGS; damaged, refund-only and Return Box items reverse sales while retaining COGS. Free goods still contribute COGS.</p>
        <p>COGS uses original invoice cost snapshots. Missing purchase costs use the original net selling amount as report-only assumed COGS. This never updates inventory purchase costs. Sales use invoice creation dates; returns use return dates. Income and expenses use their earned or incurred dates.</p>
        <p>Changing a report filter, reloading, or the 30-second refresh uses the latest saved records. Ratios describe this selected period and scope; they do not use industry targets, inventory valuations, debt balances or cash-flow assumptions.</p>
    </details>
</div>
