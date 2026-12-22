@php
    $money = fn ($value): string => $currencySymbol.' '.number_format((float) $value, 2);
@endphp
@if ($reconciliation)
    <div class="rounded-lg border border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
        <div class="border-b border-gray-200 px-4 py-3 text-sm font-medium dark:border-white/10">Cash Reconciliation</div>
        <div class="space-y-2 px-4 py-3 text-sm">
            <div class="flex justify-between text-gray-500 dark:text-gray-400"><span>Opening Float</span><span class="tabular-nums">{{ $money($reconciliation['opening_balance']) }}</span></div>
            <div class="flex justify-between text-gray-500 dark:text-gray-400"><span>Cash Sales</span><span class="tabular-nums">+{{ $money($reconciliation['sales_cash']) }}</span></div>
            <div class="flex justify-between text-gray-500 dark:text-gray-400"><span>Cash Refunds</span><span class="tabular-nums">-{{ $money(abs($reconciliation['refunds'])) }}</span></div>
            <div class="flex justify-between text-gray-500 dark:text-gray-400"><span>Manual Cash In</span><span class="tabular-nums">+{{ $money($reconciliation['cash_in']) }}</span></div>
            <div class="flex justify-between text-gray-500 dark:text-gray-400"><span>Manual Cash Out</span><span class="tabular-nums">-{{ $money(abs($reconciliation['cash_out'])) }}</span></div>
            @if ((float) ($reconciliation['voucher_payouts'] ?? 0) > 0)
                <div class="flex justify-between text-gray-500 dark:text-gray-400"><span>Voucher Cash-outs</span><span class="tabular-nums">-{{ $money(abs($reconciliation['voucher_payouts'])) }}</span></div>
            @endif
            <div class="mt-2 flex justify-between border-t border-gray-200 pt-2 font-semibold dark:border-white/10"><span>Expected Balance</span><span class="tabular-nums">{{ $money($reconciliation['expected_balance']) }}</span></div>
        </div>
    </div>
@endif
