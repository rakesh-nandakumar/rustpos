@php
    $payments = app(\App\Services\GrnPaymentService::class)->displayDetails($grn);
    $prnCredits = app(\App\Services\GrnPrnCreditService::class)->displayDetails($grn);
    $activeCredit = collect($prnCredits)->where('status', '!=', 'Released')->sum('amount');
    $currency = app(\App\Services\CurrentContext::class)->currencyCode();
@endphp

<div class="space-y-3">
    @if ($showHeading ?? true)
        <h3 class="text-base font-semibold">Payment details</h3>
    @endif
    @foreach ($prnCredits as $credit)
        <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
            <div class="flex flex-wrap items-center justify-between gap-2 font-semibold">
                <span>PRN credit: {{ $credit['reference'] }}</span>
                <span>{{ $currency }} {{ number_format($credit['amount'], 2) }}</span>
            </div>
            <div class="mt-2 text-gray-500 dark:text-gray-400">{{ $credit['status'] }}</div>
            @foreach ($credit['items'] as $item)
                <div class="mt-1 flex justify-between gap-2">
                    <span>{{ $item['product'] }} × {{ $item['quantity'] }}</span>
                    <span>{{ $currency }} {{ number_format($item['amount'], 2) }}</span>
                </div>
            @endforeach
        </div>
    @endforeach
    @if ($activeCredit > 0 && $grn->net_total !== null)
        <div class="flex justify-between gap-2 text-sm font-semibold">
            <span>Amount after PRN credit</span>
            <span>{{ $currency }} {{ number_format(max(0, (float) $grn->net_total - $activeCredit), 2) }}</span>
        </div>
    @endif
    @if ($payments === [])
        <p class="text-sm text-gray-500 dark:text-gray-400">No payment details recorded.</p>
    @else
        @foreach ($payments as $payment)
            <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-2 font-semibold">
                    <span>{{ $payment['method'] }}</span>
                    <span>{{ $payment['amount'] === null ? 'Amount unavailable' : $currency.' '.number_format((float) $payment['amount'], 2) }}</span>
                </div>
                <dl class="mt-2 grid gap-2 sm:grid-cols-2">
                    <div><dt class="text-gray-500 dark:text-gray-400">Status</dt><dd>{{ $payment['status'] }}</dd></div>
                    @if (filled($payment['payment_number']))
                        <div><dt class="text-gray-500 dark:text-gray-400">Payment number</dt><dd>{{ $payment['payment_number'] }}</dd></div>
                    @endif
                    @if (filled($payment['reference']))
                        <div><dt class="text-gray-500 dark:text-gray-400">Transaction reference</dt><dd>{{ $payment['reference'] }}</dd></div>
                    @endif
                    @if (filled($payment['cheque_number']))
                        <div><dt class="text-gray-500 dark:text-gray-400">Cheque number</dt><dd>{{ $payment['cheque_number'] }}</dd></div>
                    @endif
                    @if (filled($payment['cheque_bank']))
                        <div><dt class="text-gray-500 dark:text-gray-400">Bank drawn on</dt><dd>{{ $payment['cheque_bank'] }}</dd></div>
                    @endif
                    @if (filled($payment['cheque_date']))
                        <div><dt class="text-gray-500 dark:text-gray-400">Cheque maturity date</dt><dd>{{ $payment['cheque_date'] }}</dd></div>
                    @endif
                </dl>
            </div>
        @endforeach
    @endif
</div>
