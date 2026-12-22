{{--
    Every sale a discount authorization code was spent on, and what it allowed.
    Opened from the list of codes — see DiscountAuthorizationResource.
--}}
@php
    $money = fn (mixed $value): string => $value === null ? '—' : $currency.' '.number_format((float) $value, 2);
    $qty = fn (mixed $value): string => rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
@endphp
<div class="space-y-4">
    @forelse ($uses as $use)
        <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <span class="font-semibold">{{ $use->invoice?->invoice_number ?? 'Invoice removed' }}@if ($use->invoice?->trashed()) <span class="font-normal text-gray-500 dark:text-gray-400">(voided)</span>@endif</span>
                <span class="text-gray-500 dark:text-gray-400">{{ $use->used_at?->format('d M Y, H:i') }} · {{ $use->cashier?->name ?? 'Unknown cashier' }} · {{ $use->branch?->name ?? '—' }}</span>
            </div>
            <div class="mt-2 overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr class="text-left text-xs text-gray-500 dark:text-gray-400">
                            <th class="py-1 pr-3 font-medium">Item</th>
                            <th class="py-1 pr-3 text-right font-medium">Selling Price</th>
                            <th class="py-1 pr-3 text-right font-medium">Cashier limit</th>
                            <th class="py-1 pr-3 text-right font-medium">Minimum</th>
                            <th class="py-1 text-right font-medium">Sold at</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($use->details ?? [] as $line)
                            <tr class="border-t border-gray-100 dark:border-white/5">
                                @if (isset($line['bill_discount']))
                                    <td class="py-1 pr-3" colspan="4">Discount on the whole bill</td>
                                    <td class="py-1 text-right tabular-nums">−{{ $money($line['bill_discount']) }}</td>
                                @else
                                    <td class="py-1 pr-3">{{ $line['product'] ?? 'Item' }} × {{ $qty($line['quantity'] ?? 0) }}</td>
                                    <td class="py-1 pr-3 text-right tabular-nums">{{ $money($line['selling'] ?? null) }}</td>
                                    <td class="py-1 pr-3 text-right tabular-nums">{{ $money($line['limit'] ?? null) }}</td>
                                    <td class="py-1 pr-3 text-right tabular-nums">{{ $money($line['minimum'] ?? null) }}</td>
                                    <td class="py-1 text-right font-semibold tabular-nums">{{ $money($line['charged'] ?? null) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Given below the cashier limit: {{ $money($use->below_limit_total) }}</p>
        </div>
    @empty
        <p class="text-sm text-gray-500 dark:text-gray-400">This code has not been used.</p>
    @endforelse
</div>
