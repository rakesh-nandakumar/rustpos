@php
    $currency = app(\App\Services\CurrentContext::class)->currencyCode();
    $kpiData = $kpiData ?? [];
    $charts = collect($chartData ?? [])->keyBy('id');

    $amount = (float) ($kpiData['Total Amount'] ?? 0);
    $paid = (float) ($kpiData['Total Paid'] ?? 0);
    $balance = (float) ($kpiData['Total Balance'] ?? 0);
    $collectionRate = $amount > 0 ? min(100, round(($paid / $amount) * 100, 1)) : 0;
    $outstandingRate = $amount > 0 ? min(100, round(($balance / $amount) * 100, 1)) : 0;

    $kpiMeta = [
        'Total Invoices'   => ['icon' => 'heroicon-o-document-text',       'tone' => 'blue',   'hint' => 'Invoices in this period'],
        'Total Amount'     => ['icon' => 'heroicon-o-banknotes',           'tone' => 'green',  'hint' => 'Gross invoice value'],
        'Total Paid'       => ['icon' => 'heroicon-o-check-circle',        'tone' => 'amber',  'hint' => 'Amount collected'],
        'Total Balance'    => ['icon' => 'heroicon-o-exclamation-circle',  'tone' => 'red',    'hint' => 'Outstanding balance'],
        'Overdue Invoices' => ['icon' => 'heroicon-o-clock',               'tone' => 'violet', 'hint' => 'Invoices with unpaid balance'],
    ];

    $chartMeta = [
        'paidVsOutstandingChart'            => ['icon' => 'heroicon-o-chart-pie',  'tag' => 'Collections', 'desc' => 'Paid vs outstanding amounts', 'span' => 6, 'tall' => false, 'filter' => null],
        'outstandingByCustomerChart'        => ['icon' => 'heroicon-o-users',      'tag' => 'Customers',   'desc' => 'Top 10 customers by outstanding', 'span' => 6, 'tall' => false, 'filter' => null],
        'outstandingAgingChart'             => ['icon' => 'heroicon-o-clock',      'tag' => 'Aging',       'desc' => 'Outstanding by age band', 'span' => 6, 'tall' => false, 'filter' => 'aging'],
        'paymentTrendsChart'                => ['icon' => 'heroicon-o-arrow-trending-up', 'tag' => 'Trend', 'desc' => 'Payment collection over time', 'span' => 6, 'tall' => false, 'filter' => null],
        'monthlyOutstandingComparisonChart' => ['icon' => 'heroicon-o-calendar-days', 'tag' => 'Comparison', 'desc' => 'This month vs last month vs same month last year', 'span' => 12, 'tall' => false, 'filter' => null],
        'paymentTimelinessChart'            => ['icon' => 'heroicon-o-check-badge', 'tag' => 'Behaviour',  'desc' => '% paid on time, % late, % very late', 'span' => 6, 'tall' => false, 'filter' => null],
        'topHighValueOutstandingChart'      => ['icon' => 'heroicon-o-fire',       'tag' => 'Risk',        'desc' => 'Top 10 individual invoices by outstanding amount', 'span' => 6, 'tall' => false, 'filter' => null],
    ];
    $order = ['paidVsOutstandingChart', 'outstandingByCustomerChart', 'outstandingAgingChart', 'paymentTrendsChart', 'monthlyOutstandingComparisonChart', 'paymentTimelinessChart', 'topHighValueOutstandingChart'];
@endphp

