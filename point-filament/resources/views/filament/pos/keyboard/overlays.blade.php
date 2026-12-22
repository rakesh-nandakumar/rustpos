{{--
    Keyboard billing mode — its own small dialogs: key list (Shift+F1),
    customer (Alt+C), held bills (F5), bill discount (F9) and serial numbers.
    Reprinting a bill (F3) is shared with the touch layout
    (filament.pos.reprint-dialog). Each opens
    with the keyboard already in it and is driven by the key handlers in
    filament.pos.keyboard.script; the mouse works in them too. Escape always
    closes, and the bill (or the amount box, mid-payment) takes the
    keyboard back.
--}}
<div>
    {{-- ── Keys (Shift+F1) ─────────────────────────────────────────────── --}}
    <div x-show="kbHelpOpen" x-cloak class="fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm">
        <div
            data-kb-panel="help"
            tabindex="-1"
            x-on:click.outside="kbHelpOpen = false"
            class="max-h-[90vh] w-full max-w-3xl overflow-y-auto rounded-xl bg-white p-5 shadow-xl outline-none dark:bg-gray-900"
            role="dialog"
            aria-modal="true"
            aria-label="Keyboard shortcuts"
        >
            <div class="mb-4 flex items-center justify-between">
                <h3 class="text-lg font-semibold">Keyboard billing</h3>
                <button type="button" x-on:click="kbHelpOpen = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200" aria-label="Close">
                    <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                </button>
            </div>

            @php
                $kbHelp = [
                    'Adding items' => [
                        ['Scan', 'Adds the item — scanning it again adds one more'],
                        ['After adding', "The cursor goes to the item's quantity (its lot first, when there is one to choose) — Enter → discount → Enter → next item"],
                        ['Code + Enter', 'Adds by barcode, SKU or PLU code (either Enter)'],
                        ['Name + Enter', 'Adds the best match (↑ ↓ to pick another)'],
                        ['▸ then 3', 'In the entry row: 3 of the next item'],
                        ['3 then scan', 'Adds 3 of the scanned item'],
                        ['3*', 'In the search bar: the last item becomes 3'],
                        ['Insert / Ctrl+I', 'Unlisted item'],
                        ['*1 + Enter', 'Unlisted item from its code (Master Data → Unlisted Item Codes), straight onto the bill: type its name → qty → price → discount in the row'],
                        ['Ctrl+Enter', 'On an unlisted item\'s name: its unit and categories'],
                    ],
                    'Changing the bill — like a spreadsheet' => [
                        ['↑ ↓ ◂ ▸', "Move cell to cell (↑ from the entry row: last item's Qty)"],
                        ['Type', 'Qty, Discount and Total change as you type — no Enter first'],
                        ['Enter', 'Saves and moves on: quantity → discount → the next item'],
                        ['Enter', 'On the entry row, nothing typed: into the item just added'],
                        ['Arrow / Tab', 'Saves the cell and moves on — the arrows are the way back'],
                        ['Enter Enter', 'Change a unit price (protected)'],
                        ['Enter', 'On Item: serials, unlisted details'],
                        ['Esc', 'Undo what you typed in the cell'],
                        ['+ / −', 'Quantity up / down one step'],
                        ['Delete', 'Remove the line · Ctrl+Z undoes it'],
                    ],
                    'The bill' => [
                        ['F1', 'Employees on the sale: type a code or name, ↑ ↓, Enter selects'],
                        ['F4', 'Hold the bill (an exchange is held with it)'],
                        ['F5', 'Held bills — Enter resumes, Delete twice discards'],
                        ['F6 / Ctrl+Delete', 'Clear the bill · Ctrl+Z brings it back'],
                        ['Alt+C', 'Customer'],
                        ['F9', 'Discount on the whole bill (5% or 250)'],
                        ['Alt+G', 'Sell a gift voucher: scan its number, then check the details filled in from when it was created — Enter walks them and adds it. Enter on its line changes them. On a bill of its own; issued when paid'],
                        ['Alt+R', 'Return: exchange (the default) or refund — Enter walks the form, ◂ ▸ changes the refund'],
                    ],
                    'Bills already paid' => [
                        ['F2', 'The last bill — back on the screen to print, correct its payment or take back. Not a held bill (F5)'],
                        ['F3', 'Reprint a bill — this shift\'s, or find one by its number or by scanning its receipt'],
                        ['Enter / Shift+Enter', 'In the reprint list: the receipt / the A4 invoice'],
                    ],
                    'Payment' => [
                        ['Space / F8', 'Pay'],
                        ['Num Enter ×2', 'Pay, from the empty search bar'],
                        ['Amount + Space', 'Takes that amount; covering the bill completes the sale. Payment opens on cash. The grey balance is only shown — type the amount received'],
                        ['Card / transfer', 'Reference (required) → Enter → card last 4 (optional) → Enter → amount, already filled in → Enter'],
                        ['◂ ▸', 'Payment method (in a reference or card no. box: only while it is blank)'],
                        ['Backspace', 'On a blank amount: remove the last tender'],
                        ['Ctrl+Enter', "Complete and leave the rest on the customer's account"],
                        ['Alt+T', 'Switch between TA and normal invoice'],
                        ['Alt+V', 'Voucher: type or scan its code, Enter applies it (from the bill too)'],
                        ['Alt+Shift+V', 'Issue a new voucher (Administrator approval) and apply it'],
                        ['Esc', 'Back to the bill'],
                    ],
                    'Choosing a lot' => [
                        ['Lot cell', 'Opens on arrival, when there is more than one lot to choose from'],
                        ['Enter', 'On a settled lot: opens the picker anyway, to change it'],
                        ['1–9', 'That lot'],
                        ['Enter / Space', 'The highlighted lot — then on to the quantity'],
                        ['Scan', 'Takes the highlighted lot and adds the next item'],
                        ['◂ / Esc', 'Leave the lot as it is'],
                    ],
                    'The sale just completed' => [
                        ['Enter / Esc', '"Print the invoice?" — Enter prints, Esc closes without printing'],
                        ['Shift', 'Print its receipt (80 mm) again — tap it on its own'],
                        ['Alt+Shift', 'Print its A4 invoice'],
                        ['Alt+T', 'Switch between TA and normal invoice'],
                        ['F10', 'Edit what it was paid with — the sale itself stands'],
                        ...($employeeCommissionEnabled ? [['Alt+E', 'Edit the employee who made it: type a code or name, Enter selects or removes, Enter again saves']] : []),
                        ['Tab', 'Edit the sale: it is voided and comes back into the bill to re-ring'],
                        ['F7', 'The A4 invoice, for hands that prefer a function key'],
                    ],
                    'Anywhere' => [
                        ['F1', 'Employees (starts billing where employees are not chosen)'],
                        ['Shift+F1', 'This list'],
                        ['Ctrl+Alt+K', 'Switch to the touchscreen layout'],
                    ],
                ];
            @endphp

            <div class="grid gap-x-8 gap-y-4 sm:grid-cols-2">
                @foreach ($kbHelp as $group => $rows)
                    <section>
                        <h4 class="mb-1.5 text-[11px] font-semibold tracking-wide text-gray-500 uppercase dark:text-gray-400">{{ $group }}</h4>
                        <dl class="space-y-1 text-sm">
                            @foreach ($rows as [$keys, $what])
                                <div class="flex gap-3">
                                    <dt class="w-32 shrink-0">
                                        <kbd class="rounded border border-gray-300 bg-gray-50 px-1.5 py-0.5 font-sans text-xs font-semibold text-gray-700 dark:border-white/15 dark:bg-gray-800 dark:text-gray-200">{{ $keys }}</kbd>
                                    </dt>
                                    <dd class="text-gray-600 dark:text-gray-300">{{ $what }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    </section>
                @endforeach
            </div>

            <p class="mt-4 text-xs text-gray-500 dark:text-gray-400">
                A scan always goes on as a new item, wherever the cursor is. In the entry row, keys act on the bill only while it is empty — with something typed in it, they type.
            </p>
        </div>
    </div>

    {{-- ── After a sale: print the invoice? ───────────────────────────────
         Up the moment the sale completes (kbAfterSale()), Print Invoice
         focused: Enter (either one) prints once, Esc closes without
         printing. The sale is complete either way. A scan or typing the next
         code answers "no" and starts the next bill. --}}
    <div x-show="kbPrintPromptOpen" x-cloak class="fixed inset-0 z-[65] flex items-start justify-center bg-gray-900/50 p-4 pt-[18vh] backdrop-blur-sm">
        <div
            class="w-full max-w-sm overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900"
            role="alertdialog"
            aria-modal="true"
            aria-labelledby="pos-kb-print-prompt-title"
            aria-describedby="pos-kb-print-prompt-question"
        >
            <div class="flex items-center gap-3 bg-green-700 px-4 py-3 text-white">
                <x-filament::icon icon="heroicon-m-check-circle" class="h-6 w-6 shrink-0" />
                <div class="min-w-0">
                    <h3 id="pos-kb-print-prompt-title" class="font-semibold">Sale Completed Successfully</h3>
                    <p class="truncate font-mono text-xs opacity-90" x-text="kbSaleReference()"></p>
                </div>
            </div>
            <div class="space-y-2 px-4 py-3 text-sm">
                <template x-if="kbLastSale && kbLastSale.change > 0">
                    <div class="flex items-baseline justify-between rounded-lg bg-green-50 px-3 py-2 dark:bg-green-500/10">
                        <span class="text-xs font-black tracking-wide text-green-700 uppercase dark:text-green-400">Change to return</span>
                        <span class="text-2xl font-black tabular-nums text-green-700 dark:text-green-400" x-text="money(kbLastSale.change)"></span>
                    </div>
                </template>
                <p id="pos-kb-print-prompt-question" class="text-base font-medium text-gray-800 dark:text-gray-100">Would you like to print the invoice?</p>
                <p class="text-xs text-gray-500 dark:text-gray-400">Missed it? <kbd class="font-sans font-semibold">Shift</kbd> prints this bill any time later, until the next sale.</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-gray-200 px-4 py-3 dark:border-white/10">
                <button
                    type="button"
                    x-on:mousedown.prevent
                    x-on:click="kbClosePrintPrompt()"
                    data-kb="print-close"
                    class="rounded-lg border border-gray-300 px-4 py-2 focus:outline-none focus:ring-4 focus:ring-amber-500/60 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-white/15 dark:text-gray-300 dark:hover:bg-white/5"
                >
                    Close <kbd class="ms-1 font-sans text-[10px] opacity-60">Esc</kbd>
                </button>
                <button
                    type="button"
                    data-kb="print-prompt"
                    x-on:click="kbPrintPromptPrint()"
                    :disabled="kbPrintPromptBusy"
                    class="flex items-center gap-1.5 rounded-lg bg-green-700 px-4 py-2 text-sm font-semibold text-white hover:bg-green-800 focus:outline-none focus:ring-4 focus:ring-green-600/40 disabled:opacity-50"
                >
                    <x-filament::icon icon="heroicon-m-printer" class="h-4 w-4" />
                    Print Invoice <kbd class="ms-1 font-sans text-[10px] opacity-70">Enter</kbd>
                </button>
            </div>
        </div>
    </div>

    {{-- ── Customer (Alt+C) ────────────────────────────────────────────── --}}
    <div x-show="kbCustomerOpen" x-cloak class="fixed inset-0 z-[60] flex items-start justify-center bg-gray-900/60 p-4 pt-[12vh] backdrop-blur-sm">
        <div
            x-on:click.outside="kbCustomerOpen = false"
            class="flex max-h-[70vh] w-full max-w-md flex-col overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900"
            role="dialog"
            aria-modal="true"
            aria-label="Customer"
        >
            <div class="border-b border-gray-200 p-3 dark:border-white/10">
                <div class="relative">
                    <x-filament::icon icon="heroicon-m-magnifying-glass" class="pointer-events-none absolute inset-y-0 start-3 my-auto h-4 w-4 text-gray-400" />
                    {{-- data-scan-ignore: a loyalty card or phone barcode scanned
                         here is a search, which is exactly what it should be. --}}
                    <input
                        data-kb="customer"
                        data-scan-ignore
                        type="text"
                        autocomplete="off"
                        x-model="kbCustomerQuery"
                        x-on:input="kbOnCustomerInput()"
                        placeholder="Customer name or phone…"
                        aria-label="Search customers"
                        class="fi-input h-11 w-full rounded-lg border-gray-300 ps-9 text-base dark:bg-gray-800"
                    >
                </div>
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto py-1" role="listbox">
                <template x-for="(option, i) in kbCustomerOptions" :key="option.id">
                    <button
                        type="button"
                        role="option"
                        :aria-selected="(i === kbCustomerIndex).toString()"
                        :data-kb-customer-active="i === kbCustomerIndex ? '' : null"
                        x-on:mousedown.prevent
                        x-on:click="kbPickCustomer(option)"
                        x-on:mouseenter="kbCustomerIndex = i"
                        class="flex w-full items-center gap-3 px-4 py-2 text-start text-sm"
                        :class="i === kbCustomerIndex ? 'bg-primary-50 dark:bg-primary-500/10' : ''"
                    >
                        <template x-if="option.type === 'walkin'">
                            <span class="flex flex-1 items-center gap-2 text-gray-600 dark:text-gray-300">
                                <x-filament::icon icon="heroicon-m-user" class="h-4 w-4 text-gray-400" />
                                Walk-in customer
                            </span>
                        </template>
                        <template x-if="option.type === 'customer'">
                            <span class="flex min-w-0 flex-1 items-center justify-between gap-3">
                                <span class="truncate font-medium text-gray-900 dark:text-gray-100" x-text="option.customer.business_name"></span>
                                <span class="shrink-0 font-mono text-xs text-gray-500 dark:text-gray-400" x-text="option.customer.phone ?? ''"></span>
                            </span>
                        </template>
                        <template x-if="option.type === 'new'">
                            <span class="flex flex-1 items-center gap-2 font-semibold text-primary-600 dark:text-primary-400">
                                <x-filament::icon icon="heroicon-m-user-plus" class="h-4 w-4" />
                                New customer…
                            </span>
                        </template>
                        <x-filament::icon
                            icon="heroicon-m-check"
                            class="h-4 w-4 shrink-0 text-primary-600"
                            x-show="(option.type === 'walkin' && ! customerId) || (option.type === 'customer' && String(option.customer.id) === String(customerId))"
                        />
                    </button>
                </template>
                <template x-if="kbCustomerQuery.trim() && kbCustomerMatchCount === 0">
                    <p class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400">No customer matches — Enter creates a new one.</p>
                </template>
            </div>
            <div class="flex gap-3 border-t border-gray-200 bg-gray-50 px-4 py-1.5 text-[11px] text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                <span><kbd class="font-sans font-semibold">↑ ↓</kbd> choose</span>
                <span><kbd class="font-sans font-semibold">Enter</kbd> select</span>
                <span><kbd class="font-sans font-semibold">Esc</kbd> close</span>
            </div>
        </div>
    </div>

    {{-- ── Held bills (F5) ─────────────────────────────────────────────── --}}
    <div x-show="kbHeldOpen" x-cloak class="fixed inset-0 z-[60] flex items-start justify-center bg-gray-900/60 p-4 pt-[10vh] backdrop-blur-sm">
        <div
            data-kb-panel="held"
            tabindex="-1"
            x-on:click.outside="kbHeldOpen = false"
            class="flex max-h-[75vh] w-full max-w-lg flex-col overflow-hidden rounded-xl bg-white shadow-xl outline-none dark:bg-gray-900"
            role="dialog"
            aria-modal="true"
            aria-label="Held bills"
        >
            <div class="flex items-center justify-between border-b border-gray-200 px-4 py-3 dark:border-white/10">
                <h3 class="text-base font-semibold">Held bills</h3>
                <span class="text-xs text-gray-500 dark:text-gray-400" x-show="cart.length > 0">The bill on screen will be held when you resume another.</span>
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto p-2">
                <template x-if="heldSales.length === 0">
                    <p class="py-10 text-center text-sm text-gray-500 dark:text-gray-400">No held bills.</p>
                </template>
                <template x-for="(sale, i) in heldSales" :key="sale.id">
                    <button
                        type="button"
                        :data-kb-held-active="i === kbHeldIndex ? '' : null"
                        x-on:mousedown.prevent
                        x-on:click="kbHeldIndex = i; kbResumeHeld(sale)"
                        x-on:mouseenter="kbHeldIndex = i"
                        class="mb-1 w-full rounded-lg border p-3 text-start transition-colors"
                        :class="kbHeldArmed === sale.id
                            ? 'border-red-500 bg-red-50 dark:bg-red-500/10'
                            : (i === kbHeldIndex ? 'border-primary-500 bg-primary-50 dark:bg-primary-500/10' : 'border-gray-200 dark:border-white/10')"
                    >
                        <span class="flex items-center justify-between gap-2">
                            <span class="flex items-center gap-2">
                                <span class="font-mono text-sm font-semibold" x-text="sale.reference"></span>
                                <span x-show="sale.exchange" class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold tracking-wide text-amber-800 uppercase dark:bg-amber-500/20 dark:text-amber-300">Exchange</span>
                                <span x-show="sale.quotation_number" class="rounded bg-sky-100 px-1.5 py-0.5 text-[10px] font-bold tracking-wide text-sky-800 uppercase dark:bg-sky-500/20 dark:text-sky-300" x-text="'Quotation ' + sale.quotation_number"></span>
                            </span>
                            <span class="text-sm font-semibold tabular-nums text-primary-600 dark:text-primary-400" x-text="money(sale.total)"></span>
                        </span>
                        <template x-if="sale.exchange">
                            <span class="mt-0.5 block text-xs text-amber-800 dark:text-amber-300" x-text="'Returned from ' + sale.exchange.invoice_number + ' · ' + money(sale.exchange.amount) + ' off · payable ' + money(Math.max(0, sale.total - sale.exchange.amount))"></span>
                        </template>
                        <span class="mt-0.5 flex flex-wrap gap-x-3 text-xs text-gray-500 dark:text-gray-400">
                            <span x-text="formatQty(sale.item_count) + ' item(s)'"></span>
                            <span x-show="sale.customer_name" x-text="sale.customer_name"></span>
                            <span x-text="timeAgo(sale.held_at) + (sale.cashier_name ? ' · ' + sale.cashier_name : '')"></span>
                        </span>
                        <span x-show="kbHeldArmed === sale.id" class="mt-1 block text-xs font-semibold text-red-600 dark:text-red-400" x-text="'Press Delete again to discard this bill for good' + (approvalNeeded?.pos_held_sale_delete ? ' (it asks for an Administrator password)' : '') + ' — Esc keeps it.'"></span>
                    </button>
                </template>
            </div>
            <div class="flex gap-3 border-t border-gray-200 bg-gray-50 px-4 py-1.5 text-[11px] text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                <span><kbd class="font-sans font-semibold">↑ ↓</kbd> choose</span>
                <span><kbd class="font-sans font-semibold">Enter</kbd> resume</span>
                <span><kbd class="font-sans font-semibold">Del</kbd> discard</span>
                <span><kbd class="font-sans font-semibold">Esc</kbd> close</span>
            </div>
        </div>
    </div>

    {{-- ── Bill discount (F9) ──────────────────────────────────────────── --}}
    <div x-show="kbDiscountOpen" x-cloak class="fixed inset-0 z-[60] flex items-start justify-center bg-gray-900/60 p-4 pt-[18vh] backdrop-blur-sm">
        <div
            x-on:click.outside="kbDiscountOpen = false"
            class="w-full max-w-sm rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900"
            role="dialog"
            aria-modal="true"
            aria-label="Bill discount"
        >
            <h3 class="text-base font-semibold">Discount on the whole bill</h3>
            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                After line discounts. Type a percentage (<span class="font-mono">5%</span>) or an amount (<span class="font-mono">250</span>); leave it blank to remove it.
            </p>
            <p x-show="invoiceLimitText" x-text="invoiceLimitText" class="mt-1 text-xs text-amber-700 dark:text-amber-400"></p>
            <input
                data-kb="discount"
                type="text"
                inputmode="decimal"
                autocomplete="off"
                x-model="kbDiscountText"
                placeholder="5% or 250"
                aria-label="Bill discount"
                class="fi-input mt-3 h-12 w-full rounded-lg border-gray-300 text-end text-2xl font-bold tabular-nums dark:bg-gray-800"
            >
            <div class="mt-2 flex justify-between text-sm">
                <span class="text-gray-500 dark:text-gray-400">Takes off</span>
                <span class="font-semibold tabular-nums text-green-700 dark:text-green-400" x-text="'-' + money(kbDiscountPreview)"></span>
            </div>
            <div class="mt-4 flex justify-end gap-2">
                <x-filament::button color="gray" x-on:click="kbDiscountOpen = false">Cancel <span class="ms-1 text-xs opacity-60">Esc</span></x-filament::button>
                <x-filament::button x-on:click="kbApplyBillDiscount()">Apply <span class="ms-1 text-xs opacity-60">Enter</span></x-filament::button>
            </div>
        </div>
    </div>

    {{-- ── Serial numbers (Enter on the Item field) ────────────────────── --}}
    <div x-show="kbSerialLineKey !== null" x-cloak class="fixed inset-0 z-[60] flex items-start justify-center bg-gray-900/60 p-4 pt-[10vh] backdrop-blur-sm">
        <div
            x-on:click.outside="kbSerialLineKey = null"
            class="flex max-h-[75vh] w-full max-w-md flex-col overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900"
            role="dialog"
            aria-modal="true"
            aria-label="Serial numbers"
        >
            <div class="border-b border-gray-200 p-3 dark:border-white/10">
                <div class="mb-2 flex items-baseline justify-between gap-2">
                    <h3 class="truncate text-base font-semibold" x-text="kbSerialLine?.name ?? 'Serial numbers'"></h3>
                    <span
                        class="shrink-0 text-sm font-semibold tabular-nums"
                        :class="kbSerialLine && kbSerialLine.serial_ids.length === kbSerialsNeeded(kbSerialLine) ? 'text-green-700 dark:text-green-400' : 'text-amber-600 dark:text-amber-400'"
                        x-text="kbSerialLine ? kbSerialLine.serial_ids.length + ' / ' + kbSerialsNeeded(kbSerialLine) + ' selected' : ''"
                    ></span>
                </div>
                {{-- data-scan-ignore: scanning a serial's own barcode here ticks it. --}}
                <input
                    data-kb="serial"
                    data-scan-ignore
                    type="text"
                    autocomplete="off"
                    x-model="kbSerialQuery"
                    x-on:input="kbSerialIndex = 0"
                    placeholder="Type or scan a serial number…"
                    aria-label="Find a serial number"
                    class="fi-input h-10 w-full rounded-lg border-gray-300 font-mono dark:bg-gray-800"
                >
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto py-1">
                <template x-if="kbSerialOptions.length === 0">
                    <p class="px-4 py-6 text-center text-sm text-gray-500 dark:text-gray-400">No available serial numbers match.</p>
                </template>
                <template x-for="(serial, i) in kbSerialOptions" :key="serial.id">
                    <button
                        type="button"
                        :data-kb-serial-active="i === kbSerialIndex ? '' : null"
                        x-on:mousedown.prevent
                        x-on:click="kbSerialIndex = i; kbToggleSerial(serial.id)"
                        class="flex w-full items-center gap-3 px-4 py-1.5 text-start text-sm"
                        :class="i === kbSerialIndex ? 'bg-primary-50 dark:bg-primary-500/10' : ''"
                    >
                        <span
                            class="flex h-4 w-4 shrink-0 items-center justify-center rounded border"
                            :class="kbSerialLine?.serial_ids.includes(serial.id) ? 'border-green-600 bg-green-600 text-white' : 'border-gray-300 dark:border-white/20'"
                        >
                            <x-filament::icon icon="heroicon-m-check" class="h-3 w-3" x-show="kbSerialLine?.serial_ids.includes(serial.id)" />
                        </span>
                        <span class="font-mono" x-text="serial.serial_number"></span>
                    </button>
                </template>
            </div>
            <div class="flex gap-3 border-t border-gray-200 bg-gray-50 px-4 py-1.5 text-[11px] text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                <span><kbd class="font-sans font-semibold">↑ ↓</kbd> choose</span>
                <span><kbd class="font-sans font-semibold">Enter</kbd> tick / untick</span>
                <span><kbd class="font-sans font-semibold">Esc</kbd> done</span>
            </div>
        </div>
    </div>
</div>
