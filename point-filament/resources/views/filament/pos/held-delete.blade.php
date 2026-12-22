{{--
    "Deleting this held sale needs an Administrator approval password."
    Opened by discard() (filament.pos.held-delete-methods) from the held
    sales list, in both layouts, where the business uses approval passwords.
--}}
<div
    x-show="heldDeleteOpen"
    x-cloak
    data-kb-dialog
    x-on:click.stop
    class="fixed inset-0 z-[97] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm"
    role="dialog"
    aria-modal="true"
    aria-label="Administrator approval required to delete a held sale"
>
    <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900">
        <div class="flex items-start justify-between gap-3">
            <div class="flex items-center gap-2">
                <x-filament::icon icon="heroicon-m-key" class="h-5 w-5 text-red-600 dark:text-red-400" />
                <h3 class="text-lg font-semibold">Delete this held sale?</h3>
            </div>
            <button type="button" x-on:click="closeHeldDelete()" class="-me-2 -mt-1 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Cancel">
                <x-filament::icon icon="heroicon-m-x-mark" class="h-6 w-6" />
            </button>
        </div>

        <div class="mt-3 flex items-baseline justify-between gap-3 rounded-lg bg-red-50 px-3 py-2 text-red-900 dark:bg-red-500/10 dark:text-red-100">
            <span class="truncate font-mono text-sm font-semibold" x-text="heldDeleteSale?.reference"></span>
            <span class="shrink-0 font-semibold tabular-nums" x-text="heldDeleteSale ? money(heldDeleteSale.total) : ''"></span>
        </div>
        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">It is thrown away for good and cannot be brought back. Deleting a held sale needs an Administrator approval password: ask someone with one to enter it.</p>

        <template x-if="heldDeleteOpen"><input
            x-ref="heldDeleteInput"
            type="password"
            inputmode="numeric"
            autocomplete="new-password"
            autofocus
            data-scan-ignore
            data-pad="numeric"
            maxlength="{{ \App\Services\ApprovalPasswords::MAX_LENGTH }}"
            x-model="heldDeleteCode"
            x-on:click="padField($event, 'heldDeleteCode', { title: 'Administrator password', decimals: 0 })"
            x-on:keydown.enter.prevent="submitHeldDelete()"
            :disabled="heldDeleteBusy"
            placeholder="Administrator password"
            aria-label="Administrator approval password"
            class="fi-input mt-4 h-14 w-full rounded-lg border-gray-300 text-center font-mono text-2xl font-bold tracking-widest tabular-nums dark:bg-gray-800"
        ></template>

        <p x-show="heldDeleteError" x-text="heldDeleteError" role="alert" class="mt-2 text-sm text-red-600 dark:text-red-400"></p>

        <div class="mt-5 flex justify-end gap-2">
            <x-filament::button size="xl" color="gray" x-on:click="closeHeldDelete()">Keep it</x-filament::button>
            <x-filament::button size="xl" color="danger" data-kb-primary x-on:click="submitHeldDelete()" x-bind:disabled="heldDeleteBusy">
                <span x-text="heldDeleteBusy ? 'Checking…' : 'Delete held sale'"></span>
            </x-filament::button>
        </div>
    </div>
</div>
