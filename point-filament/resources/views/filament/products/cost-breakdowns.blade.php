{{--
    How this product's Cost Price was arrived at: its latest receipts, newest
    first, each with the full calculation (App\Services\CostBreakdown). Shown on
    the product form; read-only.
--}}
@php
    $money = fn (mixed $value): string => $value === null ? 'Unknown' : $currency.' '.number_format((float) $value, 2);
@endphp
<div class="space-y-3">
    <div>
        <h4 class="text-sm font-semibold">How the Cost Price is calculated</h4>
        <p class="text-xs text-gray-500 dark:text-gray-400">
            Supplier Price, less unit and line discounts, less this item's share of the bill discounts - then spread over everything received, free goods included.
            @if ($pools !== [])
                Stock of this product is one pool per branch, valued at the weighted average of its receipts:
                {{ collect($pools)->map(fn (array $pool): string => $pool['branch'].' '.$money($pool['cost']))->implode(', ') }}.
            @endif
        </p>
    </div>

    @forelse ($receipts as $receipt)
        <details class="rounded-lg border border-gray-200 dark:border-white/10" @if ($loop->first) open @endif>
            <summary class="flex cursor-pointer flex-wrap items-baseline justify-between gap-2 p-3 text-sm">
                <span>
                    <span class="font-medium">{{ $receipt['grn_number'] }}</span>
                    <span class="text-gray-500 dark:text-gray-400">· {{ $receipt['supplier'] ?? 'No supplier' }} · {{ $receipt['branch'] }} · {{ $receipt['date'] }} · {{ $receipt['quantity'] }}</span>
                </span>
                <span class="font-semibold tabular-nums">Cost Price {{ $money($receipt['breakdown']['cost']) }}</span>
            </summary>
            <div class="border-t border-gray-100 p-3 dark:border-white/5">
                @include('filament.partials.cost-breakdown', ['breakdown' => $receipt['breakdown']])
            </div>
        </details>
    @empty
        <p class="rounded-lg border border-gray-200 p-3 text-sm text-gray-500 dark:border-white/10 dark:text-gray-400">Nothing has been received on a GRN yet, so there is no cost to break down.</p>
    @endforelse
</div>
