{{--
    Till History detail page: a till session's activity log, from opening to
    closing (TillHistoryService::activity()). The opening and closing rows are
    shaded; the Drawer column is the cash that should be in the till after
    each row.
--}}
@php
    $events = $getState() ?? [];
    $num = fn ($v): string => number_format((float) $v, 2);
@endphp

<div class="overflow-x-auto">
    <table class="w-full text-sm">
        <thead>
            <tr class="border-b border-gray-200 text-left text-xs uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                <th class="whitespace-nowrap px-3 py-2 font-medium">Time</th>
                <th class="whitespace-nowrap px-3 py-2 font-medium">Activity</th>
                <th class="px-3 py-2 font-medium">Details</th>
                <th class="whitespace-nowrap px-3 py-2 font-medium">By</th>
                <th class="whitespace-nowrap px-3 py-2 text-right font-medium">In</th>
                <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Out</th>
                <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Drawer</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($events as $event)
                @php $isEvent = in_array($event['kind'], ['opened', 'closed'], true); @endphp
                <tr @class([
                    'border-b border-gray-100 dark:border-white/5',
                    'bg-gray-50 font-semibold dark:bg-white/5' => $isEvent,
                ])>
                    <td class="whitespace-nowrap px-3 py-2 text-gray-600 dark:text-gray-300">{{ $event['at']?->format('d M, H:i:s') ?? '—' }}</td>
                    <td class="whitespace-nowrap px-3 py-2">{{ $event['label'] }}</td>
                    <td class="px-3 py-2 text-gray-600 dark:text-gray-300">{{ $event['detail'] ?? '' }}</td>
                    <td class="whitespace-nowrap px-3 py-2 text-gray-600 dark:text-gray-300">{{ $event['by'] ?? '—' }}</td>
                    <td class="whitespace-nowrap px-3 py-2 text-right text-success-600 dark:text-success-400">{{ $event['in'] !== null ? '+'.$num($event['in']) : '' }}</td>
                    <td class="whitespace-nowrap px-3 py-2 text-right text-danger-600 dark:text-danger-400">{{ $event['out'] !== null ? '-'.$num($event['out']) : '' }}</td>
                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $event['balance'] !== null ? $num($event['balance']) : '' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="px-3 py-4 text-center text-gray-500">No activity recorded.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
