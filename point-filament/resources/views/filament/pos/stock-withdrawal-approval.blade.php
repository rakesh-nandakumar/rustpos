{{--
    "This needs an approval password" for stock withdrawal from
    the till. Opened by openStockWithdrawal() when approval is required.
--}}
<div
    x-show="stockWithdrawalApprovalOpen"
    x-cloak
    data-kb-dialog
    x-on:click.stop
    class="fixed inset-0 z-[95] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm"
    role="dialog"
    aria-modal="true"
    aria-label="Approval password required"
>
    <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900">
        <div class="flex items-start justify-between gap-3">
            <div class="flex items-center gap-2">
                <x-filament::icon icon="heroicon-m-key" class="h-5 w-5 text-amber-600 dark:text-amber-400" />
                <h3 class="text-lg font-semibold">Approval password required</h3>
            </div>
            <button type="button" x-on:click="closeStockWithdrawalApproval()" class="-me-2 -mt-1 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Cancel">
                <x-filament::icon icon="heroicon-m-x-mark" class="h-6 w-6" />
            </button>
        </div>

        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Withdrawing stock requires a Till management or Administrator approval password assigned to this till.</p>

        <template x-if="stockWithdrawalApprovalOpen"><input
            x-ref="stockWithdrawalApprovalInput"
            type="password"
            inputmode="numeric"
            autocomplete="new-password"
            autofocus
            data-scan-ignore
            data-pad="numeric"
            maxlength="{{ \App\Services\ApprovalPasswords::MAX_LENGTH }}"
            x-model="stockWithdrawalApprovalCode"
            x-on:click="padField($event, 'stockWithdrawalApprovalCode', { title: 'Approval password', decimals: 0 })"
            x-on:keydown.enter.prevent="submitStockWithdrawalApproval()"
            :disabled="stockWithdrawalApprovalBusy"
            placeholder="Approval password"
            aria-label="Till management or Administrator approval password"
            class="fi-input mt-4 h-14 w-full rounded-lg border-gray-300 text-center font-mono text-2xl font-bold tracking-widest tabular-nums dark:bg-gray-800"
        ></template>

        <p x-show="stockWithdrawalApprovalError" x-text="stockWithdrawalApprovalError" role="alert" class="mt-2 text-sm text-red-600 dark:text-red-400"></p>

        <div class="mt-5 flex justify-end gap-2">
            <x-filament::button size="xl" color="gray" x-on:click="closeStockWithdrawalApproval()">Cancel</x-filament::button>
            <x-filament::button size="xl" data-kb-primary x-on:click="submitStockWithdrawalApproval()" x-bind:disabled="stockWithdrawalApprovalBusy">
                <span x-text="stockWithdrawalApprovalBusy ? 'Checking…' : 'Approve'"></span>
            </x-filament::button>
        </div>
    </div>
</div>
