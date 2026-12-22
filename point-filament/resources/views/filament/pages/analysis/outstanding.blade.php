@php
    $currency = app(\App\Services\CurrentContext::class)->currencyCode();
    $kpiData = $this->getKpiData();
    $charts = collect($this->getChartData())->keyBy('id');

    // Collection rate banner (Paid / Amount), computed from the existing KPIs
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

    // 'tag' = small category pill shown in the card header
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

<x-filament-panels::page>
    <x-slot name="heading">
        {{ $this->getTitle() }}
    </x-slot>

    <style>
        .oa-wrap { display: flex; flex-direction: column; gap: 1.5rem; }

        .oa-intro { display: flex; align-items: center; gap: .75rem; font-size: .875rem; color: var(--gray-500); margin-top: -.5rem; }
        .oa-intro .oa-dot {
            width: .5rem; height: .5rem; border-radius: 9999px; flex: none;
            background: var(--primary-500);
            box-shadow: 0 0 0 4px color-mix(in srgb, var(--primary-500) 20%, transparent);
        }

        /* ---------- Collection banner (unique to this page) ---------- */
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

        /* ---------- KPI cards: top gradient strip + watermark icon ---------- */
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

        /* ---------- Chart grid ---------- */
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
        .oa-card-action { flex: none; }

        .oa-chart { position: relative; height: 18rem; }
        .oa-chart.oa-tall { height: 23rem; }
        .oa-empty {
            height: 18rem; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .5rem;
            color: var(--gray-400); font-size: .875rem; border-radius: .75rem;
            border: 1px dashed color-mix(in srgb, var(--gray-400) 55%, transparent);
        }
        .oa-empty svg { width: 2rem; height: 2rem; }

        /* ---------- Table header ---------- */
        .oa-table-head {
            display: flex; align-items: center; gap: .85rem; margin-bottom: .9rem;
            padding: .75rem 1rem; border-radius: 1rem;
            background: color-mix(in srgb, var(--primary-500) 6%, transparent);
            border: 1px solid color-mix(in srgb, var(--primary-500) 16%, transparent);
        }
        .oa-table-icon {
            width: 2.6rem; height: 2.6rem; border-radius: 9999px; display: grid; place-items: center; flex: none; color: #fff;
            background: linear-gradient(135deg, var(--primary-500), color-mix(in srgb, var(--primary-500) 55%, #8b5cf6));
            box-shadow: 0 8px 18px -6px color-mix(in srgb, var(--primary-500) 55%, transparent);
        }
        .oa-table-icon svg { width: 1.35rem; height: 1.35rem; }
        .oa-table-head h3 { font-size: 1.1rem; font-weight: 700; color: var(--gray-950); line-height: 1.2; }
        .oa-table-head p { font-size: .8rem; color: var(--gray-500); }
        .oa-live {
            margin-left: auto; display: inline-flex; align-items: center; gap: .45rem; padding: .3rem .7rem; border-radius: 9999px;
            font-size: .72rem; font-weight: 600; color: #15803d; background: rgba(34,197,94,.12);
        }
        .oa-live i { width: .45rem; height: .45rem; border-radius: 9999px; background: #22c55e; animation: oa-pulse 1.8s ease-in-out infinite; }
        @keyframes oa-pulse { 0%,100% { box-shadow: 0 0 0 0 rgba(34,197,94,.5); } 50% { box-shadow: 0 0 0 5px rgba(34,197,94,0); } }

        /* Modal form spacing */
        .oa-field { display: flex; flex-direction: column; gap: .45rem; }
        .oa-field label { font-size: .85rem; font-weight: 600; color: var(--gray-700); }
        .oa-field small { font-size: .75rem; color: var(--gray-500); }

        /* ---------- Table styling ---------- */
        .oa-table .fi-ta-ctn {
            border-radius: 1.1rem; overflow: hidden;
            border: 1px solid color-mix(in srgb, var(--gray-950) 7%, transparent);
            box-shadow: 0 1px 3px rgba(0,0,0,.05), 0 18px 40px -22px color-mix(in srgb, var(--primary-500) 45%, transparent);
        }
        .oa-table table { border-collapse: separate; border-spacing: 0; }
        .oa-table thead th {
            background: linear-gradient(180deg,
                color-mix(in srgb, var(--primary-500) 10%, transparent),
                color-mix(in srgb, var(--primary-500) 3%, transparent));
            border-bottom: 2px solid color-mix(in srgb, var(--primary-500) 30%, transparent);
            padding-top: .15rem; padding-bottom: .15rem;
        }
        .oa-table thead th, .oa-table thead th * {
            font-size: .7rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase;
        }
        .oa-table tbody tr { transition: background .15s ease; }
        .oa-table tbody tr:hover { background: color-mix(in srgb, var(--primary-500) 6%, transparent); }
        .oa-table tbody td { font-variant-numeric: tabular-nums; }
        .oa-table tbody tr:not(:last-child) td { border-bottom: 1px dashed color-mix(in srgb, var(--gray-400) 30%, transparent); }
        .oa-table tbody td:first-child { box-shadow: inset 3px 0 0 transparent; transition: box-shadow .15s ease; }
        .oa-table tbody tr:hover td:first-child { box-shadow: inset 3px 0 0 var(--primary-500); }
        .oa-table .fi-input-wrp, .oa-table .fi-select-input { border-radius: .75rem; }
        .oa-table .fi-badge { border-radius: 9999px; font-weight: 600; }

        /* ---------- Dark mode ---------- */
        .dark .oa-kpi { background: var(--gray-900); border-color: rgba(255,255,255,.08); box-shadow: none; }
        .dark .oa-kpi-value, .dark .oa-table-head h3, .dark .oa-card-title, .dark .oa-banner-rate { color: #fff; }
        .dark .oa-tag { color: var(--primary-400); }
        .dark .oa-field label { color: var(--gray-200); }
        .dark .oa-banner-legend { color: var(--gray-300); }
        .dark .oa-live { color: #86efac; }
        .dark .oa-table .fi-ta-ctn { border-color: rgba(255,255,255,.08); }
    </style>

    <div class="oa-wrap">

        {{-- Intro --}}
        <div class="oa-intro">
            <span class="oa-dot"></span>
            <span>{{ $this->reportDescription() }}</span>
        </div>

        {{-- Collection banner --}}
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

        {{-- KPI cards --}}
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

        {{-- Charts --}}
        <div class="oa-grid">
            @foreach ($order as $id)
                @continue(! isset($charts[$id]))
                @php
                    $chart = $charts[$id];
                    $cm = $chartMeta[$id];
                    $hasData = ! empty($chart['data']['values']) && collect($chart['data']['values'])->sum() != 0;
                    // For line charts with datasets, check differently
                    if (!empty($chart['data']['datasets'])) {
                        $hasData = collect($chart['data']['datasets'])->every(fn($d) => !empty($d['data']));
                    }
                    // For payment timeliness, check if there are any labels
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
                            @if ($cm['filter'])
                                <div class="oa-card-action">
                                    <x-filament::button
                                        color="gray"
                                        size="sm"
                                        icon="heroicon-o-funnel"
                                        :badge="$this->isChartFiltered($cm['filter']) ? '1' : null"
                                        badge-color="primary"
                                        x-on:click="$dispatch('open-modal', { id: 'filter-{{ $cm['filter'] }}' })"
                                    >
                                        Filter
                                    </x-filament::button>
                                </div>
                            @endif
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

        {{-- Data table --}}
        <div>
            <div class="oa-table-head">
                <div class="oa-table-icon">
                    <x-filament::icon icon="heroicon-o-table-cells" />
                </div>
                <div>
                    <h3>Detailed Records</h3>
                    <p>Filter, search and sort the invoice data</p>
                </div>
                <span class="oa-live"><i></i> Live data</span>
            </div>

            <div class="oa-table">
                {{ $this->table }}
            </div>
        </div>
    </div>

    {{-- Aging filter modal --}}
    <x-filament::modal id="filter-aging" width="md" icon="heroicon-o-funnel" icon-color="primary" heading="Outstanding Aging options" description="Choose how to group outstanding invoices by age.">
        <div class="oa-field">
            <label for="oa-aging-group">Group by</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="oa-aging-group" wire:model.live="agingGroup">
                    <option value="created">Invoice creation date</option>
                    <option value="days">Days outstanding</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <small>Group invoices by when they were created or by days since creation.</small>
        </div>

        <x-slot name="footerActions">
            <x-filament::button x-on:click="$dispatch('close-modal', { id: 'filter-aging' })">Done</x-filament::button>
            <x-filament::button color="gray" wire:click="resetChartFilter('aging')">Reset</x-filament::button>
        </x-slot>
    </x-filament::modal>

    <script>
        window.oaCharts = window.oaCharts || {
            _loading: null,
            instances: {},

            load() {
                if (window.Chart) return Promise.resolve();
                if (this._loading) return this._loading;
                this._loading = new Promise((resolve, reject) => {
                    const s = document.createElement('script');
                    s.src = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js';
                    s.onload = resolve;
                    s.onerror = reject;
                    document.head.appendChild(s);
                });
                return this._loading;
            },

            palette: ['#3b82f6', '#22c55e', '#f59e0b', '#ef4444', '#a855f7', '#14b8a6', '#ec4899', '#64748b'],

            money(v, currency, compact = false) {
                try {
                    return new Intl.NumberFormat(undefined, {
                        style: 'currency', currency,
                        notation: compact ? 'compact' : 'standard',
                        maximumFractionDigits: compact ? 1 : 0,
                    }).format(v);
                } catch (e) {
                    return currency + ' ' + Number(v).toLocaleString();
                }
            },

            render(canvas, id, type, data, currency) {
                this.load().then(() => {
                    const self = this;

                    if (self.instances[id]) {
                        self.instances[id].destroy();
                        delete self.instances[id];
                    }
                    const existing = Chart.getChart(canvas);
                    if (existing) existing.destroy();

                    const dark = document.documentElement.classList.contains('dark');
                    const text = dark ? '#9ca3af' : '#6b7280';
                    const grid = dark ? 'rgba(255,255,255,.07)' : 'rgba(0,0,0,.06)';
                    const surface = dark ? '#111827' : '#ffffff';
                    const strong = dark ? '#f9fafb' : '#111827';

                    const labels = data.labels || [];
                    const values = (data.values || []).map(Number);
                    const datasets = data.datasets || [];
                    const isRound = type === 'doughnut' || type === 'pie';
                    const isPercent = id === 'paymentTimelinessChart';
                    const horizontal = id === 'outstandingByCustomerChart' || id === 'topHighValueOutstandingChart';
                    const total = values.reduce((a, b) => a + b, 0);

                    const fmt = (v) => isPercent ? Number(v).toLocaleString(undefined, { maximumFractionDigits: 1 }) + '%' : self.money(v, currency);
                    const categoryTick = function (value) { return this.getLabelForValue(value); };
                    const moneyTick = (v) => isPercent ? v + '%' : self.money(v, currency, true);

                    const tooltip = {
                        backgroundColor: surface, titleColor: strong, bodyColor: text,
                        borderColor: grid, borderWidth: 1, padding: 12, cornerRadius: 10, boxPadding: 4,
                        callbacks: {
                            label: (c) => {
                                const v = horizontal ? c.parsed.x : (c.parsed.y ?? c.parsed);
                                const name = c.dataset.label ? c.dataset.label + ': ' : ' ';
                                const share = isRound && total ? `  (${((v / total) * 100).toFixed(1)}%)` : '';
                                return name + fmt(v) + share;
                            },
                        },
                    };

                    const common = {
                        responsive: true, maintainAspectRatio: false,
                        animation: { duration: 600, easing: 'easeOutQuart' },
                    };

                    let config;

                    if (isRound) {
                        config = {
                            type,
                            data: {
                                labels,
                                datasets: [{
                                    data: values,
                                    backgroundColor: self.palette.slice(0, values.length),
                                    borderColor: surface, borderWidth: 3, spacing: 2, borderRadius: 6, hoverOffset: 8,
                                }],
                            },
                            options: {
                                responsive: true, maintainAspectRatio: false, cutout: type === 'doughnut' ? '68%' : 0,
                                plugins: {
                                    legend: { position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14 } },
                                    tooltip,
                                },
                            },
                            plugins: type === 'doughnut' && !isPercent ? [{
                                id: 'centerText',
                                afterDraw(chart) {
                                    const { ctx, chartArea: { left, right, top, bottom } } = chart;
                                    const cx = (left + right) / 2, cy = (top + bottom) / 2;
                                    ctx.save();
                                    ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
                                    ctx.fillStyle = text; ctx.font = '500 12px sans-serif';
                                    ctx.fillText('Total', cx, cy - 12);
                                    ctx.fillStyle = strong; ctx.font = '700 18px sans-serif';
                                    ctx.fillText(self.money(total, currency, true), cx, cy + 10);
                                    ctx.restore();
                                },
                            }] : [],
                        };
                    } else if (datasets.length > 0) {
                        // Multi-series (trends / monthly comparison)
                        config = {
                            type,
                            data: {
                                labels,
                                datasets: datasets.map((ds, i) => {
                                    const color = self.palette[i % self.palette.length];
                                    return {
                                        ...ds,
                                        borderColor: color,
                                        backgroundColor: type === 'line' ? color + '22' : color,
                                        borderWidth: type === 'line' ? 3 : 0,
                                        tension: 0.4,
                                        fill: type === 'line',
                                        pointRadius: type === 'line' ? 3 : 0,
                                        pointHoverRadius: 6,
                                        pointBackgroundColor: surface,
                                        pointBorderColor: color,
                                        pointBorderWidth: 2,
                                        borderRadius: type === 'bar' ? 8 : 0,
                                        borderSkipped: false,
                                        maxBarThickness: 40,
                                    };
                                }),
                            },
                            options: {
                                ...common,
                                interaction: { mode: 'index', intersect: false },
                                plugins: {
                                    legend: { display: datasets.length > 1, position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14 } },
                                    tooltip,
                                },
                                scales: {
                                    x: { grid: { display: false }, border: { display: false }, ticks: { color: text, maxRotation: 0, autoSkip: true, callback: categoryTick } },
                                    y: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text, callback: moneyTick } },
                                },
                            },
                        };
                    } else if (horizontal) {
                        // Ranked lists: #1 is solid, the rest fade
                        config = {
                            type: 'bar',
                            data: {
                                labels,
                                datasets: [{
                                    data: values,
                                    backgroundColor: values.map((_, i) => `rgba(239,68,68,${Math.max(0.3, 1 - i * 0.075)})`),
                                    borderRadius: 8, borderSkipped: false, maxBarThickness: 22,
                                }],
                            },
                            options: {
                                ...common, indexAxis: 'y',
                                plugins: { legend: { display: false }, tooltip },
                                scales: {
                                    x: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text, maxTicksLimit: 6, callback: moneyTick } },
                                    y: { grid: { display: false }, border: { display: false }, ticks: { color: text, callback: categoryTick } },
                                },
                            },
                        };
                    } else {
                        // Single series bar / line (e.g. aging bands)
                        const isLine = type === 'line';
                        config = {
                            type,
                            data: {
                                labels,
                                datasets: [{
                                    data: values,
                                    borderColor: '#3b82f6',
                                    borderWidth: isLine ? 3 : 0,
                                    tension: 0.4,
                                    fill: isLine,
                                    backgroundColor: isLine
                                        ? 'rgba(59,130,246,.18)'
                                        : values.map((_, i) => self.palette[i % self.palette.length]),
                                    pointRadius: isLine ? 3 : 0,
                                    pointHoverRadius: 6,
                                    pointBackgroundColor: surface,
                                    pointBorderColor: '#3b82f6',
                                    pointBorderWidth: 2,
                                    borderRadius: 10, borderSkipped: false, maxBarThickness: 52,
                                }],
                            },
                            options: {
                                ...common,
                                plugins: { legend: { display: false }, tooltip },
                                scales: {
                                    x: { grid: { display: false }, border: { display: false }, ticks: { color: text, maxRotation: 0, autoSkip: true, callback: categoryTick } },
                                    y: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text, callback: moneyTick } },
                                },
                            },
                        };
                    }

                    self.instances[id] = new Chart(canvas.getContext('2d'), config);
                });
            },
        };
    </script>
</x-filament-panels::page>