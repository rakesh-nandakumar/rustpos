{{--
    Reprint a bill (F3), in both till layouts. This shift's bills, newest
    first, or — once a number is typed or a receipt scanned — the branch's
    till bills whose number contains it. ↑ ↓ choose, Enter prints the 80 mm
    receipt, Shift+Enter the A4 invoice, Esc closes. Driven by openReprint(),
    loadReprintBills(), reprintKeys() and reprintBill() in the POS page;
    Pos::recentBills() lists the bills.

    Tagged data-kb-dialog so keyboard billing hands it the keyboard like any
    other shared dialog. Not data-scan-ignore: a scanned receipt goes through
    the page's scan listener to reprintScan(), not typed into the box.
--}}
<div
    x-show="reprintOpen"
    x-cloak
    data-kb-dialog
    class="fixed inset-0 z-[80] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm"
>
    <div
        x-on:click.outside="closeReprint()"
        class="flex max-h-[85vh] w-full max-w-xl flex-col overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900"
        role="dialog"
        aria-modal="true"
        aria-labelledby="pos-reprint-title"
    >
        <div class="flex items-center justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-white/10">
            <div class="flex min-w-0 items-center gap-3">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                    <x-filament::icon icon="heroicon-o-printer" class="h-5 w-5" />
                </span>
                <h3 id="pos-reprint-title" class="text-base font-semibold">Reprint a bill <kbd class="ms-1 font-sans text-xs font-normal text-gray-400">F3</kbd></h3>
            </div>
            <button type="button" x-on:click="closeReprint()" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200" aria-label="Close">
                <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
            </button>
        </div>

        <div class="flex min-h-0 flex-1 flex-col gap-2 p-4">
            <input
                x-ref="reprintSearch"
                type="search"
                autofocus
                autocomplete="off"
                x-model="reprintSearch"
                x-on:input.debounce.250ms="loadReprintBills()"
                x-on:keydown="reprintKeys($event)"
                placeholder="Bill number, or scan the receipt"
                aria-label="Find a bill by its number"
                aria-controls="pos-reprint-bills"
                class="w-full rounded-lg border border-gray-300 bg-transparent px-3 py-2 text-sm dark:border-white/20"
            >
            <p class="text-xs text-gray-500 dark:text-gray-400"
                x-text="String(reprintSearch ?? '').trim() ? 'Bills of this branch whose number contains it, from any shift.' : 'This shift\'s bills, newest first.'"></p>
            <p x-show="reprintError" x-text="reprintError" role="alert" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300"></p>

            <ul id="pos-reprint-bills" role="listbox" aria-label="Bills" class="min-h-0 flex-1 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200 dark:divide-white/5 dark:border-white/10"
                x-show="reprintBills.length">
                <template x-for="(bill, index) in reprintBills" :key="bill.id">
                    <li role="option" :aria-selected="index === reprintIndex" :data-reprint-index="index">
                        <button
                            type="button"
                            x-on:mousedown.prevent
                            x-on:click="reprintIndex = index; reprintBill(bill)"
                            :disabled="reprintPrinting"
                            class="flex w-full items-center gap-3 px-3 py-2.5 text-left text-sm hover:bg-gray-50 disabled:opacity-60 dark:hover:bg-white/5"
                            :class="index === reprintIndex ? 'bg-primary-50 ring-1 ring-inset ring-primary-500 dark:bg-primary-500/10' : ''"
                        >
                            <span class="min-w-0 flex-1">
                                <span class="block font-mono font-semibold" x-text="bill.invoice_number"></span>
                                <span class="block truncate text-xs text-gray-500 dark:text-gray-400" x-text="reprintDetail(bill)"></span>
                            </span>
                            <span x-show="! bill.can_print" class="shrink-0 text-xs text-gray-400">No print permission</span>
                            <span class="shrink-0 font-semibold tabular-nums" x-text="money(bill.total)"></span>
                        </button>
                    </li>
                </template>
            </ul>

            <p x-show="reprintLoading" class="text-sm text-gray-500 dark:text-gray-400">Loading…</p>
            <p x-show="! reprintLoading && ! reprintError && ! reprintBills.length" class="text-sm text-gray-500 dark:text-gray-400"
                x-text="String(reprintSearch ?? '').trim() ? 'No bill has that number.' : 'No bills on this shift yet.'"></p>
        </div>

        <div class="flex flex-wrap gap-x-4 gap-y-1 border-t border-gray-200 px-5 py-3 text-xs text-gray-500 dark:border-white/10 dark:text-gray-400">
            <span><kbd class="font-sans font-semibold">↑ ↓</kbd> Choose</span>
            <span><kbd class="font-sans font-semibold">Enter</kbd> Print the receipt</span>
            <span><kbd class="font-sans font-semibold">Shift+Enter</kbd> Print the A4 invoice</span>
            <span><kbd class="font-sans font-semibold">Esc</kbd> Close</span>
        </div>
    </div>
</div>
