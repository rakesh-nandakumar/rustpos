{{--
    Keyboard billing mode — the payment panel (Space from the bill).

    The keyboard counterpart of the touch layout's checkout sheet, driving the
    same state (payments, activeMethod, pmAmount, the cheque / reference /
    custom-method fields, credit notes, voucher, points, notes, overpayment)
    through the same addPayment() and completeSale(). What differs is the
    flow: the amount box has the focus; blank + Space pays exactly what is
    owed by the selected method, an amount + Space takes that much (cash
    gives change), and a tender that covers the bill completes the sale on
    the same keystroke — see kbConfirmPay(). The panel always opens on cash,
    and cash is never assumed: the box is blank and has to be filled in with
    what was actually received.

    Fields marked data-kb="pay-field" confirm on Enter; data-kb-required marks
    a detail the selected method insists on, which kbTenderReady() jumps to.
--}}
<div class="min-h-0 flex-1 space-y-3 overflow-y-auto p-3">
    @if ($employeeCommissionEnabled)
        <div class="space-y-1.5">
            <span class="block text-xs font-semibold text-gray-700 dark:text-gray-200">Employees who made this sale (optional)</span>
            @include('filament.pos.employee-multiselect')
        </div>
    @endif
    {{-- What is owed ── --}}
    <div class="rounded-xl bg-green-700 px-3 py-2.5 text-white">
        {{-- An exchange bill: the replacement, less what the returned goods give back. --}}
        <template x-if="exchange">
            <div class="mb-1 space-y-0.5 border-b border-white/20 pb-1 text-sm">
                <div class="flex justify-between">
                    <span class="opacity-90">Replacement</span>
                    <span class="tabular-nums" x-text="money(expectedInvoiceTotal)"></span>
                </div>
                <div class="flex justify-between">
                    <span class="truncate opacity-90" x-text="'Return amount · ' + exchange.invoice_number"></span>
                    <span class="tabular-nums" x-text="'-' + money(exchangeCredit)"></span>
                </div>
            </div>
        </template>
        <div class="flex items-baseline justify-between gap-2">
            <span class="text-xs font-semibold tracking-wide uppercase opacity-90">Amount payable</span>
            <span class="text-2xl font-bold tabular-nums" x-text="(exchange && amountPayable > 0.001 ? '+' : '') + money(amountPayable)"></span>
        </div>
        <template x-if="exchangeCashBack > 0">
            <div class="mt-1.5 rounded-lg bg-red-700 px-2.5 py-1.5 ring-1 ring-white/40">
                <div class="flex items-baseline justify-between gap-2">
                    <span class="text-sm font-bold">Cash to give back</span>
                    <span class="text-2xl font-bold tabular-nums" x-text="'-' + money(exchangeCashBack)"></span>
                </div>
                <p class="text-xs" x-text="(exchangeCashApproval?.approver ? 'Approved by ' + exchangeCashApproval.approver + '. ' : '') + 'Press Enter to complete the sale.'"></p>
            </div>
        </template>
        <template x-if="tendered > 0">
            <div class="mt-1 flex justify-between text-sm">
                <span class="opacity-90">Paid so far</span>
                <span class="font-semibold tabular-nums" x-text="money(tendered)"></span>
            </div>
        </template>
        <template x-if="tendered > 0 || remaining < amountPayable">
            <div class="mt-0.5 flex justify-between text-sm">
                <span class="opacity-90">Still owed</span>
                <span class="font-bold tabular-nums" x-text="money(remaining)"></span>
            </div>
        </template>
    </div>

    {{-- Method: ◂ ▸ from the amount box, or click ── --}}
    <div>
        <div class="mb-1 flex items-center justify-between text-[11px] text-gray-500 dark:text-gray-400">
            <span class="font-semibold tracking-wide uppercase">Paying by</span>
            <span><kbd class="font-sans font-semibold">◂ ▸</kbd> to change</span>
        </div>
        <div class="grid grid-cols-3 gap-1">
            <template x-for="method in paymentMethods" :key="method.code">
                <button
                    type="button"
                    x-on:mousedown.prevent
                    x-on:click="kbSetMethod(method.code); if (! kbIsPrefilled(method.code)) kbFocusAmount()"
                    class="flex items-center justify-center gap-1 truncate rounded-md border px-1.5 py-1.5 text-xs font-semibold transition-colors"
                    :class="activeMethod === method.code
                        ? 'border-green-600 bg-green-600 text-white'
                        : 'border-gray-300 bg-white text-gray-600 hover:bg-gray-100 dark:border-white/10 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/10'"
                    :aria-pressed="(activeMethod === method.code).toString()"
                >
                    <span class="truncate" x-text="method.label"></span>
                </button>
            </template>
        </div>
    </div>

    {{-- Card / bank transfer: a card's machine first, then the reference
         (required), then the card's last 4 digits (optional), then the amount —
         already filled in with what is owed, so Enter takes it. Enter walks
         them (so does Tab); ◂ ▸ change the method from the machine list and the
         amount, and from the others while they are blank. --}}
    <template x-if="methodNeedsReference && activeMethod !== 'cheque'">
        <div class="space-y-2">
            {{-- Card: the card machine it went through, once the branch has
                 any. A list of our own, not a <select>: a browser will not
                 open one by itself. It is open whenever it has the keyboard,
                 with the till's last machine highlighted. ↑ ↓ move, Enter or
                 Tab picks and goes on, ◂ ▸ change the method. --}}
            <template x-if="activeMethod === 'card' && cardMachines.length">
                {{-- No x-data of its own: kbQuery() looks inside $root, which
                     would then be this box, and a click could not move on. --}}
                <div class="text-xs text-gray-500 dark:text-gray-400">
                    <span>Card machine<span class="text-red-600"> *</span></span>
                    <div class="relative mt-0.5">
                        <button
                            type="button"
                            data-kb="pay-machine"
                            data-kb-required
                            :value="chosenCardMachineId ?? ''"
                            x-on:focus="kbMachineFocus()"
                            x-on:blur="kbMachineOpen = false"
                            x-on:click="$el.focus()"
                            aria-haspopup="listbox"
                            :aria-expanded="kbMachineOpen.toString()"
                            class="flex w-full items-center justify-between gap-2 rounded border border-gray-300 bg-white px-2 py-1.5 text-start text-sm text-gray-900 outline-none focus:border-green-600 focus:ring-2 focus:ring-green-600/30 dark:border-white/10 dark:bg-gray-800 dark:text-gray-100"
                        >
                            <span class="truncate" x-text="chosenCardMachineId ? cardMachineName(chosenCardMachineId) : 'Choose…'"></span>
                            <x-filament::icon icon="heroicon-m-chevron-down" class="h-4 w-4 shrink-0 text-gray-400" />
                        </button>
                        <ul
                            x-show="kbMachineOpen"
                            x-on:mousedown.prevent
                            role="listbox"
                            class="absolute inset-x-0 z-20 mt-1 max-h-48 overflow-y-auto rounded-md border border-gray-200 bg-white py-1 shadow-lg dark:border-white/10 dark:bg-gray-800"
                        >
                            <template x-for="machine in cardMachines" :key="machine.id">
                                <li
                                    role="option"
                                    x-on:click="kbTakeMachine(machine.id)"
                                    :aria-selected="(kbMachineId === machine.id).toString()"
                                    :data-kb-machine-active="(kbMachineId === machine.id).toString()"
                                    class="cursor-pointer truncate px-2 py-1.5 text-sm"
                                    :class="kbMachineId === machine.id ? 'bg-green-600 text-white' : 'text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/10'"
                                    x-text="cardMachineName(machine.id)"
                                ></li>
                            </template>
                        </ul>
                    </div>
                </div>
            </template>
            <label class="block text-xs text-gray-500 dark:text-gray-400">
                <span>Reference / transaction ID<span class="text-red-600"> *</span></span>
                <input data-kb="pay-ref" data-kb-required x-model="pmReference" autocomplete="off" class="fi-input mt-0.5 w-full rounded border-gray-300 px-2 py-1.5 text-sm dark:bg-gray-800">
            </label>
            <template x-if="activeMethod === 'card'">
                <label class="block text-xs text-gray-500 dark:text-gray-400">
                    <span>Card number (last 4 digits, optional)</span>
                    <input data-kb="pay-card" x-model="pmCardNumber" x-on:input="pmCardNumber = cardDigits($event.target.value)" inputmode="numeric" maxlength="4" placeholder="1234" autocomplete="off" class="fi-input mt-0.5 w-full rounded border-gray-300 px-2 py-1.5 font-mono text-sm tracking-widest dark:bg-gray-800">
                </label>
            </template>
        </div>
    </template>

    {{-- Amount received ── --}}
    <div class="rounded-xl border-2 border-green-600 bg-green-50 p-3 dark:border-green-500/60 dark:bg-green-500/10">
        <label for="pos-kb-amount" class="mb-1 block text-xs font-black tracking-wide text-green-800 uppercase dark:text-green-400">
            <span x-text="'Received — ' + methodLabel(activeMethod)"></span>
        </label>
        <input
            id="pos-kb-amount"
            data-kb="amount"
            type="text"
            inputmode="decimal"
            autocomplete="off"
            x-model="pmAmount"
            :placeholder="remaining.toFixed(2)"
            class="w-full rounded-lg border-2 border-green-600 bg-white px-3 py-2.5 text-end text-3xl font-black tabular-nums text-gray-900 shadow-sm outline-none placeholder:text-gray-300 focus:ring-4 focus:ring-green-600/30 dark:border-green-500 dark:bg-gray-800 dark:text-gray-100 dark:placeholder:text-gray-600"
        >
        {{-- With confirmation on, the grey figure is only the balance owed.
             Otherwise cash is filled with the exact amount owed. --}}
        <p class="mt-1 text-[11px] text-green-800 dark:text-green-400" x-show="activeMethod === 'card' || activeMethod === 'bank_transfer'">
            Filled in with the amount owed — <kbd class="font-sans font-semibold">Enter</kbd> takes it, or type the amount paid.
        </p>
        <p class="mt-1 text-[11px] text-green-800 dark:text-green-400" x-show="activeMethod === 'cash' && cashReceivedConfirmationRequired">
            The grey figure is the balance owed. Type the amount received; <kbd class="font-sans font-semibold">Space</kbd> or <kbd class="font-sans font-semibold">Enter</kbd> confirms.
        </p>
        <p class="mt-1 text-[11px] text-green-800 dark:text-green-400" x-show="activeMethod === 'cash' && ! cashReceivedConfirmationRequired">
            Exact cash is filled in with the amount owed. Change it if the customer hands over a different amount.
        </p>
        <template x-if="kbChangeDue > 0">
            <div class="mt-2 rounded-lg bg-white p-2 text-center dark:bg-gray-900">
                <div class="text-[11px] font-black tracking-widest text-green-700 uppercase dark:text-green-400">Change to return</div>
                <div class="text-3xl leading-tight font-black tabular-nums text-green-700 dark:text-green-400" x-text="money(kbChangeDue)"></div>
            </div>
        </template>
    </div>

    {{-- What the selected method needs (same fields as the touch sheet) ── --}}
    <template x-if="activeMethod === 'cheque'">
        <div class="grid grid-cols-2 gap-2">
            <label class="block text-xs text-gray-500 dark:text-gray-400">
                <span>Cheque no.<span x-show="activeMethodConfig?.requiresChequeFields" class="text-red-600"> *</span></span>
                <input data-kb="pay-field" :data-kb-required="activeMethodConfig?.requiresChequeFields ? '' : null" x-model="pmChequeNumber" class="fi-input mt-0.5 w-full rounded border-gray-300 px-2 py-1 text-sm dark:bg-gray-800">
            </label>
            <label class="block text-xs text-gray-500 dark:text-gray-400">
                <span>Bank<span x-show="activeMethodConfig?.requiresChequeFields" class="text-red-600"> *</span></span>
                <input data-kb="pay-field" :data-kb-required="activeMethodConfig?.requiresChequeFields ? '' : null" x-model="pmChequeBank" class="fi-input mt-0.5 w-full rounded border-gray-300 px-2 py-1 text-sm dark:bg-gray-800">
            </label>
            <label class="block text-xs text-gray-500 dark:text-gray-400">
                <span>Branch</span>
                <input data-kb="pay-field" x-model="pmChequeBranch" class="fi-input mt-0.5 w-full rounded border-gray-300 px-2 py-1 text-sm dark:bg-gray-800">
            </label>
            <label class="block text-xs text-gray-500 dark:text-gray-400">
                <span>Maturity date<span x-show="activeMethodConfig?.requiresChequeFields" class="text-red-600"> *</span></span>
                <input type="date" data-kb="pay-field" :data-kb-required="activeMethodConfig?.requiresChequeFields ? '' : null" x-model="pmChequeDate" class="fi-input mt-0.5 w-full rounded border-gray-300 px-2 py-1 text-sm dark:bg-gray-800">
            </label>
        </div>
    </template>
    <template x-if="activeCustomMethod">
        <div class="space-y-2">
            <template x-for="field in activeCustomMethod.fields ?? []" :key="field.key">
                <div class="text-xs text-gray-500 dark:text-gray-400">
                    <span x-text="field.label"></span><span x-show="field.required" class="text-red-600"> *</span>
                    <template x-if="field.type === 'dropdown'">
                        <select data-kb="pay-field" :data-kb-required="field.required ? '' : null" x-model="customFieldValues[field.key]" class="fi-input mt-0.5 w-full rounded border-gray-300 px-2 py-1 text-sm dark:bg-gray-800">
                            <option value="">Select…</option>
                            <template x-for="opt in field.options ?? []" :key="opt">
                                <option :value="opt" x-text="opt"></option>
                            </template>
                        </select>
                    </template>
                    <template x-if="field.type === 'file'">
                        <div class="mt-0.5 flex items-center gap-2">
                            <input
                                type="file"
                                class="fi-input w-full rounded border-gray-300 px-2 py-1 text-sm dark:bg-gray-800"
                                :disabled="uploadingField !== null"
                                x-on:change="uploadCustomFieldFile(field, $event.target.files[0])"
                            >
                            <template x-if="uploadingField === field.key">
                                <x-filament::icon icon="heroicon-m-arrow-path" class="h-4 w-4 shrink-0 animate-spin text-gray-400" />
                            </template>
                            <template x-if="customFieldValues[field.key] && uploadingField !== field.key">
                                <x-filament::icon icon="heroicon-m-check-circle" class="h-4 w-4 shrink-0 text-green-600" />
                            </template>
                        </div>
                    </template>
                    <template x-if="field.type !== 'dropdown' && field.type !== 'file'">
                        <input
                            data-kb="pay-field"
                            :data-kb-required="field.required ? '' : null"
                            :type="field.type === 'number' ? 'number' : 'text'"
                            x-model="customFieldValues[field.key]"
                            class="fi-input mt-0.5 w-full rounded border-gray-300 px-2 py-1 text-sm dark:bg-gray-800"
                        >
                    </template>
                </div>
            </template>
        </div>
    </template>

    {{-- Tenders taken so far (a split payment) ── --}}
    <template x-if="payments.length > 0">
        <div class="space-y-1">
            <div class="flex items-center justify-between text-[11px] text-gray-500 dark:text-gray-400">
                <span class="font-semibold tracking-wide uppercase">Taken</span>
                <span><kbd class="font-sans font-semibold">Backspace</kbd> on a blank amount removes the last</span>
            </div>
            <template x-for="(payment, i) in payments" :key="i">
                <div class="flex items-center gap-2 rounded-md border border-gray-200 bg-white px-2.5 py-1.5 text-sm dark:border-white/10 dark:bg-gray-900">
                    <span class="flex-1 truncate" x-text="methodLabel(payment.method) + (payment.card_machine_id ? ' · ' + cardMachineName(payment.card_machine_id) : '') + (payment.reference || payment.cheque_number ? ' · ' + (payment.reference || payment.cheque_number) : '') + (payment.card_number ? ' · ****' + payment.card_number : '')"></span>
                    <span class="font-semibold tabular-nums" x-text="money(payment.amount)"></span>
                    <button type="button" x-on:mousedown.prevent x-on:click="payments.splice(i, 1)" class="text-red-600 hover:opacity-70 dark:text-red-400" title="Remove this tender">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-3.5 w-3.5" />
                    </button>
                </div>
            </template>
        </div>
    </template>

    {{-- Overpaid with a customer on the bill: change in cash, or kept as a
         credit note. Decide before confirming — the sale completes on it. --}}
    <template x-if="selectedCustomer && kbChangeDue > 0">
        <div class="grid grid-cols-2 gap-1">
            <button
                type="button"
                x-on:click="overpayAction = 'cash'"
                class="rounded-md border py-1.5 text-xs font-semibold transition-colors"
                :class="overpayAction === 'cash' ? 'border-green-600 bg-green-600/10 text-green-700 dark:text-green-400' : 'border-gray-300 text-gray-500 hover:bg-gray-100 dark:border-white/10 dark:text-gray-400'"
            >Change as cash</button>
            <button
                type="button"
                x-on:click="overpayAction = 'credit_note'"
                class="rounded-md border py-1.5 text-xs font-semibold transition-colors"
                :class="overpayAction === 'credit_note' ? 'border-green-600 bg-green-600/10 text-green-700 dark:text-green-400' : 'border-gray-300 text-gray-500 hover:bg-gray-100 dark:border-white/10 dark:text-gray-400'"
            >Keep as credit note</button>
        </div>
    </template>

    {{-- Credit notes ── --}}
    <template x-if="! walkinOnly && creditNotes.length > 0">
        <fieldset class="space-y-1 rounded-lg border border-gray-200 p-2 dark:border-white/10">
            <legend class="px-1 text-[11px] font-semibold tracking-wide text-gray-500 uppercase dark:text-gray-400">Credit notes</legend>
            <template x-for="cn in creditNotes" :key="cn.id">
                <label class="flex cursor-pointer items-center gap-2 rounded px-1 py-0.5 text-sm hover:bg-gray-100 dark:hover:bg-white/5">
                    <input
                        type="checkbox"
                        class="h-4 w-4 accent-green-700"
                        :checked="selectedCreditNotes.includes(cn.id)"
                        x-on:change="toggleCreditNote(cn.id, $event.target.checked)"
                    >
                    <span class="flex-1 truncate font-mono text-xs" x-text="cn.cn_number"></span>
                    <span class="font-semibold tabular-nums" x-text="money(cn.amount)"></span>
                </label>
            </template>
            <template x-if="creditNotesAmount > 0">
                <div class="flex justify-between px-1 text-xs text-green-700 dark:text-green-400">
                    <span>Applied</span>
                    <span class="tabular-nums" x-text="'-' + money(creditNotesAmount)"></span>
                </div>
            </template>
        </fieldset>
    </template>

    {{-- Voucher (same switch + permission rule as the touch sheet) ── --}}
    <template x-if="vouchersEnabled && canVoucher">
        <div class="text-xs text-gray-500 dark:text-gray-400">
            <template x-if="appliedVoucher">
                <div class="flex items-center gap-2 rounded-md border border-primary-500/40 bg-primary-500/5 px-2 py-1.5 text-sm">
                    <span class="min-w-0 flex-1 truncate"><span class="font-medium text-gray-800 dark:text-gray-100" x-text="appliedVoucher.name"></span> <span class="font-mono text-xs" x-text="appliedVoucher.code"></span></span>
                    <span class="font-semibold tabular-nums text-primary-600 dark:text-primary-400" x-text="'-' + money(voucherDiscount)"></span>
                    <button type="button" x-on:mousedown.prevent x-on:click="clearVoucher()" class="text-gray-400 hover:text-red-600" title="Remove voucher">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-3.5 w-3.5" />
                    </button>
                </div>
            </template>
            <template x-if="appliedVoucher?.rule?.single_use">
                <p class="mt-1 text-amber-700 dark:text-amber-400" x-text="giftVoucherForfeit > 0 ? 'One use only: ' + money(giftVoucherForfeit) + ' left on it is lost once this bill is completed.' : 'One use only: marked Redeemed when this bill is completed.'"></p>
            </template>
            <template x-if="! appliedVoucher">
                <label class="block">
                    <span>Voucher code <kbd class="font-sans text-[10px] opacity-60">Alt+V</kbd></span>
                    <div class="mt-0.5 flex gap-1">
                        <input
                            data-kb="pay-voucher"
                            data-pos-voucher
                            type="text"
                            x-model="voucherCode"
                            x-on:keydown.enter.prevent="kbApplyVoucher()"
                            placeholder="Type or scan, then Enter"
                            class="fi-input min-w-0 flex-1 rounded border-gray-300 px-2 py-1 text-sm dark:bg-gray-800"
                        >
                        <button
                            type="button"
                            x-on:click="kbApplyVoucher()"
                            :disabled="voucherChecking || ! voucherCode.trim()"
                            class="rounded border border-gray-300 px-2 text-xs font-semibold text-gray-600 hover:bg-gray-100 disabled:opacity-40 dark:border-white/10 dark:text-gray-300"
                            x-text="voucherChecking ? '…' : 'Apply'"
                        ></button>
                    </div>
                </label>
            </template>
            <template x-if="! appliedVoucher && canIssueVoucher">
                <button
                    type="button"
                    x-on:mousedown.prevent
                    x-on:click="openVoucherIssue()"
                    class="mt-1 text-xs font-semibold text-primary-600 hover:underline dark:text-primary-400"
                >+ Issue a new voucher <kbd class="font-sans text-[10px] opacity-60">Alt+Shift+V</kbd></button>
            </template>
            <template x-if="voucherError">
                <p class="mt-0.5 text-red-600 dark:text-red-400" x-text="voucherError"></p>
            </template>
        </div>
    </template>

    {{-- Loyalty points ── --}}
    <template x-if="loyaltyEnabled && canRedeemLoyalty && loyaltyProgram && selectedCustomer && loyaltyBalance > 0">
        <label class="block text-xs text-gray-500 dark:text-gray-400">
            <span x-text="'Redeem points (balance ' + loyaltyBalance.toLocaleString() + ')'"></span>
            <div class="mt-0.5 flex items-center gap-2">
                <input
                    data-kb="pay-field"
                    type="text"
                    inputmode="numeric"
                    x-model="redeemPointsInput"
                    :placeholder="'Up to ' + loyaltyBalance.toLocaleString()"
                    class="fi-input min-w-0 flex-1 rounded border-gray-300 px-2 py-1 text-sm dark:bg-gray-800"
                >
                <span x-show="redeemPoints > 0" class="text-sm font-semibold whitespace-nowrap tabular-nums text-primary-600 dark:text-primary-400" x-text="'-' + money(loyaltyDiscount)"></span>
            </div>
            <template x-if="redeemPointsRequested > 0 && ! meetsLoyaltyMinimum">
                <p class="mt-0.5 text-red-600 dark:text-red-400" x-text="'Minimum ' + loyaltyProgram.minimum_points_to_redeem + ' points to redeem.'"></p>
            </template>
        </label>
    </template>

    {{-- Order notes ── --}}
    <label class="block text-xs text-gray-500 dark:text-gray-400">
        <span>Note on this sale (optional)</span>
        <textarea
            x-model="orderNotes"
            rows="1"
            class="fi-input mt-0.5 w-full resize-none rounded-md border-gray-300 text-sm dark:bg-gray-800"
        ></textarea>
    </label>

    <template x-if="kbPayError || errors.length > 0">
        <ul class="space-y-0.5 rounded-lg bg-red-50 p-2.5 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300" role="alert">
            <template x-if="kbPayError"><li x-text="kbPayError"></li></template>
            <template x-for="error in errors" :key="error"><li x-text="error"></li></template>
        </ul>
    </template>
