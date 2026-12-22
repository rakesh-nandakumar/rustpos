<div
    x-show="priceChangeApprovalOpen"
    x-cloak
    data-kb-dialog
    x-on:click.stop
    x-on:keydown.escape.window="if (priceChangeApprovalOpen) closePriceChangeApproval()"
    class="fixed inset-0 z-[96] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm"
    role="dialog"
    aria-modal="true"
    aria-label="Price change approval required"
>
    <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900">
        <div class="flex items-start justify-between gap-3">
            <div class="flex items-center gap-2">
                <x-filament::icon icon="heroicon-m-key" class="h-5 w-5 text-amber-600 dark:text-amber-400" />
                <h3 class="text-lg font-semibold">Price change approval required</h3>
            </div>
            <button type="button" x-on:click="closePriceChangeApproval()" x-bind:disabled="priceChangeApprovalBusy" class="-me-2 -mt-1 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200 disabled:opacity-50" aria-label="Cancel">
                <x-filament::icon icon="heroicon-m-x-mark" class="h-6 w-6" />
            </button>
        </div>

        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Changing a unit price at the till requires a Price Change approval password. Ask an approved manager to enter their password.</p>

        <template x-if="priceChangeApprovalOpen"><input
            x-ref="priceChangeApprovalInput"
            type="text"
            inputmode="numeric"
            autocomplete="off"
            autofocus
            data-scan-ignore
            data-pad="numeric"
            maxlength="4"
            spellcheck="false"
            x-model="priceChangeApprovalCode"
            x-on:click="padField($event, 'priceChangeApprovalCode', { title: 'Price Change approval password', decimals: 0 })"
            x-on:keydown.enter.prevent="submitPriceChangeApproval()"
            placeholder="Price Change password"
            aria-label="Price Change approval password"
            class="fi-input mt-4 h-14 w-full rounded-lg border-gray-300 text-center font-mono text-2xl font-bold tracking-widest tabular-nums dark:bg-gray-800"
            style="-webkit-text-security: disc;"
        ></template>

        <p x-show="priceChangeApprovalError" x-text="priceChangeApprovalError" role="alert" class="mt-2 text-sm text-red-600 dark:text-red-400"></p>

        <div class="mt-5 flex justify-end gap-2">
            <x-filament::button size="xl" color="gray" x-on:click="closePriceChangeApproval()" x-bind:disabled="priceChangeApprovalBusy">Cancel</x-filament::button>
            <x-filament::button size="xl" data-kb-primary x-on:click="submitPriceChangeApproval()" x-bind:disabled="priceChangeApprovalBusy">
                <span x-text="priceChangeApprovalBusy ? 'Checking…' : 'Approve'"></span>
            </x-filament::button>
        </div>
    </div>
</div>
