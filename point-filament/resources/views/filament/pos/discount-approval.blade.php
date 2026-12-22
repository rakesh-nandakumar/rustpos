{{--
    "This needs an approval password or an authorization code" — for both layouts of the POS
    terminal. Opened by askApproval() (filament.pos.discount-limit-methods); the
    discount it is about is only given once the server has accepted the code.

    Above the checkout sheet and the payment editor, below the on-screen keypad
    a finger types the code on. `.stop` so a click in here never counts as a
    click outside the sheet underneath (its x-on:click.outside).
--}}
<div
    x-show="approvalOpen"
    x-cloak
    data-kb-dialog
    x-on:click.stop
    class="fixed inset-0 z-[95] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm"
    role="dialog"
    aria-modal="true"
    aria-label="Administrator approval required"
>
    <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900">
        <div class="flex items-start justify-between gap-3">
            <div class="flex items-center gap-2">
                <x-filament::icon icon="heroicon-m-key" class="h-5 w-5 text-amber-600 dark:text-amber-400" />
                <h3 class="text-lg font-semibold">Administrator approval required</h3>
            </div>
            <button type="button" x-on:click="closeApproval()" class="-me-2 -mt-1 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Cancel">
                <x-filament::icon icon="heroicon-m-x-mark" class="h-6 w-6" />
            </button>
        </div>

        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Giving a discount below the cashier limit requires approval. Ask an approved manager to enter their password or code.</p>

        <template x-if="approvalOpen"><input
            x-ref="approvalCodeInput"
            type="text"
            inputmode="numeric"
            autocomplete="off"
            autofocus
            data-scan-ignore
            data-pad="numeric"
            maxlength="12"
            spellcheck="false"
            x-model="approvalCode"
            x-on:click="padField($event, 'approvalCode', { title: 'Approval password or code', decimals: 0 })"
            x-on:keydown.enter.prevent="submitApproval()"
            :disabled="approvalBusy"
            placeholder="Administrator password"
            aria-label="Administrator approval password or code"
            class="fi-input mt-4 h-14 w-full rounded-lg border-gray-300 text-center font-mono text-2xl font-bold tracking-widest tabular-nums dark:bg-gray-800"
            style="-webkit-text-security: disc;"
        ></template>

        <p x-show="approvalError" x-text="approvalError" role="alert" class="mt-2 text-sm text-red-600 dark:text-red-400"></p>

        <div class="mt-5 flex justify-end gap-2">
            <x-filament::button size="xl" color="gray" x-on:click="closeApproval()">Cancel</x-filament::button>
            <x-filament::button size="xl" data-kb-primary x-on:click="submitApproval()" x-bind:disabled="approvalBusy">
                <span x-text="approvalBusy ? 'Checking…' : 'Approve'"></span>
            </x-filament::button>
        </div>
    </div>
</div>