</div>

<div class="shrink-0 space-y-1.5 border-t border-gray-200 p-3 dark:border-white/10">
    <button
        type="button"
        x-on:mousedown.prevent
        x-on:click="kbConfirmPay()"
        :disabled="submitting"
        class="flex w-full items-center justify-center gap-2 rounded-lg bg-green-700 py-3.5 text-base font-semibold text-white hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-50"
    >
        <span x-text="submitting
            ? 'Processing…'
            : (String(pmAmount ?? '').trim() === '' && remaining > 0.005
                ? 'Enter the amount received (' + money(remaining) + ' owed)'
                : 'Confirm payment')"></span>
        <kbd class="rounded bg-white/20 px-1.5 font-sans text-xs">Space</kbd>
    </button>
    <template x-if="selectedCustomer && ! walkinOnly && remaining > 0.005">
        <button
            type="button"
            x-on:mousedown.prevent
            x-on:click="kbConfirmPay(true)"
            :disabled="submitting"
            class="w-full rounded-lg border border-gray-300 py-1.5 text-xs font-semibold text-gray-600 hover:bg-gray-100 disabled:opacity-50 dark:border-white/10 dark:text-gray-300 dark:hover:bg-white/10"
        >
            <span x-text="'Complete — leave ' + money(remaining) + ' on account'"></span>
            <kbd class="ms-1 font-sans text-[10px] opacity-60">Ctrl+Enter</kbd>
        </button>
    </template>
    <button
        type="button"
        x-on:mousedown.prevent
        x-on:click="kbClosePay()"
        class="w-full rounded-lg py-1 text-xs font-medium text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-white/10"
    >
        Back to the bill <kbd class="font-sans text-[10px] opacity-60">Esc</kbd>
    </button>
</div>
