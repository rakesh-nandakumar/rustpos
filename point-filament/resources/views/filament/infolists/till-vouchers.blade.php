{{--
    Till History detail page: every voucher used on the shift
    (PosSessionService::voucherSummary()) — the codes applied to its sales,
    and the vouchers cashed out from its drawer with the commission kept.
--}}
@php
    $state = $getState() ?? [];
    $applied = $state['vouchers_applied'] ?? [];
    $encashed = $state['voucher_encashments'] ?? [];
    $num = fn ($v): string => number_format((float) $v, 2);
    $th = 'whitespace-nowrap px-3 py-2 font-medium';
@endphp

<div class="space-y-6">
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-gray-200 text-left text-xs uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                    <th class="{{ $th }}">Time</th>
                    <th class="{{ $th }}">Code</th>
                    <th class="{{ $th }}">Type</th>
                    <th class="{{ $th }}">Invoice</th>
                    <th class="{{ $th }} text-right">Amount</th>
                    <th class="{{ $th }} text-right">Balance left</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($applied as $voucher)
                    <tr class="border-b border-gray-100 dark:border-white/5">
                        <td class="whitespace-nowrap px-3 py-2 text-gray-600 dark:text-gray-300">{{ $voucher['time'] ?? '—' }}</td>
                        <td class="whitespace-nowrap px-3 py-2 font-mono font-semibold">{{ $voucher['code'] }}</td>
                        <td class="px-3 py-2 text-gray-600 dark:text-gray-300">{{ $voucher['type'] ?? '—' }}</td>
                        <td class="whitespace-nowrap px-3 py-2">{{ $voucher['invoice'] }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $num($voucher['amount']) }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-gray-500">{{ $voucher['balance_after'] !== null ? $num($voucher['balance_after']) : '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-3 py-4 text-center text-gray-500">No vouchers were applied on this shift.</td></tr>
                @endforelse
            </tbody>
            @if ($applied !== [])
                <tfoot>
                    <tr class="font-semibold">
                        <td colspan="4" class="px-3 py-2">{{ count($applied) }} voucher{{ count($applied) === 1 ? '' : 's' }} applied</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $num($state['vouchers_applied_total'] ?? 0) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            @endif
        </table>
    </div>

    @if ($encashed !== [])
        <div class="overflow-x-auto">
            <p class="mb-2 text-sm font-semibold text-gray-700 dark:text-gray-200">Vouchers cashed out</p>
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-left text-xs uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                        <th class="{{ $th }}">Time</th>
                        <th class="{{ $th }}">Code</th>
                        <th class="{{ $th }}">Type / holder</th>
                        <th class="{{ $th }} text-right">Value</th>
                        <th class="{{ $th }} text-right">Commission</th>
                        <th class="{{ $th }} text-right">Cash paid</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($encashed as $voucher)
                        <tr class="border-b border-gray-100 dark:border-white/5">
                            <td class="whitespace-nowrap px-3 py-2 text-gray-600 dark:text-gray-300">{{ $voucher['time'] ?? '—' }}</td>
                            <td class="whitespace-nowrap px-3 py-2 font-mono font-semibold">{{ $voucher['code'] }}</td>
                            <td class="px-3 py-2 text-gray-600 dark:text-gray-300">{{ $voucher['type'] ?? '—' }}@if (! empty($voucher['holder'])) · {{ $voucher['holder'] }}@endif</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $num($voucher['face_value']) }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-success-600 dark:text-success-400">{{ $num($voucher['commission']) }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-danger-600 dark:text-danger-400">{{ $voucher['payout'] !== null ? '-'.$num($voucher['payout']) : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="font-semibold">
                        <td colspan="3" class="px-3 py-2">Value to claim from the issuer</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $num($state['voucher_encashed_value'] ?? 0) }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $num($state['voucher_commission'] ?? 0) }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ isset($state['voucher_payouts']) ? '-'.$num($state['voucher_payouts']) : '—' }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
</div>
