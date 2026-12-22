{{--
    The return staged on this bill as Refund With Exchange (`exchange`, see
    stageExchange() and App\Services\Returns\PosExchange), at the top of the
    bill in both layouts: what came back and from which sale, the return
    amount coming off the bill, and what is left to pay.

    Nothing is booked yet — paying the bill books the return with the sale —
    so removing it here simply leaves the customer's goods unreturned.
--}}
<template x-if="exchange">
    <div class="shrink-0 border-b border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-950 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100" role="status" aria-label="Exchange on this bill">
        <div class="flex items-start gap-2">
            <x-filament::icon icon="heroicon-m-arrows-right-left" class="mt-0.5 h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400" />
            <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-baseline gap-x-2">
                    <span class="font-semibold">Exchange</span>
                    <span class="text-xs text-amber-800 dark:text-amber-300">
                        returned from <span class="font-mono" x-text="exchange.invoice_number"></span>
                    </span>
                </div>
                <div class="truncate text-xs" :title="exchangeSummary()" x-text="exchangeSummary()"></div>
                <p x-show="exchange.error" class="mt-0.5 text-xs font-semibold text-red-700 dark:text-red-400" x-text="exchange.error"></p>
            </div>
            <div class="shrink-0 text-end">
                <div class="text-[10px] font-semibold tracking-wide uppercase opacity-80">Return amount</div>
                <div class="text-base font-bold tabular-nums" x-text="'-' + money(exchange.amount)"></div>
            </div>
            <button
                type="button"
                x-on:mousedown.prevent
                x-on:click="removeExchange()"
                class="ms-1 flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-amber-700 hover:bg-amber-100 dark:text-amber-300 dark:hover:bg-amber-500/20"
                title="Remove the exchange (nothing is returned)"
                aria-label="Remove the exchange"
            >
                <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4" />
            </button>
        </div>
        {{-- How far the replacement goes towards the return amount, and what
             is left: more to buy, cash to give back, or a balance to pay. --}}
        <div x-show="! exchange.error" class="mt-1.5 border-t border-amber-200 pt-1.5 dark:border-amber-500/20">
            <div class="flex items-baseline justify-between gap-2">
                <span class="text-xs" x-text="'Replacement ' + money(expectedInvoiceTotal) + ' of ' + money(exchangeCredit)"></span>
                <span class="shrink-0 font-bold tabular-nums" :class="[exchangeUncovered > 0.001 ? 'text-base' : 'text-sm', exchangeDueClass]" x-text="exchangeDueLabel + ' ' + exchangeDueText"></span>
            </div>
            <div x-show="exchangeUncovered > 0.001" class="mt-1 h-1.5 overflow-hidden rounded-full bg-red-100 dark:bg-red-500/20" aria-hidden="true">
                <div class="h-full rounded-full bg-red-500" :style="'width: ' + exchangeCoveredPercent + '%'"></div>
            </div>
        </div>
    </div>
</template>
