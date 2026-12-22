{{--
    Sale Sync Issues detail: the till sale exactly as the terminal recorded it
    (lines, payments), with what is wrong with each line today beside it. Built
    by ViewQueuedSale::detail() from the stored payload and, for a sale still
    waiting, QueuedSaleDiagnoser.
--}}
@php
    $detail = $getState() ?? [];
    $lines = $detail['lines'] ?? [];
    $payments = $detail['payments'] ?? [];
    $saleIssues = $detail['sale_issues'] ?? [];
    $num = fn ($v): string => number_format((float) $v, 2);
    $qty = fn ($v): string => rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
@endphp

<div class="space-y-4">
    @if ($saleIssues !== [])
        <ul class="space-y-1 rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300">
            @foreach ($saleIssues as $issue)
                <li>• {{ $issue['message'] }}</li>
            @endforeach
        </ul>
    @endif

    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-gray-200 text-left text-xs uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                    <th class="px-3 py-2 font-medium">Item</th>
                    <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Qty</th>
                    <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Price quoted</th>
                    <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Line total</th>
                    <th class="px-3 py-2 font-medium">Problem now</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($lines as $line)
                    <tr class="border-b border-gray-100 align-top dark:border-white/5">
                        <td class="px-3 py-2">
                            {{ $line['name'] }}
                            @if ($line['discount'])
                                <span class="ml-1 text-xs text-gray-500 dark:text-gray-400">(discount {{ $line['discount'] }})</span>
                            @endif
                        </td>
                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $qty($line['quantity']) }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $num($line['price']) }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $num($line['quantity'] * $line['price']) }}</td>
                        <td class="px-3 py-2">
                            @forelse ($line['issues'] as $issue)
                                <p class="text-danger-600 dark:text-danger-400">{{ $issue['message'] }}</p>
                            @empty
                                <span class="text-gray-400">—</span>
                            @endforelse
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-3 py-4 text-center text-gray-500">No lines recorded.</td>
                    </tr>
                @endforelse
            </tbody>
            @if ($detail['total'] !== null)
                <tfoot>
                    <tr>
                        <td colspan="3" class="px-3 py-2 text-right font-semibold">Total the customer paid</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right font-semibold tabular-nums">{{ $num($detail['total']) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            @endif
        </table>
    </div>

    @if (($detail['discount'] ?? 0) > 0)
        <p class="text-sm text-gray-600 dark:text-gray-300">Whole-sale discount given: <strong>{{ $num($detail['discount']) }}</strong></p>
    @endif

    <div>
        <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Paid with</h4>
        <ul class="text-sm">
            @forelse ($payments as $payment)
                <li class="flex justify-between gap-4 border-b border-gray-100 py-1 dark:border-white/5">
                    <span class="capitalize">{{ $payment['method'] }}@if ($payment['reference']) <span class="text-gray-500">— {{ $payment['reference'] }}</span>@endif</span>
                    <span class="tabular-nums">{{ $num($payment['amount']) }}</span>
                </li>
            @empty
                <li class="text-gray-500">No payments recorded.</li>
            @endforelse
        </ul>
    </div>

    @if (! empty($detail['note']))
        <p class="text-sm text-gray-600 dark:text-gray-300">Note on the sale: {{ $detail['note'] }}</p>
    @endif
</div>
