<x-filament-panels::page>
    @php
        $viewData = $this->getViewData();
        $reportSummary = $viewData['reportSummary'] ?? [];
        $branchOptions = $viewData['branchOptions'] ?? [
            'branches' => [],
            'selected' => 'all',
            'show_selector' => false,
        ];
        $reportDescription = $this->reportDescription();
        $columnLegend = $this->columnLegend();
        $showMoreVisible = $this->getShowMoreVisible();
        $showMoreUrl = request()->fullUrlWithQuery(['show_more' => '1']);
    @endphp

    {{-- ── What this report is for ─────────────────────────────────────── --}}
    @if ($reportDescription !== '')
        <div class="mb-4 flex items-start gap-2 rounded-xl border border-gray-200 bg-gray-50/80 px-4 py-3 text-sm leading-snug text-gray-600 dark:border-white/10 dark:bg-white/5 dark:text-gray-300">
            <x-filament::icon icon="heroicon-m-information-circle" class="mt-0.5 h-5 w-5 shrink-0 text-primary-500 dark:text-primary-400" />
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

    {{-- ── Branch selector + report-specific controls ────────────────── --}}
    @if ($branchOptions['show_selector'] || trim($this->extraFilters()) !== '')
        <div class="mb-4 flex flex-wrap items-end gap-3 rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
            @if ($branchOptions['show_selector'])
                <label class="text-sm">
                    <span class="mb-1 block text-gray-500">Branch</span>
                    <select wire:model.live="branchId"
                            class="fi-input rounded-lg border-gray-300 text-sm dark:bg-gray-800">
                        <option value="all">All branches</option>
                        @foreach ($branchOptions['branches'] as $branch)
                            <option value="{{ $branch['id'] }}" @selected($branch['id'] == $branchOptions['selected'])>{{ $branch['name'] }}</option>
                        @endforeach
                    </select>
                    <span class="mt-1 block text-xs text-gray-400 dark:text-gray-500">Choose one branch, or keep "All branches" to see the whole company. Only branches you have access to are listed.</span>
                </label>
            @endif

            {!! $this->extraFilters() !!}
        </div>
    @endif

    {{-- ── Summary cards ──────────────────────────────────────────────── --}}
    @if (count($reportSummary))
        <div class="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($reportSummary as $label => $value)
                <div class="rounded-xl border border-t-4 border-t-primary-500 border-gray-200 bg-white p-4 shadow-sm dark:border-white/10 dark:border-t-primary-400 dark:bg-gray-900">
                    <div class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $label }}</div>
                    <div class="mt-1 text-xl font-bold tabular-nums text-gray-900 dark:text-white">{{ $value }}</div>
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
    {{ $this->table }}

    {{-- ── Show More button at bottom ───────────────────────────────────── --}}
    @if ($showMoreVisible)
        <div class="mt-4 flex justify-center">
            <a href="{{ $showMoreUrl }}" class="inline-flex items-center gap-2 rounded-lg bg-primary-600 px-6 py-2.5 text-sm font-medium text-white transition hover:bg-primary-700 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 dark:bg-primary-500 dark:hover:bg-primary-600">
                <x-filament::icon icon="heroicon-o-plus" class="h-5 w-5" />
                Show More
            </a>
        </div>
    @endif
</x-filament-panels::page>
