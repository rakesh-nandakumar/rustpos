{{-- ── Returns at the till ───────────────────────────────────────────────
     One panel for both layouts, because a return is the same work whichever
     way the terminal is driven: find the sale (scan the receipt — its barcode
     is the invoice number — or type the number), say how much of each line is
     coming back, and choose how the money goes back.

     The refund choices come from the server with the sale (RefundOptions), so
     a credit note is only ever offered where it can actually exist: a named
     customer, and a tenant that keeps customer accounts. A walk-in sale can
     be named here, which is what the credit note then belongs to — and the
     name sticks to the sale, not just to the return.

     It always opens on the receipt box, waiting for a scan.

     Above everything else it can open over (the sale-complete modal is 70,
     the payment editor 80). In keyboard billing it closes once the refund is
     taken: the finished return shows in the right-hand panel, where a
     finished sale does (filament.pos.keyboard.return-complete). --}}
@php($standalone = $standalone ?? false)
<div x-show="retOpen" x-cloak data-kb-dialog x-on:keydown="retDialogKeys($event)" @class(['fixed inset-0 z-[90] flex items-start justify-center overflow-y-auto bg-gray-900/60 p-4 backdrop-blur-sm' => ! $standalone])>
    <div @if (! $standalone) x-on:click.outside="closeReturn()" @endif @class(['w-full rounded-xl bg-white shadow-xl dark:bg-gray-900', 'my-auto max-w-2xl' => ! $standalone])>
        <div class="flex items-start justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-white/10">
            <div class="min-w-0">
                <h3 class="flex items-center gap-2 text-base font-semibold">
                    <x-filament::icon icon="heroicon-m-arrow-uturn-left" class="h-5 w-5 text-amber-600" />
                    Return
                </h3>
                <p class="truncate text-xs text-gray-500 dark:text-gray-400">
                    <span x-show="! retSale && ! retDone">Scan the receipt or type the invoice number.</span>
                    <span x-show="retSale && ! retDone" x-text="(retSale?.invoice_number || retSale?.reference) + ' · ' + (retSale?.customer ?? 'Walk-in')"></span>
                    <span x-show="retDone">Done.</span>
                </p>
            </div>
            <button type="button" x-on:click="closeReturn()" class="shrink-0 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200" aria-label="Close">
                <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
            </button>
        </div>

        <div class="space-y-4 px-5 py-4">
            {{-- ── Finding the sale ───────────────────────────────────── --}}
            <template x-if="! retSale && ! retDone">
                <div class="space-y-3">
                    <div class="flex flex-wrap gap-2" role="group" aria-label="Find return invoice by">
                        <template x-for="mode in [{id: 'invoice', label: 'Invoice number', key: '1'}, {id: 'product', label: 'Product and date', key: '2'}, {id: 'customer', label: 'Customer', key: '3'}]" :key="mode.id">
                            <button type="button" x-on:click="retSwitchBasis(mode.id)" :aria-pressed="retBasis === mode.id"
                                :class="retBasis === mode.id ? 'bg-primary-600 text-white' : 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-200'"
                                class="rounded-lg px-3 py-2 text-sm font-semibold">
                                <span x-text="mode.label"></span>
                                <kbd x-show="keyboardMode" class="ms-1 text-xs opacity-70" x-text="'Alt+' + mode.key"></kbd>
                            </button>
                        </template>
                    </div>
                    <div class="flex gap-2" x-show="retBasis === 'invoice'">
                        <input
                            type="text"
                            data-kb="return-code"
                            aria-label="Invoice number or till reference"
                            x-model="retCode"
                            x-on:keydown.enter.prevent="returnLookup()"
                            placeholder="Invoice number or till reference"
                            autocomplete="off"
                            class="fi-input min-w-0 flex-1 rounded-lg border-gray-300 px-3 py-1.5 font-mono text-sm dark:border-white/15 dark:bg-white/5"
                        />
                        <x-filament::button x-on:click="returnLookup()" x-bind:disabled="retLoading">
                            <span x-text="retLoading ? 'Finding…' : 'Find'"></span>
                        </x-filament::button>
                    </div>
                    <p x-show="retBasis === 'invoice' && retError" role="alert" class="text-sm font-medium text-red-600 dark:text-red-400" x-text="retError"></p>
                    <div x-show="retBasis !== 'invoice'" class="space-y-3">
                        <label class="block text-sm font-medium">
                            <span x-text="retBasis === 'product' ? 'Scan product QR / barcode or search by name' : 'Customer name, phone or number'"></span>
                            <input type="search" data-kb="return-search" data-scan-ignore x-model="retLookupQuery"
                                x-on:input="retLookupInput()" x-on:input.debounce.150ms="retLookupChanged()" x-on:keydown="retLookupKeys($event)"
                                autocomplete="off" :aria-expanded="retLookupMatches.length > 0"
                                class="fi-input mt-1 w-full rounded-lg border-gray-300 px-3 py-2 text-sm dark:border-white/15 dark:bg-white/5" />
                        </label>
                        <p x-show="retBasis === 'customer'" class="text-xs text-gray-500 dark:text-gray-400">
                            Customers appear here when an invoice is linked to them at this branch. Walk-in sales can be found by invoice number or product.
                        </p>
                        <p x-show="retBasis === 'customer' && retCustomerSearchLoading" role="status" class="text-sm text-gray-500">
                            Searching customers…
                        </p>
                        <p x-show="retBasis === 'customer' && retCustomerSearchDone && retRemoteCustomers?.length === 0" role="status" class="text-sm text-gray-500">
                            No matching customer with an invoice was found at this branch. Check the phone number or search by invoice number.
                        </p>
                        <p x-show="retBasis === 'customer' && retError" role="alert" class="text-sm font-medium text-red-600 dark:text-red-400" x-text="retError"></p>
                        <div x-show="retLookupMatches.length" class="max-h-44 overflow-y-auto rounded-lg border border-gray-200 dark:border-white/10">
                            <template x-for="(match, index) in retLookupMatches" :key="match.id">
                                <button type="button" x-on:click="retPickLookup(match)"
                                    :class="index === retMatchIndex ? 'bg-primary-50 dark:bg-primary-500/20' : ''"
                                    class="flex w-full justify-between gap-2 px-3 py-2 text-start text-sm hover:bg-gray-50 dark:hover:bg-white/5">
                                    <span x-text="match.business_name ?? match.name"></span>
                                    <span class="text-xs text-gray-500" x-text="match.phone ?? match.sku"></span>
                                </button>
                            </template>
                        </div>
                        <div x-show="retBasis === 'product'" class="grid grid-cols-2 gap-3">
                            <label class="text-sm">Invoice date and time from
                                <input type="datetime-local" x-model="retFrom" x-on:change="retSearchInvoices(false)" class="fi-input mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/15 dark:bg-white/5" />
                            </label>
                            <label class="text-sm">Invoice date and time to
                                <input type="datetime-local" x-model="retUntil" :min="retFrom || null" x-on:change="retSearchInvoices(false)" class="fi-input mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/15 dark:bg-white/5" />
                                <span class="text-xs text-gray-500">Includes the selected minute.</span>
                            </label>
                        </div>
                        <p x-show="retLoading" role="status" class="text-sm text-gray-500">Finding invoices…</p>
                        <p x-show="retSearchDone && ! retInvoices.length" role="status" class="text-sm text-gray-500">No returnable invoices match these filters.</p>
                        <div x-show="retInvoices.length" class="space-y-2">
                            <label class="block text-sm font-medium" for="return-invoices">Select invoice</label>
                            <select id="return-invoices" data-kb="return-invoices" x-model="retInvoiceId" size="5"
                                x-on:keydown.enter.prevent="retChooseInvoice()"
                                class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-white/15 dark:bg-gray-900">
                                <template x-for="invoice in retInvoices" :key="invoice.id">
                                    <option :value="String(invoice.id)" x-text="invoice.label"></option>
                                </template>
                            </select>
                            <x-filament::button x-on:click="retChooseInvoice()" x-bind:disabled="retLoading || ! retInvoiceId">Open invoice</x-filament::button>
                        </div>
                    </div>
                </div>
            </template>

            {{-- ── The sale, line by line ─────────────────────────────── --}}
            <template x-if="retSale && ! retDone">
                <div class="space-y-4">
                    <div class="grid grid-cols-4 gap-2 rounded-lg bg-gray-50 px-3 py-2 text-sm dark:bg-white/5">
                        <div>
                            <div class="text-[11px] tracking-wide text-gray-500 uppercase dark:text-gray-400">Paid</div>
                            <div class="font-semibold tabular-nums" x-text="money(retSale?.paid_amount)"></div>
                        </div>
                        <div>
                            <div class="text-[11px] tracking-wide text-gray-500 uppercase dark:text-gray-400">Refunded already</div>
                            <div class="font-semibold tabular-nums" x-text="money(retSale?.already_refunded)"></div>
                        </div>
                        <div>
                            <div class="text-[11px] tracking-wide text-gray-500 uppercase dark:text-gray-400">Can refund</div>
                            <div class="font-semibold tabular-nums text-green-700 dark:text-green-400" x-text="money(retSale?.refundable)"></div>
                        </div>
                        <div>
                            <div class="text-[11px] tracking-wide text-gray-500 uppercase dark:text-gray-400">Previous returns</div>
                            <div class="font-semibold tabular-nums" x-text="(retSale?.previous_returns ?? []).length"></div>
                        </div>
                    </div>

                    <p class="text-xs text-amber-700 dark:text-amber-400" x-show="retSale?.already_refunded > 0.001">
                        This invoice has already had <span x-text="money(retSale?.already_refunded)"></span>
                        returned across <span x-text="(retSale?.previous_returns ?? []).length"></span>
                        return<span x-show="(retSale?.previous_returns ?? []).length !== 1">s</span>.
                    </p>

                    <div class="overflow-hidden rounded-lg ring-1 ring-gray-200 dark:ring-white/10">
                        <table class="w-full text-sm">
                            <thead class="bg-gray-50 text-[11px] tracking-wide text-gray-500 uppercase dark:bg-white/5 dark:text-gray-400">
                                <tr>
                                    <th class="px-3 py-2 text-start">Item</th>
                                    <th class="px-2 py-2 text-end">Sold</th>
                                    <th class="px-2 py-2 text-end">Back</th>
                                    <th class="w-24 px-2 py-2 text-end">Return</th>
                                    <th class="px-3 py-2 text-end">Refund</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="line in (retSale?.lines ?? [])" :key="line.invoice_item_id">
                                    <tr class="border-t border-gray-100 dark:border-white/5" :class="line.returnable <= 0 ? 'opacity-50' : ''">
                                        <td class="px-3 py-1.5">
                                            <div class="truncate font-medium" x-text="line.name"></div>
                                            {{-- What a unit was actually paid (discounts off, VAT in),
                                                 with the list price beside it when they differ. --}}
                                            <div class="truncate text-xs text-gray-500 dark:text-gray-400">
                                                <span x-text="money(line.paid_unit ?? line.unit_price) + (line.unit ? ' / ' + line.unit : '')"></span>
                                                <span x-show="line.paid_unit !== undefined && Math.abs(Number(line.paid_unit) - Number(line.unit_price)) > 0.004" class="ms-1 line-through opacity-70" x-text="money(line.unit_price)"></span>
                                            </div>
                                        </td>
                                        <td class="px-2 py-1.5 text-end tabular-nums" x-text="formatQty(line.quantity)"></td>
                                        <td class="px-2 py-1.5 text-end tabular-nums text-gray-500 dark:text-gray-400" x-text="line.returned > 0 ? formatQty(line.returned) : '—'"></td>
                                        <td class="px-2 py-1.5 text-end">
                                            <input
                                                type="text"
                                                inputmode="decimal"
                                                data-kb="return-quantity"
                                                :aria-label="'Return quantity for ' + line.name"
                                                x-on:keydown="retQuantityKeys($event)"
                                                :disabled="line.returnable <= 0"
                                                :value="retQty[line.invoice_item_id] ?? ''"
                                                x-on:input="retSetQty(line, $event.target.value)"
                                                :placeholder="line.returnable <= 0 ? '0' : formatQty(line.returnable)"
                                                :title="line.returnable <= 0 && line.returned > 0
                                                    ? 'Already returned in full — nothing left of this line to return.'
                                                    : ''"
                                                class="fi-input w-20 rounded-lg border-gray-300 px-2 py-1 text-end text-sm tabular-nums disabled:opacity-40 dark:border-white/15 dark:bg-white/5"
                                            />
                                        </td>
                                        <td class="px-3 py-1.5 text-end font-semibold tabular-nums" x-text="money(retLineTotal(line))"></td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                        <div class="flex items-center gap-3 border-t border-gray-100 bg-gray-50 px-3 py-1.5 text-xs dark:border-white/5 dark:bg-white/5">
                            <button type="button" x-on:click="retAll()" class="font-semibold text-primary-600 hover:underline dark:text-primary-400">Everything</button>
                            <button type="button" x-on:click="retClear()" class="font-semibold text-gray-500 hover:underline dark:text-gray-400">Clear</button>
                            <span class="ms-auto text-gray-500 dark:text-gray-400">Returning <span class="font-semibold tabular-nums" x-text="money(retTotal)"></span></span>
                        </div>

                        <p class="text-xs text-amber-700 dark:text-amber-400" x-show="retNoReturnable">
                            Nothing left of this sale to return — previous returns have already taken everything back.
                        </p>
                    </div>

                    {{-- Previous returns on this invoice, so the counter can see
                         exactly what has already gone back against it. --}}
                    <template x-if="(retSale?.previous_returns ?? []).length">
                        <div class="space-y-2">
                            <div class="text-[11px] tracking-wide text-gray-500 uppercase dark:text-gray-400">Previous returns on this invoice</div>
                            <table class="w-full text-sm border border-gray-200 dark:border-white/10">
                                <thead class="bg-gray-50 text-[11px] tracking-wide text-gray-500 uppercase dark:bg-white/5 dark:text-gray-400">
                                    <tr>
                                        <th class="px-3 py-2 text-start font-mono">Return</th>
                                        <th class="px-3 py-2 text-start">Date</th>
                                        <th class="px-3 py-2 text-start">Refunded with</th>
                                        <th class="px-2 py-2 text-end">Amount</th>
                                        <th class="px-3 py-2 text-start">Items back</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="r in (retSale?.previous_returns ?? [])" :key="r.return_number">
                                        <tr class="border-t border-gray-100 dark:border-white/5">
                                            <td class="px-3 py-1.5 font-mono text-xs" x-text="r.return_number"></td>
                                            <td class="px-3 py-1.5 text-xs text-gray-600 dark:text-gray-300" x-text="new Date(r.returned_at).toLocaleDateString()"></td>
                                            <td class="px-3 py-1.5 text-xs" x-text="r.method"></td>
                                            <td class="px-2 py-1.5 text-end tabular-nums text-xs" x-text="money(r.amount)"></td>
                                            <td class="px-3 py-1.5 text-xs text-gray-600 dark:text-gray-300" x-text="r.items.map((i) => i.quantity + '× ' + i.product).join(', ')"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </template>

                    {{-- Why it is coming back. The damage reasons keep the
                         goods out of sellable stock by themselves. --}}
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs font-semibold tracking-wide text-gray-500 uppercase dark:text-gray-400">Reason</label>
                            <select x-model="retReason" data-kb="return-reason" x-on:keydown="retFieldKeys($event)" class="return-reason-select fi-input w-full rounded-lg border-gray-300 px-3 py-1.5 text-sm text-gray-900 dark:border-white/15 dark:bg-white/5 dark:text-white">
                                <template x-for="reason in retReasons" :key="reason.code">
                                    <option :value="reason.code" x-text="reason.name"></option>
                                </template>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold tracking-wide text-gray-500 uppercase dark:text-gray-400">
                                <span x-text="retReasonNeedsNote ? 'Note (required)' : 'Note'"></span>
                            </label>
                            <input
                                type="text"
                                data-kb="return-note"
                                x-on:keydown="retFieldKeys($event)"
                                x-model="retNote"
                                maxlength="500"
                                :placeholder="retReasonNeedsNote ? 'Say what the reason is' : 'Optional'"
                                class="fi-input w-full rounded-lg border-gray-300 px-3 py-1.5 text-sm dark:border-white/15 dark:bg-white/5"
                            />
                        </div>
                    </div>

                    <label class="flex items-center gap-2 text-sm" x-show="! retReasonIsDamage">
                        <input type="checkbox" data-kb="return-addback" x-on:keydown="retFieldKeys($event)" x-model="retAddBack" x-on:change="if (! retAddBack) $nextTick(() => $root.querySelector('[data-kb=return-stock-reason]')?.focus())" class="rounded border-gray-300 text-primary-600 dark:border-white/20" checked />
                        <span>Add back to stock</span>
                        <span x-show="keyboardMode" class="text-xs text-gray-400">(Space ticks · Enter next)</span>
                    </label>
                    <label x-show="! retReasonIsDamage && ! retAddBack" class="block space-y-1 text-sm font-medium">
                        <span>Why are these goods not being added back to stock?</span>
                        <textarea data-kb="return-stock-reason" x-on:keydown="retFieldKeys($event)" x-model="retStockReason" maxlength="500" rows="2"
                            class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-white/15 dark:bg-white/5"></textarea>
                        <span class="block text-xs font-normal text-gray-500">These goods and this reason will appear in Return Box.</span>
                    </label>
                    <p x-show="retReasonIsDamage" class="text-xs font-medium text-amber-700 dark:text-amber-400">
                        This reason writes the goods off as damaged — they come back in and straight out again, never onto the shelf.
                    </p>

                    {{-- ── Who the sale belongs to ────────────────────────
                         A walk-in sale has nobody to credit. Naming them here
                         puts the name on the sale as well as the return, which
                         is what makes a credit note possible. --}}
                    <template x-if="! retSale?.has_customer && ! walkinOnly && ! retIsExchange">
                        <div class="space-y-2 rounded-lg border border-dashed border-gray-300 p-3 dark:border-white/15">
                            <div class="flex items-center gap-2">
                                <x-filament::icon icon="heroicon-m-user-plus" class="h-4 w-4 shrink-0 text-gray-400" />
                                <span class="text-sm font-medium">Rung up as a walk-in</span>
                                <button
                                    type="button"
                                    x-on:click="$dispatch('open-quick-customer')"
                                    class="ms-auto text-xs font-semibold text-primary-600 hover:underline dark:text-primary-400"
                                >
                                    New customer
                                </button>
                            </div>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                Cash is the only refund a walk-in can take. Name the customer and the sale becomes theirs — then a credit note can be issued against it.
                            </p>
                            <input
                                type="text"
                                x-model="retCustomerQuery"
                                placeholder="Search a customer by name or phone"
                                autocomplete="off"
                                class="fi-input w-full rounded-lg border-gray-300 px-3 py-1.5 text-sm dark:border-white/15 dark:bg-white/5"
                            />
                            <div x-show="retCustomerQuery.trim() !== ''" class="max-h-40 space-y-1 overflow-y-auto">
                                <template x-for="customer in retCustomerMatches" :key="customer.id">
                                    <button
                                        type="button"
                                        x-on:click="retNameCustomer(customer.id)"
                                        class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-start text-sm hover:bg-gray-100 dark:hover:bg-white/5"
                                    >
                                        <span class="min-w-0 flex-1 truncate" x-text="customer.business_name"></span>
                                        <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400" x-text="customer.phone"></span>
                                    </button>
                                </template>
                                <p x-show="retCustomerMatches.length === 0" class="px-2 py-1.5 text-xs text-gray-500 dark:text-gray-400">
                                    Nobody matches — create them instead.
                                </p>
                            </div>
                        </div>
                    </template>

                    {{-- ── How the money goes back ──────────────────────
                         Equal tiles in a grid, like the payment panel's
                         methods: however many the sale offers, they line up. --}}
                    <div>
                        <div class="mb-1 flex items-center justify-between text-[11px] text-gray-500 dark:text-gray-400">
                            <span class="font-semibold tracking-wide uppercase">Refund with</span>
                            <span x-show="keyboardMode"><kbd class="font-sans font-semibold">◂ ▸</kbd> change · <kbd class="font-sans font-semibold">Enter</kbd> confirm</span>
                        </div>
                        <div class="grid grid-cols-2 gap-1.5 sm:grid-cols-3" role="radiogroup" aria-label="Refund with" data-kb="return-method" x-on:keydown="retMethodKeys($event)">
                            <template x-for="refund in retMethods" :key="refund.code">
                                <button
                                    type="button"
                                    role="radio"
                                    :data-ret-method="refund.code"
                                    :aria-checked="(retMethod === refund.code).toString()"
                                    :tabindex="retMethod === refund.code ? 0 : -1"
                                    x-on:click="retMethod = refund.code"
                                    class="flex min-w-0 h-11 items-center justify-center gap-1.5 rounded-lg border px-2 text-sm font-semibold transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-1 dark:focus-visible:ring-offset-gray-900"
                                    :class="retMethod === refund.code
                                        ? 'border-primary-600 bg-primary-600 text-white'
                                        : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/15 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/10'"
                                >
                                    <x-filament::icon x-show="retMethod === refund.code" icon="heroicon-m-check" class="h-4 w-4 shrink-0" />
                                    <span class="truncate" x-text="refund.name"></span>
                                </button>
                            </template>
                        </div>
                        {{-- A card refund names the card machine it goes back
                             through, once the branch has any. --}}
                        <div x-show="retMethod === 'card' && cardMachines.length" class="mt-2 flex flex-wrap items-center gap-1.5">
                            <span class="text-xs text-gray-500 dark:text-gray-400">Card machine:</span>
                            <template x-for="machine in cardMachines" :key="machine.id">
                                <button
                                    type="button"
                                    x-on:click="chooseCardMachine(machine.id)"
                                    class="rounded-lg px-2.5 py-1.5 text-xs font-semibold ring-1"
                                    :class="chosenCardMachineId === machine.id
                                        ? 'bg-primary-600 text-white ring-primary-600'
                                        : 'bg-white text-gray-700 ring-gray-300 hover:bg-gray-50 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/15'"
                                    :aria-pressed="(chosenCardMachineId === machine.id).toString()"
                                    x-text="machine.name"
                                ></button>
                            </template>
                        </div>
                        <p x-show="retIsExchange" class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            The return amount comes off the bill: scan the replacement items next. The replacement has to come to more than the return amount.
                        </p>
                    </div>

                    <div class="space-y-0.5 border-t border-gray-200 pt-3 text-sm dark:border-white/10">
                        <div class="flex justify-between">
                            <span class="text-gray-600 dark:text-gray-300">Goods coming back</span>
                            <span class="font-semibold tabular-nums" x-text="money(retTotal)"></span>
                        </div>
                        <div class="flex justify-between text-base font-bold">
                            <span x-text="retIsExchange ? 'Return amount' : 'Refund'">Refund</span>
                            <span class="tabular-nums text-green-700 dark:text-green-400" x-text="money(retRefund)"></span>
                        </div>
                        <p x-show="retTotal - retRefund > 0.001" class="text-xs text-amber-700 dark:text-amber-400">
                            Only what the sale actually collected can come back —
                            <span x-text="money(retTotal - retRefund)"></span> of these goods was never paid for.
                        </p>
                    </div>

                    <p x-show="retError" class="text-sm font-medium text-red-600 dark:text-red-400" x-text="retError"></p>
                    <p x-show="! retError && retBlocker" class="text-sm text-gray-500 dark:text-gray-400" x-text="retBlocker"></p>
                </div>
            </template>

            {{-- ── Done ───────────────────────────────────────────────── --}}
            <template x-if="retDone">
                <div class="space-y-2 rounded-lg border-2 border-green-600 bg-green-50 p-4 text-center dark:border-green-500/60 dark:bg-green-500/10">
                    <div class="text-[11px] font-black tracking-widest text-green-700 uppercase dark:text-green-400">Refund</div>
                    <div class="text-4xl leading-tight font-black tabular-nums text-green-700 dark:text-green-400" x-text="money(retDone.refund_amount)"></div>
                    <div class="text-sm font-semibold" x-text="retDone.refund_method"></div>
                    <div class="font-mono text-xs text-gray-600 dark:text-gray-300" x-text="retDone.return_number"></div>
                    <div x-show="retDone.credit_note" class="text-sm font-semibold text-primary-700 dark:text-primary-400">
                        Credit note <span class="font-mono" x-text="retDone.credit_note"></span>
                    </div>
                    {{-- Printed the way every receipt is (retPrint()). --}}
                    <div x-show="retDone.print_url" class="flex gap-2 pt-1">
                        <button type="button" x-on:click="retPrint('thermal80')" class="flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-white py-2 text-sm font-semibold text-green-800 ring-1 ring-green-600 hover:bg-green-100 dark:bg-gray-900 dark:text-green-300">
                            <x-filament::icon icon="heroicon-m-printer" class="h-4 w-4" />
                            Print receipt
                        </button>
                        <button type="button" x-on:click="retPrint('a4')" class="shrink-0 rounded-lg bg-white px-3 py-2 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-100 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/15">A4</button>
                    </div>
                </div>
            </template>
        </div>

        <div class="flex items-center justify-end gap-2 border-t border-gray-200 px-5 py-4 dark:border-white/10">
            <x-filament::button color="gray" x-show="retSale && ! retDone" x-on:click="retBack()">Another sale</x-filament::button>
            <x-filament::button color="gray" data-kb="return-done" x-on:click="retFinish()">Close</x-filament::button>
            <x-filament::button
                data-kb-primary
                x-show="retSale && ! retDone"
                x-on:click="openReturnConfirm()"
                x-bind:disabled="retBusy"
            >
                <span x-text="retBusy ? 'Working…' : (retIsExchange ? 'Exchange ' + money(retRefund) : 'Confirm refund ' + money(retRefund))"></span>
            </x-filament::button>
        </div>
    </div>

    {{-- Confirm the refund before any money goes back --}}
    <div x-show="retConfirmOpen" x-cloak data-kb-dialog x-on:keydown.ctrl.enter.prevent.stop="confirmReturn()" class="fixed inset-0 z-[95] flex items-start justify-center overflow-y-auto bg-gray-900/60 p-4 backdrop-blur-sm">
        <div x-on:click.outside="closeReturnConfirm()" class="my-auto w-full max-w-lg rounded-xl bg-white shadow-2xl dark:bg-gray-900 border border-gray-200 dark:border-white/10">
            <div class="flex items-start justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-white/10">
                <div class="min-w-0">
                    <h3 class="flex items-center gap-2 text-base font-semibold">
                        <x-filament::icon icon="heroicon-m-clipboard-document-list" class="h-5 w-5 text-amber-600" />
                        <span x-text="retIsExchange ? 'Confirm exchange' : 'Confirm refund'">Confirm refund</span>
                    </h3>
                    <p class="truncate text-xs text-gray-500 dark:text-gray-400" x-text="retSale?.invoice_number || retSale?.reference"></p>
                </div>
                <button type="button" x-on:click="closeReturnConfirm()" class="shrink-0 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200" aria-label="Close">
                    <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                </button>
            </div>

            <div class="space-y-4 px-5 py-4">
                <p x-show="retError" class="text-sm font-medium text-red-600 dark:text-red-400" x-text="retError"></p>

                <div class="text-[11px] tracking-wide text-gray-500 uppercase dark:text-gray-400">Goods coming back</div>
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-[11px] tracking-wide text-gray-500 uppercase dark:bg-white/5 dark:text-gray-400">
                        <tr>
                            <th class="px-3 py-2 text-start">Item</th>
                            <th class="px-2 py-2 text-end">Back</th>
                            <th class="px-2 py-2 text-end">Refund</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="entry in retLinesToReturn" :key="entry.line.invoice_item_id">
                            <tr class="border-t border-gray-100 dark:border-white/5">
                                <td class="px-3 py-1.5 truncate" x-text="entry.line.name"></td>
                                <td class="px-2 py-1.5 text-end tabular-nums text-xs" x-text="formatQty(entry.quantity)"></td>
                                <td class="px-2 py-1.5 text-end tabular-nums text-xs" x-text="money(retLineAmount(entry.line, entry.quantity))"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>

                <div class="space-y-0.5 border-t border-gray-200 pt-3 text-sm dark:border-white/10">
                    <div class="flex justify-between">
                        <span class="text-gray-600 dark:text-gray-300">Refund with</span>
                        <span class="font-semibold" x-text="retMethodLabel"></span>
                    </div>
                    <div class="flex justify-between text-base font-bold">
                        <span x-text="retIsExchange ? 'Return amount' : 'Refund'">Refund</span>
                        <span class="tabular-nums text-green-700 dark:text-green-400" x-text="money(retRefund)"></span>
                    </div>
                    <p x-show="retTotal - retRefund > 0.001" class="text-xs text-amber-700 dark:text-amber-400">
                        Only what the sale actually collected can come back —
                        <span x-text="money(retTotal - retRefund)"></span> of these goods was never paid for.
                    </p>
                    <p x-show="retIsExchange" class="text-xs text-gray-600 dark:text-gray-300">
                        Nothing is refunded now: this amount comes off the replacement bill, and the return is recorded when that bill is paid.
                    </p>
                    <p x-show="retIsExchange && $data.exchange" class="text-xs font-medium text-amber-700 dark:text-amber-400">
                        This replaces the exchange already on the bill.
                    </p>
                </div>

                <template x-if="retReason">
                    <div class="space-y-0.5 border-t border-gray-200 pt-3 text-sm dark:border-white/10">
                        <div class="flex justify-between">
                            <span class="text-gray-600 dark:text-gray-300">Reason</span>
                            <span class="font-semibold" x-text="retReasonRow?.name ?? retReason"></span>
                        </div>
                        <p x-show="retNote" class="pt-0.5 text-xs text-gray-500 dark:text-gray-400" x-text="retNote"></p>
                    </div>
                </template>
                <div class="border-t border-gray-200 pt-3 text-sm dark:border-white/10">
                    <p class="font-semibold" x-text="retReasonIsDamage ? 'Recorded as damaged' : (retAddBack ? 'Added back to stock' : 'Held in Return Box')"></p>
                    <p x-show="! retReasonIsDamage && ! retAddBack" class="mt-1 text-gray-600 dark:text-gray-300" x-text="retStockReason"></p>
                </div>
            </div>

            <div class="flex items-center justify-end gap-2 border-t border-gray-200 px-5 py-4 dark:border-white/10">
                <button type="button" x-on:click="closeReturnConfirm()" class="text-sm font-semibold rounded-lg border border-gray-300 px-4 py-2 text-gray-700 hover:bg-gray-50 dark:border-white/15 dark:text-gray-300 dark:hover:bg-white/5">Cancel <span x-show="keyboardMode" class="text-xs opacity-60">Esc</span></button>
                <x-filament::button
                    data-kb-primary
                    data-kb="return-confirm"
                    x-on:click="confirmReturn()"
                    x-bind:disabled="retBusy || !! retBlocker || ! retSale"
                >
                    <span x-text="retBusy ? 'Working…' : (retIsExchange ? 'Add exchange to bill' : 'Confirm refund')"></span>
                    <span x-show="keyboardMode" class="ms-1 text-xs opacity-60">Enter</span>
                </x-filament::button>
            </div>
        </div>
    </div>
</div>
