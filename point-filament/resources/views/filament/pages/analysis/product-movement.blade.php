@php
    $kpiData = $this->getKpiData();
    $charts = collect($this->getChartData())->keyBy('id');

    $totalProducts = max((int) ($kpiData['Total Products'] ?? 0), 0);
    $share = fn ($n) => $totalProducts > 0 ? round(($n / $totalProducts) * 100, 1) : 0;

    // 'share' => show "% of all products" progress bar under the value
    $kpiMeta = [
        'Total Products'     => ['icon' => 'heroicon-o-cube',                'tone' => 'blue',  'hint' => 'Products in inventory',      'share' => false],
        'Total Stock'        => ['icon' => 'heroicon-o-cube-transparent',    'tone' => 'green', 'hint' => 'Units across all branches',  'share' => false],
        'Low Stock Products' => ['icon' => 'heroicon-o-exclamation-triangle', 'tone' => 'amber', 'hint' => 'of products running low',    'share' => true],
        'No Stock Products'  => ['icon' => 'heroicon-o-x-circle',            'tone' => 'red',   'hint' => 'of products out of stock',   'share' => true],
    ];

    $chartMeta = [
        'topSellingChart'           => ['icon' => 'heroicon-o-trophy',  'desc' => 'Top 10 products by units sold', 'span' => 12, 'tall' => true, 'filter' => null],
        'fastMovingChart'           => ['icon' => 'heroicon-o-bolt',    'desc' => 'Top 10 fast moving products', 'span' => 6, 'tall' => false, 'filter' => 'fast'],
        'slowMovingChart'           => ['icon' => 'heroicon-o-clock',   'desc' => 'Top 10 slow moving products', 'span' => 6, 'tall' => false, 'filter' => 'slow'],
        'productSalesTrendChart'     => ['icon' => 'heroicon-o-chart-bar', 'desc' => 'Top products sales over time', 'span' => 12, 'tall' => false, 'filter' => 'trend'],
        'stockAgingChart'           => ['icon' => 'heroicon-o-clock',   'desc' => 'How many products sit in each band', 'span' => 6, 'tall' => false, 'filter' => null],
        'categoryDistributionChart'   => ['icon' => 'heroicon-o-squares-2x2', 'desc' => 'Products by category', 'span' => 6, 'tall' => false, 'filter' => null],
        'inventoryValueChart'      => ['icon' => 'heroicon-o-scale',   'desc' => 'Units in stock per category', 'span' => 12, 'tall' => true, 'filter' => null],
    ];
    $order = ['topSellingChart', 'fastMovingChart', 'slowMovingChart', 'productSalesTrendChart', 'stockAgingChart', 'categoryDistributionChart', 'inventoryValueChart'];
@endphp

