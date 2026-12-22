<x-filament-widgets::widget>
    <style>
        .spm-overview { display: flex; flex-direction: column; gap: 1rem; }
        .spm-alert-panel {
            padding: 1.15rem;
            border: 1px solid color-mix(in srgb, #f59e0b 30%, transparent);
            border-radius: 1rem;
            background: color-mix(in srgb, #fef3c7 18%, var(--gray-50, #fff));
            box-shadow: 0 1px 3px rgb(0 0 0 / .08);
        }
        .spm-alert-heading { display: flex; align-items: center; gap: .65rem; margin-bottom: 1rem; }
        .spm-alert-icon {
            display: grid; place-items: center; flex: none; width: 2.5rem; height: 2.5rem;
            color: #b45309; background: #fef3c7; border-radius: .65rem;
        }
        .spm-alert-icon svg { width: 1.25rem; height: 1.25rem; }
        .spm-alert-title { margin: 0; color: var(--gray-950, #111827); font-size: 1rem; font-weight: 700; }
        .spm-alert-count { margin: .1rem 0 0; color: var(--gray-500, #6b7280); font-size: .8rem; }
        .spm-alert-group + .spm-alert-group {
            margin-top: 1rem; padding-top: 1rem;
            border-top: 1px solid color-mix(in srgb, var(--gray-400, #9ca3af) 24%, transparent);
        }
        .spm-alert-group-title {
            margin: 0 0 .55rem; color: var(--gray-600, #4b5563);
            font-size: .75rem; font-weight: 600; letter-spacing: .04em;
        }
        .spm-alert-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(20rem, 1fr)); gap: .75rem; }
        .spm-alert-card {
            min-width: 0; padding: .8rem .9rem;
            border: 1px solid color-mix(in srgb, var(--gray-400, #9ca3af) 35%, transparent);
            border-radius: .7rem; background: var(--gray-50, #fff);
        }
        .spm-alert-card--danger { border-color: #fca5a5; background: color-mix(in srgb, #fee2e2 42%, var(--gray-50, #fff)); }
        .spm-alert-card--warning { border-color: #fbbf24; background: color-mix(in srgb, #fef3c7 38%, var(--gray-50, #fff)); }
        .spm-alert-card--success { border-color: #86efac; background: color-mix(in srgb, #dcfce7 42%, var(--gray-50, #fff)); }
        .spm-alert-card-top, .spm-alert-card-meta { display: flex; align-items: flex-start; justify-content: space-between; gap: .75rem; }
        .spm-alert-supplier {
            overflow: hidden; color: var(--gray-950, #111827); font-size: .9rem; font-weight: 600;
            text-overflow: ellipsis; white-space: nowrap;
        }
        .spm-alert-number, .spm-alert-details { color: var(--gray-500, #6b7280); font-size: .75rem; }
        .spm-alert-badge {
            flex: none; padding: .15rem .5rem; border-radius: 9999px;
            color: #fff; background: #dc2626; font-size: .68rem; font-weight: 700; white-space: nowrap;
        }
        .spm-alert-card--warning .spm-alert-badge { color: #78350f; background: #fbbf24; }
        .spm-alert-card--success .spm-alert-badge { color: #14532d; background: #bbf7d0; }
        .spm-alert-card-meta { align-items: center; margin-top: .55rem; }
        .spm-alert-details { min-width: 0; overflow-wrap: anywhere; }
        .spm-alert-amount { flex: none; color: var(--gray-950, #111827); font-size: .8rem; font-weight: 700; }
        .spm-alert-card--danger .spm-alert-amount, .spm-alert-card--danger .spm-alert-maturity { color: #b91c1c; }
        .spm-alert-card--warning .spm-alert-amount, .spm-alert-card--warning .spm-alert-maturity { color: #b45309; }
        .spm-alert-card--success .spm-alert-amount, .spm-alert-card--success .spm-alert-maturity { color: #15803d; }
        .spm-alert-maturity {
            margin-top: .45rem; padding-top: .45rem;
            border-top: 1px solid color-mix(in srgb, var(--gray-400, #9ca3af) 20%, transparent);
            font-size: .78rem; font-weight: 600;
        }
        .spm-alert-more { margin-top: .65rem; color: var(--gray-600, #4b5563); font-size: .8rem; }
        .spm-alert-more summary { width: fit-content; cursor: pointer; }
        .spm-alert-more .spm-alert-grid { margin-top: .65rem; }
        .spm-kpi-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .75rem; }
        .spm-kpi {
            padding: .85rem 1rem; border: 1px solid color-mix(in srgb, var(--gray-400, #9ca3af) 24%, transparent);
            border-radius: .75rem; background: var(--gray-50, #fff);
        }
        .spm-kpi-label { color: var(--gray-500, #6b7280); font-size: .72rem; font-weight: 600; }
        .spm-kpi-value { margin-top: .2rem; color: var(--gray-950, #111827); font-size: 1.05rem; font-weight: 700; }
        .spm-kpi--success { border-top: 3px solid #22c55e; }
        .spm-kpi--danger { border-top: 3px solid #ef4444; }
        .dark .spm-alert-panel { background: color-mix(in srgb, #f59e0b 9%, var(--gray-900, #111827)); }
        .dark .spm-alert-title, .dark .spm-alert-supplier, .dark .spm-alert-amount, .dark .spm-kpi-value { color: var(--gray-50, #f9fafb); }
        .dark .spm-alert-card, .dark .spm-kpi { background-color: var(--gray-900, #111827); }
        .dark .spm-alert-card--danger { background: color-mix(in srgb, #ef4444 12%, var(--gray-900, #111827)); }
        .dark .spm-alert-card--warning { background: color-mix(in srgb, #f59e0b 12%, var(--gray-900, #111827)); }
        .dark .spm-alert-card--success { background: color-mix(in srgb, #22c55e 12%, var(--gray-900, #111827)); }
        @media (max-width: 700px) {
            .spm-alert-grid { grid-template-columns: minmax(0, 1fr); }
            .spm-kpi-grid { grid-template-columns: minmax(0, 1fr); }
        }
    </style>

    <div class="spm-overview">
        @if ($alertCount > 0)
            <section class="spm-alert-panel" aria-labelledby="spm-alert-title">
                <header class="spm-alert-heading">
                    <span class="spm-alert-icon">
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                    </span>
                    <div>
                        <h2 class="spm-alert-title" id="spm-alert-title">Cheque Maturity Alerts</h2>
                        <p class="spm-alert-count">
                            {{ $alertCount }} {{ \Illuminate\Support\Str::plural('cheque', $alertCount) }} maturing soon or overdue
                        </p>
                    </div>
                </header>

                @foreach ($alertGroups as $group)
                    @if ($group['cheques']->isNotEmpty())
                        <div class="spm-alert-group">
                            <h3 class="spm-alert-group-title">{{ $group['label'] }}</h3>
                            <div class="spm-alert-grid">
                                @foreach ($group['cheques']->take($group['limit']) as $cheque)
                                    @include('filament.widgets.partials.supplier-payment-maturity-card', ['cheque' => $cheque])
                                @endforeach
                            </div>

                            @if ($group['cheques']->count() > $group['limit'])
                                <details class="spm-alert-more">
                                    <summary>Load more ({{ $group['cheques']->count() - $group['limit'] }} {{ $group['moreLabel'] }})</summary>
                                    <div class="spm-alert-grid">
                                        @foreach ($group['cheques']->skip($group['limit']) as $cheque)
                                            @include('filament.widgets.partials.supplier-payment-maturity-card', ['cheque' => $cheque])
                                        @endforeach
                                    </div>
                                </details>
                            @endif
                        </div>
                    @endif
                @endforeach
            </section>
        @endif

        <div class="spm-kpi-grid">
            @foreach ($kpis as $kpi)
                <div class="spm-kpi spm-kpi--{{ $kpi['tone'] }}">
                    <div class="spm-kpi-label">{{ $kpi['label'] }}</div>
                    <div class="spm-kpi-value">{{ $kpi['value'] }}</div>
                </div>
            @endforeach
        </div>
    </div>
</x-filament-widgets::widget>
