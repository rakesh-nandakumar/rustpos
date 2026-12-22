{{-- Vellix AI's daily reorder hub (App\Filament\Pages\AiOrderRecommendations).
     Groups OrderRecommendationEngine's output by supplier and hands off to a
     pre-filled purchase order per group. --}}
<x-filament-panels::page>
    @php
        $meta = $this->meta();
        $stats = $this->stats();
        $groups = $this->groups();
        $slowMoving = $this->slowMovingRows();
        $branches = $this->branchOptions();
    @endphp

    {{-- ── What this page is for ──────────────────────────────────────── --}}
    <div class="mb-4 flex items-start gap-2 rounded-xl border border-gray-200 bg-gray-50/80 px-4 py-3 text-sm leading-snug text-gray-600 dark:border-white/10 dark:bg-white/5 dark:text-gray-300">
        <x-filament::icon icon="heroicon-m-sparkles" class="mt-0.5 h-5 w-5 shrink-0 text-primary-500 dark:text-primary-400" />
        <div class="min-w-0 space-y-1">
            <div>{{ \App\Support\Ai\AiBrand::TAGLINE }}</div>
            <div class="text-xs text-gray-500 dark:text-gray-400">
                Nothing here places an order by itself — pick a supplier group below to open a purchase order pre-filled with its recommendations, review every line, then confirm it.
            </div>
        </div>
    </div>

    {{-- ── Branch + mode controls ─────────────────────────────────────── --}}
    <div class="mb-4 flex flex-wrap items-end gap-4 rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
        @if (count($branches) > 1)
            <label class="text-sm">
                <span class="mb-1 block text-gray-500 dark:text-gray-400">Branch</span>
                <select wire:model.live="branchId"
                        class="fi-input rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-800"
                        style="min-width: 12rem">
                    @foreach ($branches as $branch)
                        <option value="{{ $branch['id'] }}">{{ $branch['name'] }}</option>
                    @endforeach
                </select>
            </label>
        @endif

        <label class="text-sm">
            <span class="mb-1 block text-gray-500 dark:text-gray-400">Mode</span>
            <select wire:model.live="mode"
                    class="fi-input rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-800"
                    style="min-width: 16rem">
                <option value="{{ \App\Services\Ai\OrderRecommendationEngine::MODE_AI }}">AI recommendations</option>
                <option value="{{ \App\Services\Ai\OrderRecommendationEngine::MODE_REORDER_LEVEL }}">Below reorder level only</option>
            </select>
        </label>

        <div class="ml-auto text-xs text-gray-400 dark:text-gray-500">
            {{ \App\Support\Ai\AiBrand::POWERED_BY }}
            @if (($meta['products_analysed'] ?? 0) > 0)
                · {{ $meta['products_analysed'] }} product(s) analysed
                · {{ $meta['history_days'] ?? 30 }} days of sales history at {{ $this->branchName() }}
                @if (! empty($meta['generated_at']))
                    · generated {{ \Illuminate\Support\Carbon::parse($meta['generated_at'])->diffForHumans() }}
                @endif
            @endif
        </div>
    </div>

    {{-- ── Hero strip ─────────────────────────────────────────────────── --}}
    @if (($meta['products_analysed'] ?? 0) > 0)
        <div class="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="rounded-xl border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900">
                <div class="text-xs text-gray-500 dark:text-gray-400">Below reorder level</div>
                <div class="text-2xl font-bold text-danger-600 dark:text-danger-400">{{ $stats['below_reorder_level'] }}</div>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900">
                <div class="text-xs text-gray-500 dark:text-gray-400">Run out before delivery</div>
                <div class="text-2xl font-bold text-warning-600 dark:text-warning-400">{{ $stats['runs_out_before_delivery'] }}</div>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900">
                <div class="text-xs text-gray-500 dark:text-gray-400">Trending up</div>
                <div class="text-2xl font-bold text-info-600 dark:text-info-400">{{ $stats['trending_up'] }}</div>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900">
                <div class="text-xs text-gray-500 dark:text-gray-400">Slow-moving</div>
                <div class="text-2xl font-bold text-gray-500 dark:text-gray-400">{{ $stats['slow_moving'] }}</div>
            </div>
        </div>
    @endif

    {{-- ── Supplier groups ────────────────────────────────────────────── --}}
    @if (empty($groups))
        <div class="rounded-xl border border-dashed border-gray-300 p-8 text-center text-sm text-gray-500 dark:border-white/10 dark:text-gray-400">
            @if (! $this->branchId)
                Pick a branch above to see {{ \App\Support\Ai\AiBrand::NAME }}'s recommendations.
            @else
                {{ \App\Support\Ai\AiBrand::NAME }} found nothing to reorder at {{ $this->branchName() }} right now — stock cover looks healthy.
            @endif
        </div>
    @else
        <div class="space-y-4">
            @foreach ($groups as $group)
                <div class="overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-gray-50/60 px-4 py-3 dark:border-white/10 dark:bg-white/5">
                        <div class="font-semibold text-gray-900 dark:text-white">
                            {{ $group['supplier_name'] }}
                            <span class="ml-1 text-xs font-normal text-gray-500 dark:text-gray-400">({{ count($group['rows']) }} product(s))</span>
                        </div>
                        @if ($group['create_url'])
                            <x-filament::button tag="a" href="{{ $group['create_url'] }}" size="sm" color="primary" icon="heroicon-m-sparkles">
                                Create purchase order
                            </x-filament::button>
                        @endif
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs uppercase text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="px-4 py-2">Product</th>
                                    <th class="px-4 py-2">Signal</th>
                                    <th class="px-4 py-2 text-right">On hand</th>
                                    <th class="px-4 py-2 text-right">Avg/day</th>
                                    <th class="px-4 py-2 text-right">Incoming</th>
                                    <th class="px-4 py-2 text-right">AI recommends</th>
                                    <th class="px-4 py-2">AI reasoning</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($group['rows'] as $row)
                                    <tr>
                                        <td class="px-4 py-2">
                                            <div class="font-medium text-gray-900 dark:text-white">{{ $row['product_name'] }}</div>
                                            @if ($row['sku'])
                                                <div class="text-xs text-gray-400">{{ $row['sku'] }}</div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-2">
                                            <x-filament::badge :color="\App\Services\Ai\RecommendationExplainer::SIGNAL_COLORS[$row['signal']] ?? 'gray'">
                                                {{ \App\Services\Ai\RecommendationExplainer::SIGNAL_LABELS[$row['signal']] ?? $row['signal'] }}
                                            </x-filament::badge>
                                        </td>
                                        <td class="px-4 py-2 text-right tabular-nums">{{ rtrim(rtrim(number_format($row['on_hand'], 2), '0'), '.') ?: '0' }}</td>
                                        <td class="px-4 py-2 text-right tabular-nums">{{ rtrim(rtrim(number_format($row['velocity_per_day'], 2), '0'), '.') ?: '0' }}</td>
                                        <td class="px-4 py-2 text-right tabular-nums">{{ rtrim(rtrim(number_format($row['incoming'], 2), '0'), '.') ?: '0' }}</td>
                                        <td class="px-4 py-2 text-right font-semibold tabular-nums text-primary-600 dark:text-primary-400">
                                            {{ rtrim(rtrim(number_format($row['recommended_quantity'], 2), '0'), '.') ?: '0' }}
                                            {{ $row['unit_label'] }}
                                        </td>
                                        <td class="max-w-md px-4 py-2 text-xs text-gray-500 dark:text-gray-400" title="{{ implode(' ', $row['reasons']) }}">
                                            {{ $row['reasons'][0] ?? '' }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    {{-- ── Slow-moving (collapsible) ──────────────────────────────────── --}}
    @if (! empty($slowMoving))
        <details class="mt-6 overflow-hidden rounded-xl border border-gray-200 dark:border-white/10">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5">
                Slow-moving ({{ count($slowMoving) }}) — {{ \App\Support\Ai\AiBrand::NAME }} suggests not reordering these
            </summary>
            <div class="overflow-x-auto border-t border-gray-200 dark:border-white/10">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs uppercase text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="px-4 py-2">Product</th>
                            <th class="px-4 py-2 text-right">On hand</th>
                            <th class="px-4 py-2">Why</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($slowMoving as $row)
                            <tr>
                                <td class="px-4 py-2 text-gray-900 dark:text-white">{{ $row['product_name'] }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">{{ rtrim(rtrim(number_format($row['on_hand'], 2), '0'), '.') ?: '0' }}</td>
                                <td class="px-4 py-2 text-xs text-gray-500 dark:text-gray-400">{{ $row['reasons'][0] ?? '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif
</x-filament-panels::page>
