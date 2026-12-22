<x-filament-widgets::widget wire:poll.5s>
    <style>
        .supplier-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .85rem; }
        .supplier-kpi {
            --accent: #2563eb;
            min-width: 0; display: flex; flex-direction: column; gap: .8rem;
            padding: 1.15rem 1.2rem; border: 1px solid #e5e7eb; border-radius: 1rem;
            background: linear-gradient(145deg, #fff, color-mix(in srgb, var(--accent) 4%, #fff));
            box-shadow: 0 1px 3px rgb(15 23 42 / .06);
        }
        .supplier-kpi--green { --accent: #16a34a; }
        .supplier-kpi--amber { --accent: #d97706; }
        .supplier-kpi--teal { --accent: #0d9488; }
        .supplier-kpi-header { display: flex; align-items: center; justify-content: space-between; gap: .65rem; }
        .supplier-kpi-label { min-width: 0; color: #64748b; font-size: .8rem; font-weight: 600; line-height: 1.35; }
        .supplier-kpi-icon {
            flex: none; width: 2.4rem; height: 2.4rem; display: grid; place-items: center;
            border-radius: .7rem; color: var(--accent); background: color-mix(in srgb, var(--accent) 12%, transparent);
        }
        .supplier-kpi-icon svg { width: 1.2rem; height: 1.2rem; }
        .supplier-kpi-value {
            display: flex; align-items: baseline; flex-wrap: wrap; column-gap: .35rem;
            color: #0f172a; font-size: clamp(1.25rem, 1.5vw, 1.65rem); font-weight: 700;
            line-height: 1.2; font-variant-numeric: tabular-nums; overflow-wrap: anywhere;
        }
        .supplier-kpi-currency { color: #64748b; font-size: .8rem; font-weight: 700; }
        .supplier-kpi-number { min-width: 0; }
        .supplier-kpi-description { margin-top: auto; color: #64748b; font-size: .75rem; line-height: 1.4; }
        .dark .supplier-kpi {
            border-color: rgb(255 255 255 / .09);
            background: linear-gradient(145deg, #111b29, color-mix(in srgb, var(--accent) 7%, #111b29));
            box-shadow: none;
        }
        .dark .supplier-kpi-label, .dark .supplier-kpi-currency, .dark .supplier-kpi-description { color: #a4b2c4; }
        .dark .supplier-kpi-value { color: #f8fafc; }
        .dark .supplier-kpi-icon { color: color-mix(in srgb, var(--accent) 65%, #fff); }
        @media (max-width: 1280px) { .supplier-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 560px) { .supplier-kpis { grid-template-columns: minmax(0, 1fr); } }
    </style>

    <div class="supplier-kpis">
        @foreach ($cards as $card)
            <div class="supplier-kpi supplier-kpi--{{ $card['tone'] }}">
                <div class="supplier-kpi-header">
                    <span class="supplier-kpi-label">{{ $card['label'] }}</span>
                    <span class="supplier-kpi-icon" aria-hidden="true">
                        <x-filament::icon :icon="$card['icon']" />
                    </span>
                </div>
                <div class="supplier-kpi-value">
                    @if (isset($card['currency'])) <span class="supplier-kpi-currency">{{ $card['currency'] }}</span> @endif
                    <span class="supplier-kpi-number">{{ $card['value'] }}</span>
                </div>
                <div class="supplier-kpi-description">{{ $card['description'] }}</div>
            </div>
        @endforeach
    </div>
</x-filament-widgets::widget>
