{{--
    The previewed purge plan ({@see \App\Services\Tenancy\DataPurge\PurgePlan::toSummary()}
    plus the reconciler's repairs). Shown before the operator confirms; the
    confirmation token pins exactly this plan.
--}}
@php
    $because = fn (array $reason): string => number_format($reason['count']).($reason['kind'] === 'owner'
        ? ' because they contain deleted '.mb_strtolower($reason['label'])
        : ' because they belong to deleted '.mb_strtolower($reason['label']));
@endphp

<div class="space-y-5">
    @foreach ($plan['warnings'] as $warning)
        <x-filament::callout color="warning" icon="heroicon-o-exclamation-triangle" :description="$warning" />
    @endforeach

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        @foreach ($plan['categories'] as $category)
            <div class="rounded-lg bg-gray-50 px-3 py-2 text-center dark:bg-white/5">
                <div class="text-lg font-bold text-gray-950 dark:text-white">{{ number_format($category['count']) }}</div>
                <div class="text-xs text-gray-500 dark:text-gray-400">{{ $category['label'] }}</div>
            </div>
        @endforeach
    </div>

    <div class="rounded-lg border border-danger-200 bg-danger-50 px-4 py-2 text-sm font-semibold text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-400">
        @if ($plan['total_rows'] > 0)
            Total: {{ number_format($plan['total_rows']) }} records will be permanently deleted.
        @endif
        @if ($plan['zero_stock'])
            {{ number_format($plan['zero_stock']['rows']) }} stock lot(s) and branch stock figure(s) will be set to zero.
        @endif
    </div>

    @if ($plan['also_deleted'] !== [])
        <div>
            <p class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">Also deleted automatically</p>
            <ul class="space-y-1 text-xs text-gray-600 dark:text-gray-300">
                @foreach ($plan['also_deleted'] as $also)
                    <li>
                        <span class="font-semibold">{{ $also['label'] }}</span>
                        <span class="text-gray-400">({{ number_format($also['count']) }})</span>
                        <span class="text-gray-400">—</span>
                        {{ collect($also['because'])->map($because)->implode('; ') }}
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($plan['unlinked'] !== [])
        <div>
            <p class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">Records kept, but unlinked</p>
            <ul class="space-y-1 text-xs text-gray-600 dark:text-gray-300">
                @foreach ($plan['unlinked'] as $unlinked)
                    <li>
                        <span class="font-semibold">{{ $unlinked['label'] }}</span>
                        <span class="text-gray-400">· “{{ str_replace('_', ' ', $unlinked['column']) }}” cleared on {{ number_format($unlinked['count']) }} record(s)</span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (($plan['reconcile'] ?? []) !== [])
        <div>
            <p class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">Automatic repairs</p>
            <ul class="space-y-1 text-xs text-gray-600 dark:text-gray-300">
                @foreach ($plan['reconcile'] as $repair)
                    <li>{{ $repair['description'] }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($plan['tables'] !== [])
        <details class="group">
            <summary class="cursor-pointer text-xs font-semibold text-primary-600 hover:text-primary-500 dark:text-primary-400">
                Per-table breakdown
            </summary>

            <div class="mt-2 overflow-x-auto">
                <table class="w-full text-start text-xs">
                    <thead class="border-b border-gray-200 text-gray-500 dark:border-white/10 dark:text-gray-400">
                        <tr>
                            <th class="px-2 py-1.5 text-start font-semibold">Table</th>
                            <th class="px-2 py-1.5 text-end font-semibold">Rows deleted</th>
                            <th class="px-2 py-1.5 text-end font-semibold">Selected</th>
                            <th class="px-2 py-1.5 text-end font-semibold">Pulled in</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 text-gray-700 dark:divide-white/5 dark:text-gray-300">
                        @foreach ($plan['tables'] as $row)
                            <tr>
                                <td class="px-2 py-1.5">{{ $row['label'] }}</td>
                                <td class="px-2 py-1.5 text-end tabular-nums">{{ number_format($row['count']) }}</td>
                                <td class="px-2 py-1.5 text-end tabular-nums">{{ number_format($row['selected']) }}</td>
                                <td class="px-2 py-1.5 text-end tabular-nums">{{ number_format($row['count'] - $row['selected']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif
</div>
