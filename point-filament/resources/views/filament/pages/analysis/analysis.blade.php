@php
    $currency = app(\App\Services\CurrentContext::class)->currencyCode();
    $kpiData = $this->getKpiData();
    $charts = collect($this->getChartData())->keyBy('id');

    $rcp = $charts['revenueCostProfitChart']['data']['values'] ?? [0, 0, 0];
    $margin = ($rcp[0] ?? 0) > 0 ? round((($rcp[2] ?? 0) / $rcp[0]) * 100, 1) : 0;

    $kpiMeta = [
        'Total Invoices'    => ['icon' => 'heroicon-o-document-text',       'tone' => '#3b82f6', 'type' => 'int',   'hint' => 'Invoices in this period'],
        'Total Revenue'     => ['icon' => 'heroicon-o-banknotes',           'tone' => '#22c55e', 'type' => 'money', 'hint' => 'Gross sales value'],
        'Avg Invoice Value' => ['icon' => 'heroicon-o-calculator',          'tone' => '#f59e0b', 'type' => 'money', 'hint' => 'Revenue per invoice'],
        'Branches'          => ['icon' => 'heroicon-o-building-storefront', 'tone' => '#8b5cf6', 'type' => 'int',   'hint' => 'Branches with sales'],
    ];

    // 'tone'   = accent colour for the header bar + icon
    $chartMeta = [
        'salesTrendChart'        => ['icon' => 'heroicon-o-chart-bar',   'tone' => '#3b82f6', 'desc' => 'How sales move over the selected period', 'span' => 12, 'tall' => false],
        'salesByCategoryChart'   => ['icon' => 'heroicon-o-squares-2x2', 'tone' => '#a855f7', 'desc' => 'Share of revenue per category',            'span' => 6,  'tall' => true],
        'revenueCostProfitChart' => ['icon' => 'heroicon-o-scale',       'tone' => '#22c55e', 'desc' => 'Margin at a glance',                       'span' => 6,  'tall' => 'taller'],
        'hourlySalesChart'       => ['icon' => 'heroicon-o-clock',       'tone' => '#f59e0b', 'desc' => 'Your busiest hours of the day',            'span' => 6,  'tall' => false],
        'salesByDayOfWeekChart'  => ['icon' => 'heroicon-o-calendar',    'tone' => '#14b8a6', 'desc' => 'Sales performance by day',                 'span' => 6,  'tall' => false],
        'quarterlySalesChart'    => ['icon' => 'heroicon-o-chart-bar',   'tone' => '#ec4899', 'desc' => 'Quarter-over-quarter comparison',          'span' => 12, 'tall' => false],
        'peakSalesHoursChart'    => ['icon' => 'heroicon-o-clock',       'tone' => '#ef4444', 'desc' => 'Top 10 busiest hours',                     'span' => 6,  'tall' => false],
        'salesVelocityChart'     => ['icon' => 'heroicon-o-chart-bar',   'tone' => '#06b6d4', 'desc' => 'Daily sales rate over time',               'span' => 6,  'tall' => false],
    ];
    $order = ['salesTrendChart', 'salesByCategoryChart', 'revenueCostProfitChart', 'hourlySalesChart', 'salesByDayOfWeekChart', 'quarterlySalesChart', 'peakSalesHoursChart', 'salesVelocityChart'];
@endphp

