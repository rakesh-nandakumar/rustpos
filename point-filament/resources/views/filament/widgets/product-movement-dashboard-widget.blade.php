@php
    $kpiData = $kpiData ?? [];
    $charts = collect($chartData ?? [])->keyBy('id');

    $totalProducts = max((int) ($kpiData['Total Products'] ?? 0), 0);
    $share = fn ($n) => $totalProducts > 0 ? round(($n / $totalProducts) * 100, 1) : 0;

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

<x-filament-widgets::widget>
    <style>
        .pm-wrap { display: flex; flex-direction: column; gap: 1.5rem; }
        .pm-heading { font-size: 1.5rem; font-weight: 700; color: var(--gray-950); margin-bottom: 0.5rem; }
        .pm-intro { display: flex; align-items: center; gap: .75rem; font-size: .875rem; color: var(--gray-500); }
        .pm-intro .pm-dot {
            width: .5rem; height: .5rem; border-radius: 9999px; flex: none;
            background: var(--primary-500);
            box-shadow: 0 0 0 4px color-mix(in srgb, var(--primary-500) 20%, transparent);
        }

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

        .pm-grid { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 1rem; }
        .pm-span-12 { grid-column: span 12; min-width: 0; }
        .pm-span-6 { grid-column: span 6; min-width: 0; }
        @media (max-width: 1100px) { .pm-span-6, .pm-span-12 { grid-column: span 12; } }

        .pm-card-head { display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1.1rem; }
        .pm-card-title-wrap { display: flex; align-items: center; gap: .75rem; min-width: 0; }
        .pm-card-no {
            flex: none; min-width: 2.4rem; height: 2.4rem; padding: 0 .4rem; border-radius: .7rem; display: grid; place-items: center;
            font-size: .72rem; font-weight: 800; letter-spacing: .04em; color: #fff;
            background: linear-gradient(135deg, var(--primary-500), color-mix(in srgb, var(--primary-500) 55%, #8b5cf6));
            box-shadow: 0 6px 14px -6px color-mix(in srgb, var(--primary-500) 60%, transparent);
        }
        .pm-card-title { font-size: 1rem; font-weight: 700; line-height: 1.25; color: var(--gray-950); }
        .pm-card-desc { font-size: .78rem; color: var(--gray-500); line-height: 1.3; }

        .pm-chart { position: relative; height: 18rem; }
        .pm-chart.pm-tall { height: 22rem; }
        .pm-span-6 .pm-chart { height: 20rem; }

        .pm-tables-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1.5rem; }
        @media (max-width: 1100px) { .pm-tables-grid { grid-template-columns: 1fr; } }

        .pm-table-head { display: flex; align-items: center; gap: .85rem; margin-bottom: .9rem; }
        .pm-table-icon {
            width: 2.75rem; height: 2.75rem; border-radius: .85rem; display: grid; place-items: center; flex: none; color: #fff;
            background: linear-gradient(135deg, var(--primary-500), color-mix(in srgb, var(--primary-500) 55%, #8b5cf6));
            box-shadow: 0 8px 18px -6px color-mix(in srgb, var(--primary-500) 55%, transparent);
        }
        .pm-table-icon svg { width: 1.4rem; height: 1.4rem; }
        .pm-table-head h3 { font-size: 1.1rem; font-weight: 700; color: var(--gray-950); line-height: 1.2; }
        .pm-table-head p { font-size: .8rem; color: var(--gray-500); }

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

        .pm-empty {
            height: 18rem; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .5rem;
            color: var(--gray-400); font-size: .875rem; border-radius: .75rem;
            border: 1px dashed color-mix(in srgb, var(--gray-400) 55%, transparent);
        }
        .pm-empty svg { width: 2rem; height: 2rem; }

        .dark .pm-kpi { background: var(--gray-900); border-color: rgba(255,255,255,.08); box-shadow: none; }
        .dark .pm-kpi-value, .dark .pm-card-title, .dark .pm-heading, .dark .pm-table-head h3 { color: #fff; }
        .dark .pm-legend { color: var(--gray-300); }
        .dark .pm-table .fi-ta-ctn { border-color: rgba(255,255,255,.08); }
    </style>

    <div class="pm-wrap">
        <h2 class="pm-heading">Product Movement Analysis</h2>
        <div class="pm-intro">
            <span class="pm-dot"></span>
            <span>Track inventory velocity, identify fast and slow moving products, and analyze stock aging across your branches.</span>
        </div>

        <div class="pm-legend">
            <b>Stock levels</b>
            <span class="pm-lg"><i style="background:#22c55e"></i> High</span>
            <span class="pm-lg"><i style="background:#3b82f6"></i> Medium</span>
            <span class="pm-lg"><i style="background:#f59e0b"></i> Low (1–10)</span>
            <span class="pm-lg"><i style="background:#ef4444"></i> None</span>
        </div>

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

        <div class="pm-grid">
            @foreach ($order as $i => $id)
                @continue(! isset($charts[$id]))
                @php
                    $chart = $charts[$id];
                    $cm = $chartMeta[$id];
                    if ($id === 'productSalesTrendChart') {
                        $hasData = ! empty($chart['data']['datasets']) && count($chart['data']['datasets']) > 0;
                    } else {
                        $hasData = ! empty($chart['data']['values']) && collect($chart['data']['values'])->sum() > 0;
                    }
                @endphp

                <div class="pm-span-{{ $cm['span'] }}">
                    <x-filament::section>
                        <div class="pm-card-head">
                            <div class="pm-card-title-wrap">
                                <div class="pm-card-no">{{ str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) }}</div>
                                <div style="min-width: 0;">
                                    <div class="pm-card-title">{{ $chart['title'] }}</div>
                                    <div class="pm-card-desc">{{ $cm['desc'] }}</div>
                                </div>
                            </div>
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
</x-filament-widgets::widget>
