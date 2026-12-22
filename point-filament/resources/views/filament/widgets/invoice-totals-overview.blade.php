@php
    $cards = [
        [
            'label' => 'Total Invoices',
            'value' => number_format($totalInvoices),
            'icon'  => 'heroicon-o-document-text',
            'warn'  => false,
        ],
        [
            'label' => 'Total Invoiced',
            'value' => $currency . ' ' . number_format($totalInvoiced, 2),
            'icon'  => 'heroicon-o-banknotes',
            'warn'  => false,
        ],
        [
            'label' => 'Total Paid',
            'value' => $currency . ' ' . number_format($totalPaid, 2),
            'icon'  => 'heroicon-o-check-circle',
            'warn'  => false,
        ],
        [
            'label' => 'Total Outstanding',
            'value' => $currency . ' ' . number_format($totalOutstanding, 2),
            'icon'  => 'heroicon-o-clock',
            'warn'  => $totalOutstanding > 0,
        ],
    ];
@endphp

<x-filament-widgets::widget>
    <style>
        .it-grid {
            --it-accent: #3b82f6;
            --it-warn: #d4a24c;
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: .85rem;
        }
        @media (max-width: 1100px) { .it-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 560px)  { .it-grid { grid-template-columns: minmax(0, 1fr); } }

        .it-card {
            --tone: var(--it-accent);
            position: relative; overflow: hidden;
            display: flex; align-items: center; gap: .9rem;
            padding: 1.1rem 1.2rem 1.2rem;
            border-radius: 1rem;
            background: linear-gradient(180deg, #fff 0%, color-mix(in srgb, var(--tone) 3%, #fff) 100%);
            border: 1px solid rgb(17 24 39 / .08);
            box-shadow: 0 1px 2px rgb(0 0 0 / .04);
            transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease;
        }
        .it-card.is-warn { --tone: var(--it-warn); }

        /* accent line that grows on hover */
        .it-card::after {
            content: ""; position: absolute; left: 1.2rem; bottom: 0;
            height: 3px; width: 2rem; border-radius: 3px 3px 0 0;
            background: var(--tone);
            transition: width .3s ease;
        }
        .it-card:hover {
            transform: translateY(-2px);
            border-color: color-mix(in srgb, var(--tone) 35%, transparent);
            box-shadow: 0 10px 24px -14px color-mix(in srgb, var(--tone) 45%, transparent);
        }
        .it-card:hover::after { width: calc(100% - 2.4rem); }

        .it-icon {
            flex: none; width: 2.75rem; height: 2.75rem; border-radius: .8rem;
            display: grid; place-items: center;
            color: var(--tone);
            background: color-mix(in srgb, var(--tone) 11%, transparent);
            border: 1px solid color-mix(in srgb, var(--tone) 20%, transparent);
            transition: background-color .2s ease;
        }
        .it-card:hover .it-icon { background: color-mix(in srgb, var(--tone) 18%, transparent); }
        .it-icon svg { width: 1.35rem; height: 1.35rem; }

        .it-body { min-width: 0; flex: 1; }
        .it-label {
            font-size: .68rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase;
            color: rgb(107 114 128);
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .it-value {
            margin-top: .15rem;
            font-size: 1.3rem; font-weight: 700; line-height: 1.2; letter-spacing: -.015em;
            color: rgb(17 24 39); font-variant-numeric: tabular-nums;
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }

        .dark .it-card {
            background: linear-gradient(180deg, rgb(255 255 255 / .04) 0%, color-mix(in srgb, var(--tone) 6%, rgb(17 24 39)) 100%);
            border-color: rgb(255 255 255 / .08);
            box-shadow: none;
        }
        .dark .it-card:hover {
            border-color: color-mix(in srgb, var(--tone) 40%, transparent);
            box-shadow: 0 10px 24px -14px color-mix(in srgb, var(--tone) 50%, transparent);
        }
        .dark .it-label { color: rgb(156 163 175); }
        .dark .it-value { color: rgb(243 244 246); }
        .dark .it-icon { color: color-mix(in srgb, var(--tone) 75%, #fff); }

        @media (prefers-reduced-motion: reduce) {
            .it-card, .it-card::after, .it-icon { transition: none; }
            .it-card:hover { transform: none; }
        }
    </style>

    <div class="it-grid">
        @foreach ($cards as $card)
            <div class="it-card {{ $card['warn'] ? 'is-warn' : '' }}">
                <div class="it-icon">
                    <x-filament::icon :icon="$card['icon']" />
                </div>
                <div class="it-body">
                    <div class="it-label">{{ $card['label'] }}</div>
                    <div class="it-value" title="{{ $card['value'] }}">{{ $card['value'] }}</div>
                </div>
            </div>
        @endforeach
    </div>
</x-filament-widgets::widget>