<x-filament-widgets::widget>
    <style>
        .oa-wrap { display: flex; flex-direction: column; gap: 1.5rem; }
        .oa-heading { font-size: 1.5rem; font-weight: 700; color: var(--gray-950); margin-bottom: 0.5rem; }
        .oa-intro { display: flex; align-items: center; gap: .75rem; font-size: .875rem; color: var(--gray-500); }
        .oa-intro .oa-dot {
            width: .5rem; height: .5rem; border-radius: 9999px; flex: none;
            background: var(--primary-500);
            box-shadow: 0 0 0 4px color-mix(in srgb, var(--primary-500) 20%, transparent);
        }

        .oa-banner {
            display: flex; flex-direction: column; gap: .7rem;
            padding: 1rem 1.2rem; border-radius: 1rem;
            background:
                linear-gradient(135deg,
                    color-mix(in srgb, var(--primary-500) 10%, transparent),
                    color-mix(in srgb, #8b5cf6 7%, transparent));
            border: 1px solid color-mix(in srgb, var(--primary-500) 22%, transparent);
        }
        .oa-banner-top { display: flex; align-items: baseline; justify-content: space-between; gap: 1rem; flex-wrap: wrap; }
        .oa-banner-title { font-size: .7rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: var(--gray-500); }
        .oa-banner-rate { font-size: 1.6rem; font-weight: 800; line-height: 1; color: var(--gray-950); font-variant-numeric: tabular-nums; }
        .oa-banner-rate small { font-size: .8rem; font-weight: 600; color: var(--gray-500); margin-left: .35rem; }
        .oa-bar { display: flex; height: .65rem; border-radius: 9999px; overflow: hidden; background: color-mix(in srgb, var(--gray-400) 22%, transparent); }
        .oa-bar i { display: block; height: 100%; }
        .oa-bar .oa-paid { background: linear-gradient(90deg, #22c55e, #4ade80); }
        .oa-bar .oa-due { background: linear-gradient(90deg, #f87171, #ef4444); }
        .oa-banner-legend { display: flex; flex-wrap: wrap; gap: 1.1rem; font-size: .75rem; font-weight: 600; color: var(--gray-600); }
        .oa-banner-legend span { display: inline-flex; align-items: center; gap: .4rem; }
        .oa-banner-legend i { width: .6rem; height: .6rem; border-radius: 9999px; display: inline-block; }

        .oa-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1rem; }
        .oa-kpi {
            --tone: #3b82f6;
            container-type: inline-size;
            position: relative; overflow: hidden;
            display: flex; flex-direction: column; gap: .35rem;
            padding: 1.25rem 1.15rem 1.05rem; border-radius: 1rem;
            background: #fff;
            border: 1px solid color-mix(in srgb, var(--gray-950) 7%, transparent);
            box-shadow: 0 1px 2px rgba(0,0,0,.04);
            transition: transform .15s ease, box-shadow .15s ease;
        }
        .oa-kpi::before {
            content: ''; position: absolute; left: 0; right: 0; top: 0; height: .3rem;
            background: linear-gradient(90deg, var(--tone), color-mix(in srgb, var(--tone) 30%, transparent));
        }
        .oa-kpi:hover { transform: translateY(-3px); box-shadow: 0 12px 28px -8px color-mix(in srgb, var(--tone) 35%, transparent); }
        .oa-kpi[data-tone="green"]  { --tone: #22c55e; }
        .oa-kpi[data-tone="amber"]  { --tone: #f59e0b; }
        .oa-kpi[data-tone="red"]    { --tone: #ef4444; }
        .oa-kpi[data-tone="violet"] { --tone: #8b5cf6; }
        .oa-kpi-mark {
            position: absolute; right: -.4rem; bottom: -.6rem; width: 5.2rem; height: 5.2rem;
            color: color-mix(in srgb, var(--tone) 13%, transparent); pointer-events: none;
        }
        .oa-kpi-mark svg { width: 100%; height: 100%; }
        .oa-kpi-label {
            display: inline-flex; align-items: center; gap: .4rem; position: relative; z-index: 1;
            font-size: .7rem; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: var(--gray-500);
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .oa-kpi-label i { width: .5rem; height: .5rem; border-radius: 9999px; background: var(--tone); flex: none; }
        .oa-kpi-value {
            position: relative; z-index: 1;
            font-size: clamp(.95rem, 7.2cqw, 1.5rem);
            line-height: 1.2; font-weight: 800; color: var(--gray-950);
            font-variant-numeric: tabular-nums; white-space: nowrap;
        }
        .oa-kpi-cur { font-size: .6em; font-weight: 600; color: var(--gray-500); margin-right: .3em; letter-spacing: .02em; }
        .oa-kpi-hint { position: relative; z-index: 1; font-size: .72rem; color: var(--gray-400); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

        .oa-grid { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 1rem; }
        .oa-span-6 { grid-column: span 6; min-width: 0; }
        .oa-span-12 { grid-column: span 12; min-width: 0; }
        @media (max-width: 1100px) { .oa-span-6, .oa-span-12 { grid-column: span 12; } }

        .oa-card-head {
            display: flex; align-items: center; justify-content: space-between;
            gap: 1rem; margin-bottom: 1.1rem; padding-bottom: .85rem;
            border-bottom: 1px dashed color-mix(in srgb, var(--gray-400) 35%, transparent);
        }
        .oa-card-title-wrap { display: flex; align-items: center; gap: .75rem; min-width: 0; }
        .oa-card-icon {
            flex: none; width: 2.4rem; height: 2.4rem; border-radius: 9999px; display: grid; place-items: center;
            color: #fff;
            background: linear-gradient(135deg, var(--primary-500), color-mix(in srgb, var(--primary-500) 55%, #8b5cf6));
            box-shadow: 0 6px 14px -6px color-mix(in srgb, var(--primary-500) 60%, transparent);
        }
        .oa-card-icon svg { width: 1.2rem; height: 1.2rem; }
        .oa-card-title { font-size: 1rem; font-weight: 700; line-height: 1.25; color: var(--gray-950); display: flex; align-items: center; gap: .5rem; flex-wrap: wrap; }
        .oa-tag {
            font-size: .62rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase;
            padding: .12rem .5rem; border-radius: 9999px;
            color: var(--primary-600);
            background: color-mix(in srgb, var(--primary-500) 12%, transparent);
        }
        .oa-card-desc { font-size: .78rem; color: var(--gray-500); line-height: 1.3; }

        .oa-chart { position: relative; height: 18rem; }
        .oa-chart.oa-tall { height: 23rem; }
        .oa-empty {
            height: 18rem; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .5rem;
            color: var(--gray-400); font-size: .875rem; border-radius: .75rem;
            border: 1px dashed color-mix(in srgb, var(--gray-400) 55%, transparent);
        }
        .oa-empty svg { width: 2rem; height: 2rem; }

        .dark .oa-kpi { background: var(--gray-900); border-color: rgba(255,255,255,.08); box-shadow: none; }
        .dark .oa-kpi-value, .dark .oa-card-title, .dark .oa-banner-rate, .dark .oa-heading { color: #fff; }
        .dark .oa-tag { color: var(--primary-400); }
        .dark .oa-banner-legend { color: var(--gray-300); }
    </style>

    <div class="oa-wrap">
        <h2 class="oa-heading">Outstanding Analysis</h2>
        <div class="oa-intro">
            <span class="oa-dot"></span>
            <span>{{ $reportDescription }}</span>
        </div>

        <div class="oa-banner">
            <div class="oa-banner-top">
                <div class="oa-banner-title">Collection rate</div>
                <div class="oa-banner-rate">{{ $collectionRate }}%<small>of {{ $currency }} {{ number_format($amount, 2) }} collected</small></div>
            </div>
            <div class="oa-bar">
                <i class="oa-paid" style="width: {{ $collectionRate }}%"></i>
                <i class="oa-due" style="width: {{ $outstandingRate }}%"></i>
            </div>
            <div class="oa-banner-legend">
                <span><i style="background:#22c55e"></i> Paid {{ $currency }} {{ number_format($paid, 2) }}</span>
                <span><i style="background:#ef4444"></i> Outstanding {{ $currency }} {{ number_format($balance, 2) }}</span>
            </div>
        </div>

        <div class="oa-kpis">
            @foreach ($kpiData as $label => $value)
                @php
                    $meta = $kpiMeta[$label] ?? ['icon' => 'heroicon-o-chart-pie', 'tone' => 'blue', 'hint' => ''];
                @endphp
                <div class="oa-kpi" data-tone="{{ $meta['tone'] }}">
                    <div class="oa-kpi-mark">
                        <x-filament::icon :icon="$meta['icon']" />
                    </div>
                    <div class="oa-kpi-label"><i></i>{{ $label }}</div>
                    <div class="oa-kpi-value">
                        @if (in_array($label, ['Total Amount', 'Total Paid', 'Total Balance']))
                            <span class="oa-kpi-cur">{{ $currency }}</span>{{ number_format((float) $value, 2) }}
                        @else
                            {{ number_format((float) $value, 0) }}
                        @endif
                    </div>
                    <div class="oa-kpi-hint">{{ $meta['hint'] }}</div>
                </div>
            @endforeach
        </div>

        <div class="oa-grid">
            @foreach ($order as $id)
                @continue(! isset($charts[$id]))
                @php
                    $chart = $charts[$id];
                    $cm = $chartMeta[$id];
                    $hasData = ! empty($chart['data']['values']) && collect($chart['data']['values'])->sum() != 0;
                    if (!empty($chart['data']['datasets'])) {
                        $hasData = collect($chart['data']['datasets'])->every(fn($d) => !empty($d['data']));
                    }
                    if ($id === 'paymentTimelinessChart') {
                        $hasData = ! empty($chart['data']['labels']) && ! empty($chart['data']['values']);
                    }
                @endphp

                <div class="oa-span-{{ $cm['span'] }}">
                    <x-filament::section>
                        <div class="oa-card-head">
                            <div class="oa-card-title-wrap">
                                <div class="oa-card-icon">
                                    <x-filament::icon :icon="$cm['icon']" />
                                </div>
                                <div style="min-width: 0;">
                                    <div class="oa-card-title">{{ $chart['title'] }} <span class="oa-tag">{{ $cm['tag'] }}</span></div>
                                    <div class="oa-card-desc">{{ $cm['desc'] }}</div>
                                </div>
                            </div>
                        </div>

                        @if ($hasData)
                            <div
                                class="oa-chart {{ $cm['tall'] ? 'oa-tall' : '' }}"
                                wire:ignore
                                wire:key="{{ $id }}-{{ md5(json_encode($chart['data'])) }}"
                                x-data
                                x-init="window.oaCharts.render($refs.canvas, @js($id), @js($chart['type']), @js($chart['data']), @js($currency))"
                            >
                                <canvas x-ref="canvas"></canvas>
                            </div>
                        @else
                            <div class="oa-empty">
                                <x-filament::icon icon="heroicon-o-chart-bar" />
                                <span>No data for the selected filters</span>
                            </div>
                        @endif
                    </x-filament::section>
                </div>
            @endforeach
        </div>
    </div>
</x-filament-widgets::widget>
