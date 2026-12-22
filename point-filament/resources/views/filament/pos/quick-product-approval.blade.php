{{--
    "This needs an Administrator approval password" for creating a new product
    from the POS screen. Opened by openQuickProduct() when approval is required.
--}}
<div
    x-show="quickProductApprovalOpen"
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
            <button type="button" x-on:click="closeQuickProductApproval()" class="-me-2 -mt-1 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Cancel">
                <x-filament::icon icon="heroicon-m-x-mark" class="h-6 w-6" />
            </button>
        </div>

        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Creating a new product from the till requires an Administrator approval password. Ask someone with an Administrator password to enter it.</p>

        <template x-if="quickProductApprovalOpen"><input
            x-ref="quickProductApprovalInput"
            type="password"
            inputmode="numeric"
            autocomplete="new-password"
            autofocus
            data-scan-ignore
            data-pad="numeric"
            maxlength="{{ \App\Services\ApprovalPasswords::MAX_LENGTH }}"
            x-model="quickProductApprovalCode"
            x-on:click="padField($event, 'quickProductApprovalCode', { title: 'Administrator password', decimals: 0 })"
            x-on:keydown.enter.prevent="submitQuickProductApproval()"
            :disabled="quickProductApprovalBusy"
            placeholder="Administrator password"
            aria-label="Administrator approval password"
            class="fi-input mt-4 h-14 w-full rounded-lg border-gray-300 text-center font-mono text-2xl font-bold tracking-widest tabular-nums dark:bg-gray-800"
        ></template>

        <p x-show="quickProductApprovalError" x-text="quickProductApprovalError" role="alert" class="mt-2 text-sm text-red-600 dark:text-red-400"></p>

        <div class="mt-5 flex justify-end gap-2">
            <x-filament::button size="xl" color="gray" x-on:click="closeQuickProductApproval()">Cancel</x-filament::button>
            <x-filament::button size="xl" data-kb-primary x-on:click="submitQuickProductApproval()" x-bind:disabled="quickProductApprovalBusy">
                <span x-text="quickProductApprovalBusy ? 'Checking…' : 'Approve'"></span>
            </x-filament::button>
        </div>
    </div>
</div>
