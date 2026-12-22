{{-- Shared layout for every ported report (App\Filament\Pages\Reports\*).
     The native Filament table ({{ $this->table }}) handles rows, search,
     pagination, filters and the CSV/PDF/Print header actions; this view adds
     the summary cards, the branch selector and any report-specific controls
     (extraFilters) on top. --}}
<x-filament-panels::page>
    @if ($this instanceof \App\Filament\Pages\Reports\GrossProfitReport || $this instanceof \App\Filament\Pages\Reports\NetProfitReport || $this instanceof \App\Filament\Pages\Reports\MissingCostReport)
        <span wire:poll.30s="$refresh" class="hidden" aria-hidden="true"></span>
    @endif
    @php
        $viewData = $this->getViewData();
        $reportSummary = $viewData['reportSummary'] ?? [];
        $reportDescription = $this->reportDescription();
        $columnLegend = $this->columnLegend();
    @endphp

    {{-- ── What this report is for ─────────────────────────────────────── --}}
    @if ($reportDescription !== '' && ! method_exists($this, 'presentation'))
        <div class="mb-4 flex items-start gap-2.5 rounded-xl border border-gray-200 bg-white px-4 py-3 text-sm leading-snug text-gray-600 dark:border-white/10 dark:bg-white/[0.03] dark:text-gray-300">
            <x-filament::icon icon="heroicon-m-information-circle" class="mt-0.5 h-5 w-5 shrink-0 text-blue-500 dark:text-blue-400" />
            <div class="min-w-0 space-y-2">
                <div>{{ $reportDescription }}</div>
                @if ($this->hasDateFilters())
                    <div class="text-xs text-gray-500 dark:text-gray-400">
                        The date range filter (top right) decides which records are included — "Today" is the default; use "Custom" to pick a start and end date. Everything on the screen — the summary cards, the table and any CSV/PDF export — follows the same range.
                    </div>
                @endif
            </div>
        </div>
    @endif

    {{-- ── Report-specific controls ─────────────────────────────────────── --}}
    @if (trim($this->extraFilters()) !== '')
        <div class="report-extra-filters mb-4 flex flex-wrap items-end gap-3 rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-white/[0.03]">
            {!! $this->extraFilters() !!}
        </div>
    @endif

    {{-- ── Summary cards ──────────────────────────────────────────────── --}}
    @if (count($reportSummary) && ! method_exists($this, 'presentation'))
        <style>
            .rs-grid {
                --rs-accent: #3b82f6;
                --rs-warn: #d4a24c;
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
                gap: .85rem;
                margin-bottom: 1rem;
            }
            .rs-card {
                --tone: var(--rs-accent);
                position: relative; overflow: hidden;
                display: flex; align-items: center; gap: .9rem;
                padding: 1.1rem 1.2rem 1.2rem;
                border-radius: 1rem;
                background: linear-gradient(180deg, #fff 0%, color-mix(in srgb, var(--tone) 3%, #fff) 100%);
                border: 1px solid rgb(17 24 39 / .08);
                box-shadow: 0 1px 2px rgb(0 0 0 / .04);
                transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease;
            }
            .rs-card.is-warn { --tone: var(--rs-warn); }

            /* accent line that grows on hover */
            .rs-card::after {
                content: ""; position: absolute; left: 1.2rem; bottom: 0;
                height: 3px; width: 2rem; border-radius: 3px 3px 0 0;
                background: var(--tone);
                transition: width .3s ease;
            }
            .rs-card:hover {
                transform: translateY(-2px);
                border-color: color-mix(in srgb, var(--tone) 35%, transparent);
                box-shadow: 0 10px 24px -14px color-mix(in srgb, var(--tone) 45%, transparent);
            }
            .rs-card:hover::after { width: calc(100% - 2.4rem); }

            .rs-icon {
                flex: none; width: 2.75rem; height: 2.75rem; border-radius: .8rem;
                display: grid; place-items: center;
                color: var(--tone);
                background: color-mix(in srgb, var(--tone) 11%, transparent);
                border: 1px solid color-mix(in srgb, var(--tone) 20%, transparent);
                transition: background-color .2s ease;
            }
            .rs-card:hover .rs-icon { background: color-mix(in srgb, var(--tone) 18%, transparent); }
            .rs-icon svg { width: 1.35rem; height: 1.35rem; }

            .rs-body { min-width: 0; }
            .rs-label {
                font-size: .68rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase;
                color: rgb(107 114 128);
                white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
            }
            .rs-value {
                margin-top: .15rem;
                font-size: 1.1rem; font-weight: 700; line-height: 1.2; letter-spacing: -.015em;
                color: rgb(17 24 39); font-variant-numeric: tabular-nums;
                white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
            }

            .dark .rs-card {
                background: linear-gradient(180deg, rgb(255 255 255 / .04) 0%, color-mix(in srgb, var(--tone) 6%, rgb(17 24 39)) 100%);
                border-color: rgb(255 255 255 / .08);
                box-shadow: none;
            }
            .dark .rs-card:hover {
                border-color: color-mix(in srgb, var(--tone) 40%, transparent);
                box-shadow: 0 10px 24px -14px color-mix(in srgb, var(--tone) 50%, transparent);
            }
            .dark .rs-label { color: rgb(156 163 175); }
            .dark .rs-value { color: rgb(243 244 246); }
            .dark .rs-icon { color: color-mix(in srgb, var(--tone) 75%, #fff); }

            @media (prefers-reduced-motion: reduce) {
                .rs-card, .rs-card::after, .rs-icon { transition: none; }
                .rs-card:hover { transform: none; }
            }
        </style>

        <div class="rs-grid">
            @foreach ($reportSummary as $label => $value)
                @php
                    $l = strtolower((string) $label);
                    $icon = match (true) {
                        (bool) preg_match('/outstanding|balance|owed|unpaid|due/', $l) => 'heroicon-o-clock',
                        (bool) preg_match('/paid|collected|received/', $l)             => 'heroicon-o-check-circle',
                        (bool) preg_match('/discount/', $l)                            => 'heroicon-o-receipt-percent',
                        (bool) preg_match('/vat|tax/', $l)                             => 'heroicon-o-calculator',
                        (bool) preg_match('/profit|margin|cost/', $l)                  => 'heroicon-o-scale',
                        (bool) preg_match('/invoices|lines|items|count|orders|returns/', $l) => 'heroicon-o-document-text',
                        (bool) preg_match('/total|sales|revenue|invoiced|amount/', $l) => 'heroicon-o-banknotes',
                        default                                                        => 'heroicon-o-chart-bar',
                    };
                    $needsAttention = preg_match('/outstanding|balance|owed|unpaid/i', (string) $label)
                        && preg_match('/[1-9]/', (string) $value);
                @endphp
                <div class="rs-card {{ $needsAttention ? 'is-warn' : '' }}">
                    <div class="rs-icon">
                        <x-filament::icon :icon="$icon" />
                    </div>
                    <div class="rs-body">
                        <div class="rs-label">{{ $label }}</div>
                        <div class="rs-value" title="{{ $value }}">{{ $value }}</div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    {{-- ── Column legend ───────────────────────────────────────────────── --}}
    @if (count($columnLegend))
        <details class="mb-4 rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5">
                What each column means
            </summary>
            <div class="border-t border-gray-200 px-4 py-3 dark:border-white/10">
                <dl class="space-y-1.5 text-sm">
                    @foreach ($columnLegend as $column => $meaning)
                        <div class="flex flex-wrap gap-x-2">
                            <dt class="w-40 shrink-0 font-semibold text-gray-700 dark:text-gray-200">{{ $column }}</dt>
                            <dd class="flex-1 text-gray-500 dark:text-gray-400">{{ $meaning }}</dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </details>
    @endif

    {{-- ── Native Filament table (rows, search, filters, exports) ─────── --}}
    <div id="report-table-area">
        {{ $this->table }}
    </div>

    @script
        <script>
            $wire.on('report-print-receipt', (event) => {
                if (! event || ! event.detail || typeof event.detail.html !== 'string') {
                    throw new Error('The report print content is unavailable.');
                }

                const frame = document.createElement('iframe');
                frame.style.cssText = 'position:fixed;left:-10000px;top:0;width:80mm;height:100vh;border:0;';
                document.body.appendChild(frame);

                const printDocument = frame.contentDocument;

                if (! printDocument) {
                    frame.remove();
                    throw new Error('Unable to prepare the report for printing.');
                }

                printDocument.open();
                printDocument.write(event.detail.html);
                printDocument.close();

                const printWindow = frame.contentWindow;

                if (! printWindow) {
                    frame.remove();
                    throw new Error('Unable to open the report print view.');
                }

                const cleanup = () => {
                    if (frame.parentNode) {
                        frame.remove();
                    }
                };

                printWindow.addEventListener('afterprint', cleanup, { once: true });
                setTimeout(() => {
                    printWindow.focus();
                    printWindow.print();
                }, 300);
                setTimeout(cleanup, 60000);
            });
        </script>
    @endscript
</x-filament-panels::page>