<x-filament-panels::page>
    <x-slot name="heading">
        {{ $this->getTitle() }}
    </x-slot>

    <style>
        .pm-wrap { display: flex; flex-direction: column; gap: 1.5rem; }

        .pm-intro { display: flex; align-items: center; gap: .75rem; font-size: .875rem; color: var(--gray-500); margin-top: -.5rem; }
        .pm-intro .pm-dot {
            width: .5rem; height: .5rem; border-radius: 9999px; flex: none;
            background: var(--primary-500);
            box-shadow: 0 0 0 4px color-mix(in srgb, var(--primary-500) 20%, transparent);
        }

        /* ---------- Legend strip (unique to this page) ---------- */
        .pm-legend {
            display: flex; flex-wrap: wrap; align-items: center; gap: .6rem;
            padding: .6rem .9rem; border-radius: .9rem;
            background: color-mix(in srgb, var(--primary-500) 5%, transparent);
            border: 1px dashed color-mix(in srgb, var(--primary-500) 28%, transparent);
            font-size: .75rem; color: var(--gray-600);
        }
        .pm-legend b { font-weight: 700; text-transform: uppercase; letter-spacing: .06em; font-size: .68rem; color: var(--gray-500); margin-right: .25rem; }
        .pm-legend span.pm-lg { display: inline-flex; align-items: center; gap: .4rem; font-weight: 600; }
        .pm-legend i { width: .6rem; height: .6rem; border-radius: .2rem; display: inline-block; }

        /* ---------- KPI cards: left accent bar + share meter ---------- */
        .pm-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 1rem; }
        .pm-kpi {
            --tone: #3b82f6;
            container-type: inline-size;
            position: relative; overflow: hidden;
            display: flex; flex-direction: column; gap: .7rem;
            padding: 1.1rem 1.15rem 1.1rem 1.4rem; border-radius: 1rem;
            background: #fff;
            border: 1px solid color-mix(in srgb, var(--gray-950) 7%, transparent);
            box-shadow: 0 1px 2px rgba(0,0,0,.04);
            transition: transform .15s ease, box-shadow .15s ease;
        }
        .pm-kpi::before {
            content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: .35rem;
            background: linear-gradient(180deg, var(--tone), color-mix(in srgb, var(--tone) 40%, transparent));
        }
        .pm-kpi::after {
            content: ''; position: absolute; right: -2.5rem; bottom: -2.5rem; width: 7rem; height: 7rem; border-radius: 1.5rem;
            transform: rotate(18deg);
            background: color-mix(in srgb, var(--tone) 9%, transparent);
            pointer-events: none;
        }
        .pm-kpi:hover { transform: translateY(-3px); box-shadow: 0 12px 28px -8px color-mix(in srgb, var(--tone) 35%, transparent); }
        .pm-kpi[data-tone="green"]  { --tone: #22c55e; }
        .pm-kpi[data-tone="amber"]  { --tone: #f59e0b; }
        .pm-kpi[data-tone="red"]    { --tone: #ef4444; }
        .pm-kpi-top { display: flex; align-items: center; justify-content: space-between; gap: .75rem; position: relative; z-index: 1; }
        .pm-kpi-label { font-size: .7rem; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: var(--gray-500); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .pm-kpi-icon {
            flex: none; width: 2.1rem; height: 2.1rem; border-radius: .6rem; display: grid; place-items: center;
            background: color-mix(in srgb, var(--tone) 14%, transparent); color: var(--tone);
        }
        .pm-kpi-icon svg { width: 1.15rem; height: 1.15rem; }
        .pm-kpi-value {
            position: relative; z-index: 1;
            font-size: clamp(1.1rem, 9cqw, 1.8rem);
            line-height: 1.1; font-weight: 800; color: var(--gray-950);
            font-variant-numeric: tabular-nums; white-space: nowrap;
        }
        .pm-kpi-foot { position: relative; z-index: 1; display: flex; flex-direction: column; gap: .35rem; }
        .pm-kpi-hint { font-size: .72rem; color: var(--gray-400); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .pm-meter { height: .35rem; border-radius: 9999px; background: color-mix(in srgb, var(--tone) 15%, transparent); overflow: hidden; }
        .pm-meter i { display: block; height: 100%; border-radius: 9999px; background: var(--tone); }
        .pm-kpi-hint strong { color: var(--tone); font-weight: 700; }

        /* ---------- Chart grid ---------- */
        .pm-grid { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 1rem; }
        .pm-span-12 { grid-column: span 12; min-width: 0; }
        .pm-span-6 { grid-column: span 6; min-width: 0; }
        @media (max-width: 1100px) { .pm-span-6, .pm-span-12 { grid-column: span 12; } }

        .pm-card-head { display: flex; align-items: center; gap: .75rem; margin-bottom: 1.1rem; }
        .pm-card-no {
            flex: none; min-width: 2.4rem; height: 2.4rem; padding: 0 .4rem; border-radius: .7rem; display: grid; place-items: center;
            font-size: .72rem; font-weight: 800; letter-spacing: .04em; color: #fff;
            background: linear-gradient(135deg, var(--primary-500), color-mix(in srgb, var(--primary-500) 55%, #8b5cf6));
            box-shadow: 0 6px 14px -6px color-mix(in srgb, var(--primary-500) 60%, transparent);
        }
        .pm-card-title { font-size: 1rem; font-weight: 700; line-height: 1.25; color: var(--gray-950); }
        .pm-card-desc { font-size: .78rem; color: var(--gray-500); line-height: 1.3; }
        .pm-card-ico { margin-left: auto; flex: none; color: var(--gray-400); display: flex; align-items: center; gap: 0.5rem; }
        .pm-card-ico svg { width: 1.35rem; height: 1.35rem; }

        /* Card header: icon + title on the left, action on the right, ONE row */
        .pm-card-head {
            display: flex; align-items: center; justify-content: space-between;
            gap: 1rem; margin-bottom: 1.1rem;
        }
        .pm-card-title-wrap { display: flex; align-items: center; gap: .75rem; min-width: 0; }
        .pm-card-action { flex: none; }

        .pm-chart { position: relative; height: 18rem; }
        .pm-chart.pm-tall { height: 22rem; }
        .pm-span-6 .pm-chart { height: 20rem; }

        .pm-tables-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1.5rem; }
        @media (max-width: 1100px) { .pm-tables-grid { grid-template-columns: 1fr; } }

        .pm-table-container { background: #1f2937; border-radius: 1rem; padding: 1rem; }
        .pm-data-table { width: 100%; border-collapse: collapse; }
        .pm-data-table th { text-align: left; padding: 0.75rem; border-bottom: 2px solid #374151; font-weight: 600; color: #e5e7eb; }
        .pm-data-table td { padding: 0.75rem; border-bottom: 1px solid #374151; color: #d1d5db; }
        .pm-data-table tr:hover { background: #374151; }
        .pm-pagination { display: flex; gap: 0.5rem; justify-content: center; margin-top: 1rem; }
        .pm-pagination a { padding: 0.5rem 0.75rem; border: 1px solid #4b5563; border-radius: 0.375rem; text-decoration: none; color: #e5e7eb; }
        .pm-pagination a:hover { background: #374151; }
        .pm-pagination .page-item.active a { background: #3b82f6; color: white; border-color: #3b82f6; }
        .pm-empty {
            height: 18rem; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .5rem;
            color: var(--gray-400); font-size: .875rem; border-radius: .75rem;
            border: 1px dashed color-mix(in srgb, var(--gray-400) 55%, transparent);
        }
        .pm-empty svg { width: 2rem; height: 2rem; }

        /* ---------- Table header ---------- */
        .pm-table-head { display: flex; align-items: center; gap: .85rem; margin-bottom: .9rem; }
        .pm-table-icon {
            width: 2.75rem; height: 2.75rem; border-radius: .85rem; display: grid; place-items: center; flex: none; color: #fff;
            background: linear-gradient(135deg, var(--primary-500), color-mix(in srgb, var(--primary-500) 55%, #8b5cf6));
            box-shadow: 0 8px 18px -6px color-mix(in srgb, var(--primary-500) 55%, transparent);
        }
        .pm-table-icon svg { width: 1.4rem; height: 1.4rem; }
        .pm-table-head h3 { font-size: 1.1rem; font-weight: 700; color: var(--gray-950); line-height: 1.2; }
        .pm-table-head p { font-size: .8rem; color: var(--gray-500); }

        /* ---------- Table styling ---------- */
        .pm-table .fi-ta-ctn {
            border-radius: 1.1rem; overflow: hidden;
            border: 1px solid color-mix(in srgb, var(--gray-950) 7%, transparent);
            box-shadow: 0 1px 3px rgba(0,0,0,.05), 0 18px 40px -22px color-mix(in srgb, var(--primary-500) 45%, transparent);
        }
        .pm-table table { border-collapse: separate; border-spacing: 0; }
        .pm-table thead th {
            background: linear-gradient(180deg,
                color-mix(in srgb, var(--primary-500) 10%, transparent),
                color-mix(in srgb, var(--primary-500) 3%, transparent));
            border-bottom: 2px solid color-mix(in srgb, var(--primary-500) 30%, transparent);
            padding-top: .15rem; padding-bottom: .15rem;
        }
        .pm-table thead th, .pm-table thead th * {
            font-size: .7rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase;
        }
        .pm-table tbody tr { transition: background .15s ease; }
        .pm-table tbody tr:hover { background: color-mix(in srgb, var(--primary-500) 6%, transparent); }
        .pm-table tbody td { font-variant-numeric: tabular-nums; }
        .pm-table tbody tr:not(:last-child) td { border-bottom: 1px dashed color-mix(in srgb, var(--gray-400) 30%, transparent); }
        .pm-table tbody td:first-child { box-shadow: inset 3px 0 0 transparent; transition: box-shadow .15s ease; }
        .pm-table tbody tr:hover td:first-child { box-shadow: inset 3px 0 0 var(--primary-500); }
        .pm-table .fi-input-wrp, .pm-table .fi-select-input { border-radius: .75rem; }
        .pm-table .fi-badge { border-radius: 9999px; font-weight: 600; }

        /* ---------- Dark mode ---------- */
        .dark .pm-kpi { background: var(--gray-900); border-color: rgba(255,255,255,.08); box-shadow: none; }
        .dark .pm-kpi-value, .dark .pm-table-head h3, .dark .pm-card-title { color: #fff; }
        .dark .pm-legend { color: var(--gray-300); }
        .dark .pm-table .fi-ta-ctn { border-color: rgba(255,255,255,.08); }
    </style>

    <div class="pm-wrap">

        {{-- Intro --}}
        <div class="pm-intro">
            <span class="pm-dot"></span>
            <span>{{ $this->reportDescription() }}</span>
        </div>

        {{-- Stock level legend --}}
        <div class="pm-legend">
            <b>Stock levels</b>
            <span class="pm-lg"><i style="background:#22c55e"></i> High</span>
            <span class="pm-lg"><i style="background:#3b82f6"></i> Medium</span>
            <span class="pm-lg"><i style="background:#f59e0b"></i> Low (1–10)</span>
            <span class="pm-lg"><i style="background:#ef4444"></i> None</span>
        </div>

        {{-- KPI cards --}}
        <div class="pm-kpis">
            @foreach ($kpiData as $label => $value)
                @php
                    $meta = $kpiMeta[$label] ?? ['icon' => 'heroicon-o-chart-pie', 'tone' => 'blue', 'hint' => '', 'share' => false];
                    $pct = $meta['share'] ? $share((float) $value) : null;
                @endphp
                <div class="pm-kpi" data-tone="{{ $meta['tone'] }}">
                    <div class="pm-kpi-top">
                        <div class="pm-kpi-label">{{ $label }}</div>
                        <div class="pm-kpi-icon">
                            <x-filament::icon :icon="$meta['icon']" />
                        </div>
                    </div>
                    <div class="pm-kpi-value">{{ number_format((float) $value, 0) }}</div>
                    <div class="pm-kpi-foot">
                        @if ($meta['share'])
                            <div class="pm-meter"><i style="width: {{ min(100, $pct) }}%"></i></div>
                            <div class="pm-kpi-hint"><strong>{{ $pct }}%</strong> {{ $meta['hint'] }}</div>
                        @else
                            <div class="pm-kpi-hint">{{ $meta['hint'] }}</div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Charts --}}
        <div class="pm-grid">
            @foreach ($order as $i => $id)
                @continue(! isset($charts[$id]))
                @php
                    $chart = $charts[$id];
                    $cm = $chartMeta[$id];
                    // Check for different data structures
                    if ($id === 'productSalesTrendChart') {
                        $hasData = ! empty($chart['data']['datasets']) && count($chart['data']['datasets']) > 0;
                    } else {
                        $hasData = ! empty($chart['data']['values']) && collect($chart['data']['values'])->sum() > 0;
                    }
                @endphp

                <div class="pm-span-{{ $cm['span'] }}">
                    <x-filament::section>

                        {{-- Header: icon + title + Filter button, all on ONE row --}}
                        <div class="pm-card-head">
                            <div class="pm-card-title-wrap">
                                <div class="pm-card-no">{{ str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) }}</div>
                                <div style="min-width: 0;">
                                    <div class="pm-card-title">{{ $chart['title'] }}</div>
                                    <div class="pm-card-desc">{{ $cm['desc'] }}</div>
                                </div>
                            </div>

                            @if ($cm['filter'])
                                <div class="pm-card-action">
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
                                class="pm-chart {{ $cm['tall'] ? 'pm-tall' : '' }}"
                                wire:ignore
                                wire:key="{{ $id }}-{{ md5(json_encode($chart['data'])) }}"
                                x-data
                                x-init="window.pmCharts.render($refs.canvas, @js($id), @js($chart['data']))"
                            >
                                <canvas x-ref="canvas"></canvas>
                            </div>
                        @else
                            <div class="pm-empty">
                                <x-filament::icon icon="heroicon-o-chart-bar" />
                                <span>No data for the selected filters</span>
                            </div>
                        @endif
                    </x-filament::section>
                </div>
            @endforeach
        </div>

        {{-- Data tables --}}
        <div class="pm-tables-grid">
            {{-- Zero Stock Table --}}
            <div>
                <div class="pm-table-head">
                    <div class="pm-table-icon">
                        <x-filament::icon icon="heroicon-o-x-circle" />
                    </div>
                    <div>
                        <h3>Zero Stock Products</h3>
                        <p>Products with no stock available</p>
                    </div>
                </div>
                <div class="pm-table">
                    <livewire:zero-stock-table />
                </div>
            </div>

            {{-- Non-Moving Stock Table --}}
            <div>
                <div class="pm-table-head">
                    <div class="pm-table-icon">
                        <x-filament::icon icon="heroicon-o-clock" />
                    </div>
                    <div>
                        <h3>Non-Moving / Dead Stock</h3>
                        <p>Products that haven't sold in the selected period</p>
                    </div>
                </div>
                <div class="pm-table">
                    <livewire:non-moving-stock-table />
                </div>
            </div>
        </div>
    </div>

    <script>
        window.pmCharts = window.pmCharts || {
            _loading: null,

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

            // Fixed colour per stock level label so colours always mean the same thing
            levelColor: {
                'High Stock': '#22c55e',
                'Medium Stock': '#3b82f6',
                'Low Stock': '#f59e0b',
                'No Stock': '#ef4444',
            },

            num(v, compact = false) {
                return new Intl.NumberFormat(undefined, {
                    notation: compact ? 'compact' : 'standard',
                    maximumFractionDigits: compact ? 1 : 0,
                }).format(v);
            },

            render(canvas, id, data) {
                this.load().then(() => {
                    const existing = Chart.getChart(canvas);
                    if (existing) existing.destroy();

                    const self = this;
                    const dark = document.documentElement.classList.contains('dark');
                    const text = dark ? '#9ca3af' : '#6b7280';
                    const grid = dark ? 'rgba(255,255,255,.07)' : 'rgba(0,0,0,.06)';
                    const surface = dark ? '#111827' : '#ffffff';
                    const strong = dark ? '#f9fafb' : '#111827';
                    const values = (data.values || []).map(Number);
                    const labels = data.labels || [];
                    const total = values.reduce((a, b) => a + b, 0);

                    const categoryTick = function (value) { return this.getLabelForValue(value); };
                    const numTick = (v) => self.num(v, true);

                    const tooltip = {
                        backgroundColor: surface, titleColor: strong, bodyColor: text,
                        borderColor: grid, borderWidth: 1, padding: 12, cornerRadius: 10, boxPadding: 4,
                        callbacks: {
                            title: (c) => {
                                // For stock aging, show descriptive title
                                if (id === 'stockAgingChart') {
                                    const count = c[0].raw;
                                    const label = c[0].label;
                                    if (label.includes('No Stock')) return `${self.num(count)} products out of stock`;
                                    if (label.includes('Low Stock')) return `${self.num(count)} products with low stock`;
                                    if (label.includes('Medium Stock')) return `${self.num(count)} products with medium stock`;
                                    if (label.includes('High Stock')) return `${self.num(count)} products with high stock`;
                                }
                                return c[0].label;
                            },
                            label: (c) => {
                                const v = c.raw;
                                // For stock aging, show percentage
                                if (id === 'stockAgingChart') {
                                    if (total > 0) {
                                        return `  (${((v / total) * 100).toFixed(1)}%)`;
                                    }
                                    return '';
                                }
                                return ' ' + self.num(v) + (total ? `  (${((v / total) * 100).toFixed(1)}%)` : '');
                            },
                        },
                    };

                    const common = {
                        responsive: true, maintainAspectRatio: false,
                        animation: { duration: 600, easing: 'easeOutQuart' },
                    };

                    // Horizontal bars (ranked lists)
                    const horizontal = (colors) => ({
                        type: 'bar',
                        data: {
                            labels,
                            datasets: [{ data: values, backgroundColor: colors, borderRadius: 8, borderSkipped: false, maxBarThickness: 24 }],
                        },
                        options: {
                            ...common, indexAxis: 'y',
                            plugins: { legend: { display: false }, tooltip },
                            scales: {
                                x: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text, maxTicksLimit: 6, callback: numTick } },
                                y: { grid: { display: false }, border: { display: false }, ticks: { color: text, callback: categoryTick } },
                            },
                        },
                    });

                    let config;

                    if (id === 'topSellingChart') {
                        // Rank fade: #1 is solid, the rest fade out
                        const colors = values.map((_, i) => `rgba(59,130,246,${Math.max(0.3, 1 - i * 0.075)})`);
                        config = horizontal(colors);
                    } else if (id === 'productSalesTrendChart') {
                        // Line chart for product sales trend
                        config = {
                            type: 'line',
                            data: {
                                labels: data.labels,
                                datasets: data.datasets.map(ds => ({
                                    label: ds.label,
                                    data: ds.data,
                                    borderColor: ds.borderColor,
                                    backgroundColor: ds.backgroundColor,
                                    tension: 0.3,
                                    fill: false,
                                })),
                            },
                            options: {
                                ...common,
                                plugins: {
                                    legend: { position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14 } },
                                    tooltip,
                                },
                                scales: {
                                    x: { grid: { display: false }, border: { display: false }, ticks: { color: text } },
                                    y: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text, callback: function(value) { return Number.isInteger(value) ? value : value.toFixed(1); } } },
                                },
                            },
                        };
                    } else if (id === 'fastMovingChart' || id === 'slowMovingChart') {
                        // Pie charts with percentages on slices
                        config = {
                            type: 'pie',
                            data: {
                                labels,
                                datasets: [{
                                    data: values,
                                    backgroundColor: self.palette.slice(0, 5),
                                    borderColor: surface, borderWidth: 2, spacing: 2, borderRadius: 6, hoverOffset: 8,
                                }],
                            },
                            options: {
                                responsive: true, maintainAspectRatio: false,
                                plugins: {
                                    legend: { display: false },
                                    tooltip,
                                },
                            },
                            plugins: [{
                                id: 'pieLabels',
                                afterDraw(chart) {
                                    const { ctx, chartArea: { left, right, top, bottom } } = chart;
                                    const centerX = (left + right) / 2;
                                    const centerY = (top + bottom) / 2;
                                    // Fixed smaller pie radius
                                    const outerRadius = 80;

                                    ctx.save();

                                    chart.data.labels.forEach((label, i) => {
                                        const meta = chart.getDatasetMeta(0);
                                        const arc = meta.data[i];
                                        if (!arc) return;

                                        const midAngle = arc.startAngle + (arc.endAngle - arc.startAngle) / 2;
                                        const pct = data.percentages?.[i] ?? 0;

                                        // Position outside the pie with more space
                                        const labelRadius = outerRadius + 55;
                                        const x = centerX + Math.cos(midAngle) * labelRadius;
                                        const y = centerY + Math.sin(midAngle) * labelRadius;

                                        // Draw line from slice to label
                                        const lineStartRadius = outerRadius + 5;
                                        const lineStartX = centerX + Math.cos(midAngle) * lineStartRadius;
                                        const lineStartY = centerY + Math.sin(midAngle) * lineStartRadius;

                                        ctx.beginPath();
                                        ctx.moveTo(lineStartX, lineStartY);
                                        ctx.lineTo(x, y);
                                        ctx.strokeStyle = text;
                                        ctx.lineWidth = 1;
                                        ctx.stroke();

                                        // Draw label in two rows
                                        const align = midAngle > Math.PI / 2 && midAngle < 3 * Math.PI / 2 ? 'right' : 'left';
                                        ctx.textAlign = align;
                                        ctx.textBaseline = 'middle';
                                        ctx.fillStyle = '#ffffff';
                                        ctx.font = 'bold 12px sans-serif';
                                        ctx.fillText(`${pct}%`, x, y - 7);
                                        ctx.font = '10px sans-serif';
                                        ctx.fillText(label, x, y + 7);
                                    });

                                    ctx.restore();
                                },
                            }],
                        };
                    } else if (id === 'categoryDistributionChart') {
                        // Pie chart with legend only (no labels on slices to prevent overlap)
                        config = {
                            type: 'pie',
                            data: {
                                labels,
                                datasets: [{
                                    data: values,
                                    backgroundColor: self.palette,
                                    borderColor: surface, borderWidth: 2, spacing: 2, borderRadius: 6, hoverOffset: 8,
                                }],
                            },
                            options: {
                                responsive: true, maintainAspectRatio: false,
                                plugins: {
                                    legend: { position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14 } },
                                    tooltip,
                                },
                            },
                        };
                    } else if (id === 'inventoryValueChart') {
                        config = horizontal(values.map((_, i) => self.palette[i % self.palette.length]));
                    } else if (id === 'movementTypeChart') {
                        config = {
                            type: 'doughnut',
                            data: {
                                labels,
                                datasets: [{
                                    data: values,
                                    backgroundColor: labels.map((l, i) => self.levelColor[l] || self.palette[i % self.palette.length]),
                                    borderColor: surface, borderWidth: 3, spacing: 2, borderRadius: 6, hoverOffset: 8,
                                }],
                            },
                            options: {
                                responsive: true, maintainAspectRatio: false, cutout: '70%',
                                plugins: {
                                    legend: { position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14 } },
                                    tooltip,
                                },
                            },
                            plugins: [{
                                id: 'centerText',
                                afterDraw(chart) {
                                    const { ctx, chartArea: { left, right, top, bottom } } = chart;
                                    const cx = (left + right) / 2, cy = (top + bottom) / 2;
                                    ctx.save();
                                    ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
                                    ctx.fillStyle = text; ctx.font = '500 12px sans-serif';
                                    ctx.fillText('Products', cx, cy - 12);
                                    ctx.fillStyle = strong; ctx.font = '700 18px sans-serif';
                                    ctx.fillText(self.num(total, true), cx, cy + 10);
                                    ctx.restore();
                                },
                            }],
                        };
                    } else {
                        // stockAgingChart: vertical bars coloured by stock level
                        config = {
                            type: 'bar',
                            data: {
                                labels,
                                datasets: [{
                                    data: values,
                                    backgroundColor: labels.map((l, i) => {
                                        if (l.includes('No Stock')) return '#ef4444';
                                        if (l.includes('Low Stock')) return '#f59e0b';
                                        if (l.includes('Medium Stock')) return '#3b82f6';
                                        if (l.includes('High Stock')) return '#22c55e';
                                        return self.palette[i % self.palette.length];
                                    }),
                                    borderRadius: 10, borderSkipped: false, maxBarThickness: 56,
                                }],
                            },
                            options: {
                                ...common,
                                plugins: { legend: { display: false }, tooltip },
                                scales: {
                                    x: { grid: { display: false }, border: { display: false }, ticks: { color: text, callback: categoryTick } },
                                    y: { beginAtZero: true, grid: { color: grid }, border: { display: false }, ticks: { color: text, precision: 0, callback: numTick } },
                                },
                            },
                        };
                    }

                    new Chart(canvas.getContext('2d'), config);
                });
            },
        };
    </script>

    {{-- Filter modals --}}
    <x-filament::modal id="filter-fast" width="md" icon="heroicon-o-funnel" icon-color="primary" heading="Fast Moving options" description="Choose time period for fast moving products.">
        <div class="sa-field">
            <label for="pm-fast-period">Period</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="pm-fast-period" wire:model.live="fastMovingPeriod">
                    <option value="all">Use main date range</option>
                    <option value="week">Weekly</option>
                    <option value="month">Monthly</option>
                    <option value="quarter">Quarterly</option>
                    <option value="year">Past year</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>

        @if ($this->fastMovingPeriod === 'quarter')
            <div class="sa-field">
                <label for="pm-fast-quarter">Select Quarter</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="pm-fast-quarter" wire:model.live="fastMovingQuarter">
                        <option value="current">Current Quarter (Q{{ ceil(now()->month / 3) }})</option>
                        <option value="1">Q1</option>
                        <option value="2">Q2</option>
                        <option value="3">Q3</option>
                        <option value="4">Q4</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endif

        @if ($this->fastMovingPeriod === 'week')
            <div class="sa-field">
                <label for="pm-fast-week">Select Week</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="pm-fast-week" wire:model.live="fastMovingWeek">
                        <option value="current">Current Week</option>
                        @for($i = 1; $i <= 52; $i++)
                            <option value="{{ $i }}">Week {{ $i }}</option>
                        @endfor
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endif

        <x-slot name="footerActions">
            <x-filament::button x-on:click="$dispatch('close-modal', { id: 'filter-fast' })">Done</x-filament::button>
            <x-filament::button color="gray" wire:click="$set('fastMovingPeriod', 'all')">Reset</x-filament::button>
        </x-slot>
    </x-filament::modal>

    <x-filament::modal id="filter-slow" width="md" icon="heroicon-o-funnel" icon-color="primary" heading="Slow Moving options" description="Choose time period for slow moving products.">
        <div class="sa-field">
            <label for="pm-slow-period">Period</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="pm-slow-period" wire:model.live="slowMovingPeriod">
                    <option value="all">Use main date range</option>
                    <option value="week">Weekly</option>
                    <option value="month">Monthly</option>
                    <option value="quarter">Quarterly</option>
                    <option value="year">Past year</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>

        @if ($this->slowMovingPeriod === 'quarter')
            <div class="sa-field">
                <label for="pm-slow-quarter">Select Quarter</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="pm-slow-quarter" wire:model.live="slowMovingQuarter">
                        <option value="current">Current Quarter (Q{{ ceil(now()->month / 3) }})</option>
                        <option value="1">Q1</option>
                        <option value="2">Q2</option>
                        <option value="3">Q3</option>
                        <option value="4">Q4</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endif

        @if ($this->slowMovingPeriod === 'week')
            <div class="sa-field">
                <label for="pm-slow-week">Select Week</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="pm-slow-week" wire:model.live="slowMovingWeek">
                        <option value="current">Current Week</option>
                        @for($i = 1; $i <= 52; $i++)
                            <option value="{{ $i }}">Week {{ $i }}</option>
                        @endfor
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endif

        <x-slot name="footerActions">
            <x-filament::button x-on:click="$dispatch('close-modal', { id: 'filter-slow' })">Done</x-filament::button>
            <x-filament::button color="gray" wire:click="$set('slowMovingPeriod', 'all')">Reset</x-filament::button>
        </x-slot>
    </x-filament::modal>

    <x-filament::modal id="filter-trend" width="md" icon="heroicon-o-funnel" icon-color="primary" heading="Product Sales Trend options" description="Choose how the trend is grouped.">
        <div class="sa-field">
            <label for="pm-group-by">Group by</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="pm-group-by" wire:model.live="tableFilters.time_group.value">
                    <option value="daily">Daily</option>
                    <option value="weekly">Weekly</option>
                    <option value="monthly">Monthly</option>
                    <option value="quarterly">Quarterly</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <small>This changes how the product sales trend is displayed.</small>
        </div>

        <x-slot name="footerActions">
            <x-filament::button x-on:click="$dispatch('close-modal', { id: 'filter-trend' })">Done</x-filament::button>
            <x-filament::button color="gray" wire:click="resetChartFilter('trend')">Reset</x-filament::button>
        </x-slot>
    </x-filament::modal>
</x-filament-panels::page>