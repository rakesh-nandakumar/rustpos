@php
    use App\Services\CurrentContext;
    $currency = app(CurrentContext::class)->currencyCode();
    $money = fn ($value) => $value === null ? '—' : $currency.' '.number_format((float) $value, 2);
    $prnCredits = app(\App\Services\GrnPrnCreditService::class)->displayDetails($grn);
    $activeCredit = collect($prnCredits)->where('status', '!=', 'Released')->sum('amount');
    $netTotalWithoutExpenses = $grn->net_total - $grn->expense_total;
    $paymentAmount = max(0, $netTotalWithoutExpenses - $activeCredit);
    $payments = app(\App\Services\GrnPaymentService::class)->displayDetails($grn);
    $paymentType = $grn->payment_type ?? null;
@endphp

<div class="space-y-4">
    @if ($showHeading ?? true)
        <h3 class="text-base font-semibold">Payment details</h3>
    @endif

    {{-- Amount to pay --}}
    <div class="rounded-lg border-2 border-blue-500 bg-blue-50 p-4 dark:bg-blue-900/20">
        <div class="flex justify-between items-center">
            <span class="font-bold text-lg">Amount to pay</span>
            <span class="font-bold text-xl text-blue-600 dark:text-blue-400">{{ $money($paymentAmount) }}</span>
        </div>
    </div>

    {{-- Payment Method Selection --}}
    <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
        <h4 class="font-semibold mb-3">Payment method</h4>
        <div class="grid grid-cols-5 gap-2">
            <button type="button" class="px-3 py-2 rounded border @if ($paymentType === 'cash') border-blue-500 bg-blue-50 dark:bg-blue-900/20 @else border-gray-300 dark:border-gray-600 @endif text-center text-sm" disabled>
                Cash
            </button>
            <button type="button" class="px-3 py-2 rounded border @if ($paymentType === 'card') border-blue-500 bg-blue-50 dark:bg-blue-900/20 @else border-gray-300 dark:border-gray-600 @endif text-center text-sm" disabled>
                Card
            </button>
            <button type="button" class="px-3 py-2 rounded border @if ($paymentType === 'bank_transfer') border-blue-500 bg-blue-50 dark:bg-blue-900/20 @else border-gray-300 dark:border-gray-600 @endif text-center text-sm" disabled>
                Bank transfer
            </button>
            <button type="button" class="px-3 py-2 rounded border @if ($paymentType === 'cheque') border-blue-500 bg-blue-50 dark:bg-blue-900/20 @else border-gray-300 dark:border-gray-600 @endif text-center text-sm" disabled>
                Cheque
            </button>
            <button type="button" class="px-3 py-2 rounded border @if ($paymentType === 'split') border-blue-500 bg-blue-50 dark:bg-blue-900/20 @else border-gray-300 dark:border-gray-600 @endif text-center text-sm" disabled>
                Split payment
            </button>
        </div>
    </div>

    {{-- Transaction Reference --}}
    @if (filled($grn->payment_reference))
        <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
            <div class="flex justify-between items-center gap-2">
                <span>Transaction reference</span>
                <span>{{ $grn->payment_reference }}</span>
            </div>
        </div>
    @endif

    {{-- Cheque Details --}}
    @if ($paymentType === 'cheque')
        <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
            <h4 class="font-semibold mb-2">Cheque details</h4>
            <div class="space-y-2">
                @if (filled($grn->cheque_number))
                    <div class="flex justify-between items-center gap-2">
                        <span>Cheque number</span>
                        <span>{{ $grn->cheque_number }}</span>
                    </div>
                @endif
                @if (filled($grn->cheque_bank))
                    <div class="flex justify-between items-center gap-2">
                        <span>Bank drawn on</span>
                        <span>{{ $grn->cheque_bank }}</span>
                    </div>
                @endif
                @if (filled($grn->cheque_date))
                    <div class="flex justify-between items-center gap-2">
                        <span>Cheque maturity date</span>
                        <span>{{ $grn->cheque_date }}</span>
                    </div>
                @endif
            </div>
        </div>
    @endif

    {{-- Split Payment Allocations --}}
    @if ($paymentType === 'split' && !empty($grn->payment_allocations))
        <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
            <h4 class="font-semibold mb-2">Split payment allocations</h4>
            <div class="space-y-2">
                @foreach ($grn->payment_allocations as $allocation)
                    <div class="flex justify-between items-center gap-2">
                        <span>{{ ucfirst($allocation['method'] ?? '') }}</span>
                        <span>{{ $money($allocation['amount'] ?? null) }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    {{-- PRN Credits --}}
    @if (!empty($prnCredits))
        <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
            <h4 class="font-semibold mb-2">PRN Credits</h4>
            @foreach ($prnCredits as $credit)
                <div class="flex justify-between items-center gap-2 mb-1">
                    <span>{{ $credit['reference'] }}</span>
                    <span>{{ $money($credit['amount']) }}</span>
                </div>
                <div class="text-gray-500 dark:text-gray-400 text-xs">{{ $credit['status'] }}</div>
            @endforeach
        </div>
    @endif

    {{-- Supplier Adjustment --}}
    @if ($grn->supplier_adjustment_amount > 0)
        <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
            <div class="flex justify-between items-center gap-2">
                <span>Supplier Adjustment</span>
                <span>{{ $money($grn->supplier_adjustment_amount) }}</span>
            </div>
            @if (filled($grn->supplier_adjustment_reason))
                <div class="text-gray-500 dark:text-gray-400 text-xs mt-1">
                    @if ($grn->supplier_adjustment_reason === 'shortage')
                        Shortage
                    @elseif ($grn->supplier_adjustment_reason === 'return')
                        Return
                    @elseif ($grn->supplier_adjustment_reason === 'damage')
                        Damage
                    @elseif ($grn->supplier_adjustment_reason === 'other')
                        Other: {{ $grn->supplier_adjustment_other_reason }}
                    @else
                        {{ $grn->supplier_adjustment_reason }}
                    @endif
                </div>
            @endif
        </div>
    @endif

    {{-- Payment Breakdown --}}
    <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
        <h4 class="font-semibold mb-2">Payment Breakdown</h4>
        <div class="space-y-2">
            <div class="flex justify-between items-center gap-2">
                <span>Before discounts</span>
                <span>{{ $money($grn->gross_total) }}</span>
            </div>
            <div class="flex justify-between items-center gap-2">
                <span>Free goods saving</span>
                <span>{{ $money($grn->free_discount_total) }}</span>
            </div>
            <div class="flex justify-between items-center gap-2">
                <span>Unit and line discounts</span>
                <span>{{ $money($grn->line_discount_total) }}</span>
            </div>
            <div class="flex justify-between items-center gap-2">
                <span>Bill discounts</span>
                <span>{{ $money($grn->bill_discount_total) }}</span>
            </div>
            @if ($grn->expense_total > 0)
                <div class="flex justify-between items-center gap-2 text-gray-500 dark:text-gray-400">
                    <span>Expenses (excluded from payment)</span>
                    <span>{{ $money($grn->expense_total) }}</span>
                </div>
            @endif
            <div class="flex justify-between items-center gap-2 font-semibold border-t pt-2">
                <span>Net purchase total (excluding expenses)</span>
                <span>{{ $money($netTotalWithoutExpenses) }}</span>
            </div>
        </div>
    </div>

    {{-- Saved Payments --}}
    @if (!empty($payments))
        <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
            <h4 class="font-semibold mb-2">Recorded Payments</h4>
            @foreach ($payments as $payment)
                <div class="mb-2 pb-2 border-b last:border-0 last:pb-0 last:mb-0">
                    <div class="flex justify-between items-center gap-2 font-semibold">
                        <span>{{ $payment['method'] }}</span>
                        <span>{{ $payment['amount'] === null ? 'Amount unavailable' : $money($payment['amount']) }}</span>
                    </div>
                    <div class="text-gray-500 dark:text-gray-400 text-xs mt-1">{{ $payment['status'] }}</div>
                    @if (filled($payment['reference']))
                        <div class="text-xs mt-1">Ref: {{ $payment['reference'] }}</div>
                    @endif
                    @if (filled($payment['cheque_number']))
                        <div class="text-xs">Cheque: {{ $payment['cheque_number'] }}</div>
                    @endif
                </div>
            @endforeach
        </div>
    @else
        <p class="text-sm text-gray-500 dark:text-gray-400">No payment details recorded.</p>
    @endif
</div>
