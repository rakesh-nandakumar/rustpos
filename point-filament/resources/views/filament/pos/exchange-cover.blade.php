{{--
    An exchange whose replacement does not use up the return amount: how much
    more has to be bought, and the two ways on. Opened by paying such a bill
    (openExchangeCover(), filament.pos.exchange-cover-methods). Adding items is
    the default and has the focus; giving the rest back in cash is confirmed on
    a second step, with an approval password where the business uses them.
--}}
<div
    x-show="exchangeCoverOpen"
    x-cloak
    data-kb-dialog
    x-on:click.stop
    class="fixed inset-0 z-[95] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm"
    role="dialog"
    aria-modal="true"
    aria-label="Cover the exchange"
>
    <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900">
        <div class="flex items-start justify-between gap-3">
            <div class="flex items-center gap-2">
                <x-filament::icon icon="heroicon-m-arrows-right-left" class="h-5 w-5 text-amber-600 dark:text-amber-400" />
                <h3 class="text-lg font-semibold" x-text="exchangeCoverStep === 'cash' ? 'Give the rest back in cash' : 'Exchange not covered yet'"></h3>
            </div>
            <button type="button" x-on:click="closeExchangeCover()" class="-me-2 -mt-1 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Close">
                <x-filament::icon icon="heroicon-m-x-mark" class="h-6 w-6" />
            </button>
        </div>

        <div class="mt-3 space-y-1 text-sm">
            <div class="flex justify-between text-gray-600 dark:text-gray-300">
                <span>Returned goods</span>
                <span class="tabular-nums" x-text="money(exchangeCredit)"></span>
            </div>
            <div class="flex justify-between text-gray-600 dark:text-gray-300">
                <span>Replacement items</span>
                <span class="tabular-nums" x-text="'-' + money(expectedInvoiceTotal)"></span>
            </div>
        </div>
        <div class="mt-3 rounded-lg bg-red-50 p-3 text-center text-red-950 dark:bg-red-500/10 dark:text-red-100">
            <div class="text-sm font-semibold" x-text="exchangeCoverStep === 'cash' ? 'Cash to give the customer' : 'The customer still has to buy'"></div>
            <div class="text-3xl font-black tabular-nums text-red-700 dark:text-red-400" x-text="'-' + money(exchangeUncovered)"></div>
        </div>

        <template x-if="exchangeCoverOpen && exchangeCoverStep === 'items'">
            <div class="mt-5 space-y-2">
                <x-filament::button size="xl" class="w-full" data-kb-primary x-on:click="exchangeAddItems()">Add more items</x-filament::button>
                <x-filament::button size="xl" color="gray" class="w-full" x-on:click="exchangeChooseCash()">
                    <span x-text="'Give ' + money(exchangeUncovered) + ' back in cash'"></span>
                </x-filament::button>
                <p class="pt-1 text-center text-xs text-gray-500 dark:text-gray-400"><kbd class="font-sans font-semibold">↑ ↓</kbd> choose · <kbd class="font-sans font-semibold">Enter</kbd> select · <kbd class="font-sans font-semibold">Esc</kbd> close</p>
            </div>
        </template>

        <template x-if="exchangeCoverOpen && exchangeCoverStep === 'cash'">
            <div class="mt-4">
                <template x-if="approvalNeeded?.pos_exchange_cash_back">
                    <div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">Needs a Return approval or Administrator password.</p>
                        <input
                            x-ref="exchangeCashInput"
                            type="password"
                            inputmode="numeric"
                            autocomplete="new-password"
                            autofocus
                            data-scan-ignore
                            data-pad="numeric"
                            maxlength="{{ \App\Services\ApprovalPasswords::MAX_LENGTH }}"
                            x-model="exchangeCashCode"
                            x-on:click="padField($event, 'exchangeCashCode', { title: 'Approval password', decimals: 0 })"
                            x-on:keydown.enter.prevent="approveExchangeCash()"
                            :disabled="exchangeCashBusy"
                            placeholder="Approval password"
                            aria-label="Approval password"
                            class="fi-input mt-2 h-14 w-full rounded-lg border-gray-300 text-center font-mono text-2xl font-bold tracking-widest tabular-nums dark:bg-gray-800"
                        >
                    </div>
                </template>
                <p x-show="exchangeCashError" x-text="exchangeCashError" role="alert" class="mt-2 text-sm text-red-600 dark:text-red-400"></p>
                <div class="mt-5 flex justify-end gap-2">
                    <x-filament::button size="xl" color="gray" x-on:click="exchangeAddItems()">Add more items</x-filament::button>
                    <x-filament::button size="xl" data-kb-primary x-on:click="approveExchangeCash()" x-bind:disabled="exchangeCashBusy">
                        <span x-text="exchangeCashBusy ? 'Checking…' : 'Approve cash back'"></span>
                    </x-filament::button>
                </div>
            </div>
        </template>
    </div>
</div>
