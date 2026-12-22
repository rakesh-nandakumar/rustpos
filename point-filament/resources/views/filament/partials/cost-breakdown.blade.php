{{--
    How a received product's Cost Price was arrived at, and the price levels it
    leads to. $breakdown is App\Services\CostBreakdown::forItem(); $currency the
    workspace's symbol. Used on a GRN and on the product it was received for.
--}}
@php
    $money = fn (?float $value): string => $value === null ? '—' : ($value < 0 ? '−' : '').$currency.' '.number_format(abs($value), 2);
    $unit = function (?float $value) use ($currency): string {
        if ($value === null) {
            return '—';
        }
        $text = number_format(abs($value), 4, '.', ',');
        $text = preg_replace('/(\.\d{2}\d*?)0+$/', '$1', $text);

        return ($value < 0 ? '−' : '').$currency.' '.$text;
    };
    $steps = $breakdown['steps'];
@endphp
@if ($steps === [])
    <p class="text-sm text-gray-500 dark:text-gray-400">No Supplier Price or Cost Price was recorded for this line, so its cost is unknown.</p>
@else
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-xs text-gray-500 dark:text-gray-400">
                    <th class="px-2 py-1 font-medium">Step</th>
                    <th class="px-2 py-1 text-right font-medium">Per unit</th>
                    <th class="px-2 py-1 text-right font-medium">Line</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($steps as $step)
                    <tr @class([
                        'border-t border-gray-100 align-top dark:border-white/5',
                        'font-semibold' => $step['kind'] === 'subtotal',
                        'bg-gray-50 font-bold dark:bg-white/5' => $step['kind'] === 'total',
                    ])>
                        <td class="px-2 py-1">
                            {{ $step['label'] }}
                            @if ($step['detail'])
                                <span class="block text-xs font-normal text-gray-500 dark:text-gray-400">{{ $step['detail'] }}</span>
                            @endif
                        </td>
                        <td @class(['whitespace-nowrap px-2 py-1 text-right tabular-nums', 'text-success-600 dark:text-success-400' => in_array($step['kind'], ['minus', 'adjust'], true)])>{{ $unit($step['unit']) }}</td>
                        <td @class(['whitespace-nowrap px-2 py-1 text-right tabular-nums', 'text-success-600 dark:text-success-400' => $step['kind'] === 'minus'])>{{ $money($step['line']) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tbody class="text-gray-600 dark:text-gray-300">
                <tr class="border-t-2 border-gray-200 dark:border-white/10">
                    <td class="px-2 py-1">Minimum Selling Price
                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ ($breakdown['minimum_entered'] ?? false) ? 'Entered on the receipt' : ($breakdown['markup'] === null ? 'The Cost Price: the product has no markup' : 'Cost Price + '.rtrim(rtrim(number_format($breakdown['markup'], 2), '0'), '.').'% markup') }}</span>
                    </td>
                    <td class="whitespace-nowrap px-2 py-1 text-right tabular-nums">{{ $money($breakdown['minimum']) }}</td>
                    <td></td>
                </tr>
                <tr class="border-t border-gray-100 dark:border-white/5">
                    <td class="px-2 py-1">Cashier Discount Limit</td>
                    <td class="whitespace-nowrap px-2 py-1 text-right tabular-nums">{{ $money($breakdown['limit']) }}</td>
                    <td></td>
                </tr>
                <tr class="border-t border-gray-100 dark:border-white/5">
                    <td class="px-2 py-1">Selling Price
                        @if ($breakdown['margin'] !== null)
                            <span class="block text-xs text-gray-500 dark:text-gray-400">Margin {{ $money($breakdown['margin']) }} ({{ number_format($breakdown['margin_percent'] ?? 0, 1) }}%)</span>
                        @endif
                    </td>
                    <td class="whitespace-nowrap px-2 py-1 text-right font-semibold tabular-nums">{{ $money($breakdown['selling']) }}</td>
                    <td></td>
                </tr>
            </tbody>
        </table>
    </div>
@endif
