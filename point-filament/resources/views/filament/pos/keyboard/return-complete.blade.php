{{-- The return just taken, shown the way a finished sale is: the money to hand
     back, big, and the return slip one key away. Not a dialog — it stays until
     the next item is scanned (or Esc), with nothing to click to "close".
     kbShowReturnDone() puts it up. --}}
<template x-if="kbReturnDone">
    <div class="shrink-0 p-3 pb-0">
        <div class="overflow-hidden rounded-xl border-2 border-green-600 bg-green-50 dark:border-green-500/60 dark:bg-green-500/10" role="status">
            <div class="flex items-center gap-2 bg-green-700 px-3 py-2 text-white">
                <x-filament::icon icon="heroicon-m-arrow-uturn-left" class="h-5 w-5 shrink-0" />
                <span class="font-semibold">Return complete</span>
                <span class="ms-auto truncate font-mono text-xs opacity-90" x-text="kbReturnDone?.return_number"></span>
            </div>
            <div class="space-y-1 p-3 text-sm">
                <div class="mb-2 rounded-lg bg-white p-2 text-center dark:bg-gray-900">
                    <div class="text-[11px] font-black tracking-widest text-green-700 uppercase dark:text-green-400">Refund</div>
                    <div class="text-4xl leading-tight font-black tabular-nums text-green-700 dark:text-green-400" x-text="money(kbReturnDone?.refund_amount)"></div>
                </div>
                <div class="flex justify-between gap-2">
                    <span class="text-gray-600 dark:text-gray-300">Refunded with</span>
                    <span class="truncate font-semibold" x-text="kbReturnDone?.refund_method"></span>
                </div>
                <div x-show="kbReturnDone?.credit_note" class="flex justify-between gap-2">
                    <span class="text-gray-600 dark:text-gray-300">Credit note</span>
                    <span class="truncate font-mono font-semibold" x-text="kbReturnDone?.credit_note"></span>
                </div>
                <div x-show="kbReturnDone?.print_url" class="flex gap-2 pt-1">
                    <button
                        type="button"
                        x-on:mousedown.prevent
                        x-on:click="retPrint('thermal80')"
                        class="flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-white py-2 text-sm font-semibold text-green-800 ring-1 ring-green-600 hover:bg-green-100 dark:bg-gray-900 dark:text-green-300"
                    >
                        <x-filament::icon icon="heroicon-m-printer" class="h-4 w-4" />
                        Receipt
                        <kbd class="font-sans text-[10px] opacity-60">Shift</kbd>
                    </button>
                    <button
                        type="button"
                        x-on:mousedown.prevent
                        x-on:click="retPrint('a4')"
                        class="flex shrink-0 items-center gap-1.5 rounded-lg bg-white px-3 py-2 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-100 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/15"
                    >
                        A4
                        <kbd class="font-sans text-[10px] opacity-60">Alt+Shift</kbd>
                    </button>
                </div>
                <p class="pt-1 text-center text-xs text-gray-500 dark:text-gray-400">Scan the next item to carry on billing.</p>
            </div>
        </div>
    </div>
</template>