<x-filament-panels::page>
    <x-slot name="heading">
        {{ $this->getTitle() }}
    </x-slot>

    <style>
        .sp-wrap { display: flex; flex-direction: column; gap: 1.5rem; }

        .sp-intro { display: flex; align-items: center; gap: .75rem; font-size: .875rem; color: var(--gray-500); margin-top: -.5rem; }
        .sp-intro .sp-dot {
            width: .5rem; height: .5rem; border-radius: 9999px; flex: none;
            background: var(--primary-500);
            box-shadow: 0 0 0 4px color-mix(in srgb, var(--primary-500) 20%, transparent);
        }

        /* ---------- KPI strip: ONE joined panel with divided cells ---------- */
        .sp-strip {
            display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 1px; border-radius: 1.1rem; overflow: hidden;
            background: color-mix(in srgb, var(--gray-950) 9%, transparent);
            border: 1px solid color-mix(in srgb, var(--gray-950) 9%, transparent);
            box-shadow: 0 1px 3px rgba(0,0,0,.05), 0 18px 40px -26px color-mix(in srgb, var(--primary-500) 45%, transparent);
        }
        .sp-cell {
            --tone: #3b82f6;
            container-type: inline-size;
            position: relative; overflow: hidden;
            display: flex; flex-direction: column; gap: .3rem;
            padding: 1.15rem 1.3rem 1.3rem; background: #fff;
            transition: background .15s ease;
        }
        .sp-cell:hover { background: color-mix(in srgb, var(--tone) 5%, #fff); }
        .sp-cell::after {
            content: ''; position: absolute; left: 1.3rem; bottom: 0; height: 3px; width: 2.5rem;
            border-radius: 3px 3px 0 0; background: var(--tone);
            transition: width .25s ease;
        }
        .sp-cell:hover::after { width: calc(100% - 2.6rem); }
        .sp-cell-top { display: flex; align-items: center; justify-content: space-between; gap: .75rem; }
        .sp-cell-label {
            display: inline-flex; align-items: center; gap: .45rem;
            font-size: .7rem; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: var(--gray-500);
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .sp-cell-label i { width: .5rem; height: .5rem; border-radius: .15rem; background: var(--tone); flex: none; transform: rotate(45deg); }
        .sp-cell-icon { flex: none; color: var(--tone); opacity: .85; }
        .sp-cell-icon svg { width: 1.3rem; height: 1.3rem; }
        .sp-cell-value {
            font-size: clamp(1rem, 7.4cqw, 1.55rem);
            line-height: 1.2; font-weight: 800; color: var(--gray-950);
            font-variant-numeric: tabular-nums; white-space: nowrap;
        }
        .sp-cell-cur { font-size: .6em; font-weight: 600; color: var(--gray-500); margin-right: .3em; letter-spacing: .02em; }
        .sp-cell-hint { font-size: .72rem; color: var(--gray-400); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

        /* ---------- Chart grid ---------- */
        .sp-grid { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 1rem; }
        .sp-span-12 { grid-column: span 12; min-width: 0; }
        .sp-span-8 { grid-column: span 8; min-width: 0; }
        .sp-span-6 { grid-column: span 6; min-width: 0; }
        .sp-span-4 { grid-column: span 4; min-width: 0; }
        @media (max-width: 1100px) { .sp-span-12, .sp-span-8, .sp-span-6, .sp-span-4 { grid-column: span 12; } }

        /* Card header: accent bar + outlined icon + title, action on the right */
        .sp-card-head {
            --tone: #3b82f6;
            display: flex; align-items: center; justify-content: space-between;
            gap: 1rem; margin-bottom: 1.1rem;
        }
        .sp-card-title-wrap { display: flex; align-items: center; gap: .75rem; min-width: 0; }
        .sp-bar { flex: none; width: .28rem; height: 2.4rem; border-radius: 9999px; background: linear-gradient(180deg, var(--tone), color-mix(in srgb, var(--tone) 25%, transparent)); }
        .sp-card-icon {
            flex: none; width: 2.4rem; height: 2.4rem; border-radius: .7rem; display: grid; place-items: center;
            color: var(--tone);
            border: 1.5px solid color-mix(in srgb, var(--tone) 45%, transparent);
            background: color-mix(in srgb, var(--tone) 8%, transparent);
        }
        .sp-card-icon svg { width: 1.2rem; height: 1.2rem; }
        .sp-card-title { font-size: 1rem; font-weight: 700; line-height: 1.25; color: var(--gray-950); }
        .sp-card-desc { font-size: .78rem; color: var(--gray-500); line-height: 1.3; }
        .sp-card-action { flex: none; }

        .sp-chart { position: relative; height: 18rem; }
        .sp-chart.sp-tall { height: 21rem; }
        .sp-chart.sp-taller { height: 23rem; }
        .sp-empty {
            height: 18rem; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .5rem;
            color: var(--gray-400); font-size: .875rem; border-radius: .75rem;
            border: 1px dashed color-mix(in srgb, var(--gray-400) 55%, transparent);
        }
        .sp-empty svg { width: 2rem; height: 2rem; }

        /* Insight footer under each chart (peak / average / total) */
        .sp-foot {
            --tone: #3b82f6;
            display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .75rem;
            margin-top: 1rem; padding-top: .85rem;
            border-top: 1px dashed color-mix(in srgb, var(--gray-400) 40%, transparent);
        }
        .sp-stat { min-width: 0; }
        .sp-stat small { display: block; font-size: .64rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: var(--gray-400); }
        .sp-stat b { display: block; font-size: .85rem; font-weight: 700; color: var(--gray-950); font-variant-numeric: tabular-nums; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .sp-stat span { display: block; font-size: .72rem; color: var(--tone); font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

        .sp-chips { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: 1rem; padding-top: .85rem; border-top: 1px dashed color-mix(in srgb, var(--gray-400) 40%, transparent); }
        .sp-chip {
            display: inline-flex; align-items: center; gap: .4rem; padding: .3rem .65rem; border-radius: 9999px;
            font-size: .75rem; font-weight: 600;
            background: color-mix(in srgb, var(--gray-500) 12%, transparent); color: var(--gray-700);
        }
        .sp-chip i { width: .55rem; height: .55rem; border-radius: 9999px; display: inline-block; }
        .sp-chip.sp-margin { background: rgba(34,197,94,.14); color: #15803d; }
        .sp-chip.sp-margin.neg { background: rgba(239,68,68,.14); color: #b91c1c; }

        /* Modal form spacing */
        .sp-field { display: flex; flex-direction: column; gap: .45rem; }
        .sp-field label { font-size: .85rem; font-weight: 600; color: var(--gray-700); }
        .sp-field small { font-size: .75rem; color: var(--gray-500); }

        /* ---------- Dark mode ---------- */
        .dark .sp-strip { background: rgba(255,255,255,.08); border-color: rgba(255,255,255,.08); box-shadow: none; }
        .dark .sp-cell { background: var(--gray-900); }
        .dark .sp-cell:hover { background: color-mix(in srgb, var(--tone) 10%, var(--gray-900)); }
        .dark .sp-cell-value, .dark .sp-card-title, .dark .sp-stat b { color: #fff; }
        .dark .sp-field label { color: var(--gray-200); }
        .dark .sp-chip { color: var(--gray-200); background: rgba(255,255,255,.08); }
        .dark .sp-chip.sp-margin { color: #86efac; }
        .dark .sp-chip.sp-margin.neg { color: #fca5a5; }
    </style>

    <div class="sp-wrap">

        {{-- Intro --}}
        <div class="sp-intro">
            <span class="sp-dot"></span>
            <span>{{ $this->reportDescription() }}</span>
        </div>

        {{-- KPI strip --}}
        <div class="sp-strip">
            @foreach ($kpiData as $label => $value)
                @php
                    $meta = $kpiMeta[$label] ?? ['icon' => 'heroicon-o-chart-pie', 'tone' => '#3b82f6', 'type' => 'int', 'hint' => ''];
                @endphp
                <div class="sp-cell" style="--tone: {{ $meta['tone'] }}">
                    <div class="sp-cell-top">
                        <div class="sp-cell-label"><i></i>{{ $label }}</div>
                        <div class="sp-cell-icon">
                            <x-filament::icon :icon="$meta['icon']" />
                        </div>
                    </div>
                    <div class="sp-cell-value">
                        @if ($meta['type'] === 'money')
                            <span class="sp-cell-cur">{{ $currency }}</span>{{ number_format((float) $value, 2) }}
                        @else
                            {{ number_format((float) $value, 0) }}
                        @endif
                    </div>
                    <div class="sp-cell-hint">{{ $meta['hint'] }}</div>
                </div>
            @endforeach
        </div>

        {{-- Charts --}}
        <div class="sp-grid">
            @foreach ($order as $id)
                @continue(! isset($charts[$id]))
                @php
                    $chart = $charts[$id];
                    $cm = $chartMeta[$id];
                    $hasData = ! empty($chart['data']['values']) && collect($chart['data']['values'])->sum() != 0;

                    // Insight footer: peak / average / total (computed from the chart's own data)
                    $vals = collect($chart['data']['values'] ?? [])->map(fn ($v) => (float) $v)->values();
                    $lbls = array_values($chart['data']['labels'] ?? []);
                    $peakIdx = $vals->isNotEmpty() ? $vals->search($vals->max()) : null;
                    $peakLabel = $peakIdx !== null ? ($lbls[$peakIdx] ?? '') : '';
                    $sum = $vals->sum();
                    $avg = $vals->isNotEmpty() ? $sum / $vals->count() : 0;
                @endphp

                <div class="sp-span-{{ $cm['span'] }}">
                    <x-filament::section>

                        {{-- Header: accent bar + icon + title + Filter button, all on ONE row --}}
                        <div class="sp-card-head" style="--tone: {{ $cm['tone'] }}">
                            <div class="sp-card-title-wrap">
                                <span class="sp-bar"></span>
                                <div class="sp-card-icon">
                                    <x-filament::icon :icon="$cm['icon']" />
                                </div>
                                <div style="min-width: 0;">
                                    <div class="sp-card-title">{{ $chart['title'] }}</div>
                                    <div class="sp-card-desc">{{ $cm['desc'] }}</div>
                                </div>
                            </div>
                        </div>

                        @if ($hasData)
                            <div
                                class="sp-chart {{ $cm['tall'] === 'taller' ? 'sp-taller' : ($cm['tall'] ? 'sp-tall' : '') }}"
                                wire:ignore
                                wire:key="{{ $id }}-{{ md5(json_encode($chart['data'])) }}"
                                x-data
                                x-init="window.spCharts.render($refs.canvas, @js($id), @js($chart['type']), @js($chart['data']), @js($currency))"
                            >
                                <canvas x-ref="canvas"></canvas>
                            </div>
                        @else
                            <div class="sp-empty">
                                <x-filament::icon icon="heroicon-o-chart-bar" />
                                <span>No data for the selected filters</span>
                            </div>
                        @endif

                        @if ($id === 'revenueCostProfitChart')
                            <div class="sp-chips">
                                <span class="sp-chip"><i style="background: rgb(34,197,94)"></i> Revenue</span>
                                <span class="sp-chip"><i style="background: rgb(239,68,68)"></i> Cost</span>
                                <span class="sp-chip"><i style="background: rgb(59,130,246)"></i> Profit</span>
                                <span class="sp-chip sp-margin {{ $margin < 0 ? 'neg' : '' }}">Margin {{ $margin }}%</span>
                            </div>
                        @elseif ($hasData)
                            <div class="sp-foot" style="--tone: {{ $cm['tone'] }}">
                                <div class="sp-stat">
                                    <small>Peak</small>
                                    <b>{{ $currency }} {{ number_format($vals->max(), 0) }}</b>
                                    <span>{{ $peakLabel }}</span>
                                </div>
                                <div class="sp-stat">
                                    <small>Average</small>
                                    <b>{{ $currency }} {{ number_format($avg, 0) }}</b>
                                    <span>per point</span>
                                </div>
                                <div class="sp-stat">
                                    <small>Total</small>
                                    <b>{{ $currency }} {{ number_format($sum, 0) }}</b>
                                    <span>{{ $vals->count() }} {{ \Illuminate\Support\Str::plural('point', $vals->count()) }}</span>
                                </div>
                            </div>
                        @endif
                    </x-filament::section>
                </div>
            @endforeach
        </div>
    </div>

    {{-- Global Filter Modal --}}

    <x-filament::modal id="global-filter" width="md" icon="heroicon-o-funnel" icon-color="primary" heading="Chart Filters" description="Configure time-based filters for specific charts.">
        <div class="sp-field">
            <label for="sp-shared-period">All Charts Period</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="sp-shared-period" wire:model.live="sharedPeriod">
                    <option value="all">Use main date range</option>
                    <option value="week">Weekly</option>
                    <option value="month">Monthly</option>
                    <option value="quarter">Quarterly</option>
                    <option value="year">Past year</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <small>Affects: All charts</small>
        </div>

        {{-- Show quarter selector when quarterly is selected --}}
        @if ($this->sharedPeriod === 'quarter')
            <div class="sp-field">
                <label for="sp-shared-quarter">Select Quarter</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="sp-shared-quarter" wire:model.live="sharedQuarter">
                        <option value="current">Current Quarter (Q{{ ceil(now()->month / 3) }})</option>
                        <option value="1">Q1</option>
                        <option value="2">Q2</option>
                        <option value="3">Q3</option>
                        <option value="4">Q4</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endif

        {{-- Show week selector when weekly is selected --}}
        @if ($this->sharedPeriod === 'week')
            <div class="sp-field">
                <label for="sp-shared-week">Select Week</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="sp-shared-week" wire:model.live="sharedWeek">
                        <option value="current">Current Week</option>
                        @for($i = 1; $i <= 52; $i++)
                            <option value="{{ $i }}">Week {{ $i }}</option>
                        @endfor
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endif

        {{-- Show month selector when monthly is selected --}}
        @if ($this->sharedPeriod === 'month')
            <div class="sp-field">
                <label for="sp-shared-month">Select Month</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="sp-shared-month" wire:model.live="sharedMonth">
                        <option value="current">Current Month ({{ now()->format('F') }})</option>
                        @for($i = 1; $i <= 12; $i++)
                            <option value="{{ $i }}">{{ \Carbon\Carbon::createFromDate(now()->year, $i, 1)->format('F') }}</option>
                        @endfor
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endif

        <div class="sp-field">
            <label for="sp-sales-trend-grouping">Sales Trend Grouping</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="sp-sales-trend-grouping" wire:model.live="tableFilters.group_by.value">
                    <option value="all">All sales (daily)</option>
                    <option value="hourly">Hourly</option>
                    <option value="weekly">Weekly</option>
                    <option value="monthly">Monthly</option>
                    <option value="quarterly">Quarterly</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <small>Affects: Sales Trend chart</small>
        </div>

        <div class="sp-field">
            <label for="sp-day-of-week">Hourly Sales Day Filter</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="sp-day-of-week" wire:model.live="dayOfWeek">
                    <option value="all">All days</option>
                    <option value="weekday">Weekdays (Mon–Fri)</option>
                    <option value="weekend">Weekends (Sat–Sun)</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <small>Affects: Hourly Sales chart</small>
        </div>

        <div class="fi-sp-field">
            <small class="text-gray-500">Note: Main date range filter above affects all charts by default</small>
        </div>

        <x-slot name="footerActions">
            <x-filament::button x-on:click="$dispatch('close-modal', { id: 'global-filter' })">Done</x-filament::button>
            <x-filament::button color="gray" wire:click="resetChartFilter('trend')">Reset Trend</x-filament::button>
            <x-filament::button color="gray" wire:click="resetChartFilter('hourly')">Reset Hourly</x-filament::button>
        </x-slot>
    </x-filament::modal>

    <script>
        window.spCharts = window.spCharts || {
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
                    const existing = Chart.getChart(canvas);
                    if (existing) existing.destroy();

                    const dark = document.documentElement.classList.contains('dark');
                    const text = dark ? '#9ca3af' : '#6b7280';
                    const grid = dark ? 'rgba(255,255,255,.07)' : 'rgba(0,0,0,.06)';
                    const surface = dark ? '#111827' : '#ffffff';
                    const strong = dark ? '#f9fafb' : '#111827';
                    const self = this;
                    const values = (data.values || []).map(Number);
                    const labels = data.labels || [];
                    const max = values.length ? Math.max(...values) : 0;
                    const total = values.reduce((a, b) => a + b, 0);

                    // Category axes must return the real label text (not the tick index)
                    const categoryTick = function (value) { return this.getLabelForValue(value); };
                    const moneyTick = (v) => self.money(v, currency, true);

                    const tooltip = (horizontal = false) => ({
                        backgroundColor: surface, titleColor: strong, bodyColor: text,
                        borderColor: grid, borderWidth: 1, padding: 12, cornerRadius: 10, boxPadding: 4,
                        callbacks: {
                            label: (c) => ' ' + self.money(horizontal ? c.parsed.x : (c.parsed.y ?? c.parsed), currency),
                        },
                    });

                    const baseScales = (horizontal = false) => ({
                        x: {
                            grid: { display: horizontal, color: grid },
                            border: { display: false },
                            ticks: {
                                color: text, maxRotation: 0, autoSkip: true,
                                maxTicksLimit: horizontal ? 6 : 12,
                                callback: horizontal ? moneyTick : categoryTick,
                            },
                        },
                        y: {
                            beginAtZero: true,
                            grid: { display: !horizontal, color: grid },
                            border: { display: false },
                            ticks: {
                                color: text,
                                callback: horizontal ? categoryTick : moneyTick,
                            },
                        },
                    });

                    const common = {
                        responsive: true, maintainAspectRatio: false,
                        interaction: { mode: 'index', intersect: false },
                        animation: { duration: 600, easing: 'easeOutQuart' },
                    };

                    // Horizontal ranked bars (#1 solid, the rest fade)
                    const rankedBars = (rgb, lbls, vals) => ({
                        type: 'bar',
                        data: {
                            labels: lbls,
                            datasets: [{
                                data: vals,
                                backgroundColor: vals.map((_, i) => `rgba(${rgb},${Math.max(0.3, 1 - i * 0.075)})`),
                                borderRadius: 8, borderSkipped: false, maxBarThickness: 22,
                            }],
                        },
                        options: { ...common, indexAxis: 'y', plugins: { legend: { display: false }, tooltip: tooltip(true) }, scales: baseScales(true) },
                    });

                    // Vertical bars where the biggest one is solid and others are softened
                    const highlightBars = (rgb, maxThickness = 40) => ({
                        type: 'bar',
                        data: {
                            labels,
                            datasets: [{
                                data: values,
                                backgroundColor: values.map(v => v === max ? `rgb(${rgb})` : `rgba(${rgb},.35)`),
                                hoverBackgroundColor: `rgb(${rgb})`, borderRadius: 8, borderSkipped: false, maxBarThickness: maxThickness,
                            }],
                        },
                        options: { ...common, plugins: { legend: { display: false }, tooltip: tooltip() }, scales: baseScales() },
                    });

                    const gradientLine = (hex, rgb, label) => ({
                        type: 'line',
                        data: {
                            labels,
                            datasets: [{
                                label, data: values, borderColor: hex, borderWidth: 3, tension: 0.4, fill: true,
                                pointRadius: values.length > 45 ? 0 : 3, pointHoverRadius: 6,
                                pointBackgroundColor: surface, pointBorderColor: hex, pointBorderWidth: 2,
                                backgroundColor: (ctx) => {
                                    const { ctx: c, chartArea } = ctx.chart;
                                    if (!chartArea) return null;
                                    const g = c.createLinearGradient(0, chartArea.top, 0, chartArea.bottom);
                                    g.addColorStop(0, `rgba(${rgb},.35)`);
                                    g.addColorStop(1, `rgba(${rgb},0)`);
                                    return g;
                                },
                            }],
                        },
                        options: { ...common, plugins: { legend: { display: false }, tooltip: tooltip() }, scales: baseScales() },
                    });

                    let config;

                    // "By product" view: horizontal top-10 bars
                    if (data.productData) {
                        config = rankedBars('59,130,246', labels.slice(0, 10), values.slice(0, 10));
                    } else if (id === 'peakSalesHoursChart') {
                        config = rankedBars('239,68,68', labels, values);
                    } else if (id === 'salesVelocityChart') {
                        config = gradientLine('#06b6d4', '6,182,212', 'Velocity');
                    } else if (type === 'line') {
                        config = gradientLine('#3b82f6', '59,130,246', 'Sales');
                    } else if (type === 'doughnut') {
                        config = {
                            type: 'doughnut',
                            data: {
                                labels,
                                datasets: [{
                                    data: values, backgroundColor: data.colors || self.palette,
                                    borderColor: surface, borderWidth: 3, spacing: 2, borderRadius: 6, hoverOffset: 8,
                                }],
                            },
                            options: {
                                responsive: true, maintainAspectRatio: false, cutout: '70%',
                                plugins: {
                                    legend: { position: 'bottom', labels: { color: text, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14 } },
                                    tooltip: { ...tooltip(), callbacks: { label: (c) => ` ${self.money(c.parsed, currency)}  (${total ? ((c.parsed / total) * 100).toFixed(1) : 0}%)` } },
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
                                    ctx.fillText('Total', cx, cy - 12);
                                    ctx.fillStyle = strong; ctx.font = '700 18px sans-serif';
                                    ctx.fillText(self.money(total, currency, true), cx, cy + 10);
                                    ctx.restore();
                                },
                            }],
                        };
                    } else if (id === 'hourlySalesChart') {
                        config = highlightBars('245,158,11', 36);
                    } else if (id === 'salesByDayOfWeekChart') {
                        config = highlightBars('20,184,166', 48);
                    } else if (id === 'quarterlySalesChart') {
                        config = highlightBars('236,72,153', 64);
                    } else {
                        // Revenue / Cost / Profit
                        config = {
                            type: 'bar',
                            data: {
                                labels,
                                datasets: [{ data: values, backgroundColor: data.colors || self.palette, borderRadius: 10, borderSkipped: false, maxBarThickness: 56 }],
                            },
                            options: { ...common, plugins: { legend: { display: false }, tooltip: tooltip() }, scales: baseScales() },
                        };
                    }

                    new Chart(canvas.getContext('2d'), config);
                });
            },
        };
    </script>
</x-filament-panels::page>