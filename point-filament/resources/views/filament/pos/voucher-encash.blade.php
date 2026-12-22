{{--
    "Voucher Cash" at the till: someone brings a voucher (a government school
    voucher, say) and wants cash for it. The till pays its value less the
    commission its type keeps, out of this drawer (Pos::encashVoucher() →
    VoucherService::encash()), and the business claims the full value back
    from the issuer later.

      ① Administrator approval password, when the business asks for one
        (voucherEncashMode 'password');
      ② the code — typed or scanned. A code the business already has is
        checked and quoted (Pos::lookupVoucherForEncash()); a code it has
        never seen is registered on the spot from its type and value;
      ③ paid: the amount handed over, and an 80mm slip to print, sign and
        keep with the voucher.

    Opened from the Till section ("Voucher Cash"). Only the open flag
    (voucherEncashOpen) lives on posTerminal, so the scanner and Escape know
    about the dialog; everything else is this component's own.
--}}
<div
    x-data="{
        step: 'code',
        busy: false,
        error: '',
        approvalCode: '',
        approvedBy: null,
        code: '',
        quote: null,
        found: false,
        typeId: '',
        faceValue: '',
        holderName: '',
        note: '',
        paid: null,

        get encashType() {
            return (this.encashableVoucherTypes || []).find((t) => String(t.id) === String(this.typeId)) ?? null;
        },

        // A voucher the business has never seen: the commission worked out
        // here from its type, the same sums as VoucherType::encashmentCommission().
        get newQuote() {
            const type = this.encashType;
            const face = Math.round((Number(this.faceValue) || 0) * 100) / 100;
            if (! type || face <= 0) return null;
            const rate = Number(type.commission_rate) || 0;
            let commission = rate <= 0 ? 0 : (type.commission_type === 'percentage' ? face * Math.min(rate, 100) / 100 : rate);
            commission = Math.round(Math.min(commission, face) * 100) / 100;
            return { face_value: face, commission, payout: Math.round((face - commission) * 100) / 100, commission_label: type.commission_label };
        },

        get shownQuote() {
            return this.found ? this.quote : this.newQuote;
        },

        reset() {
            this.busy = false;
            this.error = '';
            this.approvalCode = '';
            this.code = '';
            this.quote = null;
            this.found = false;
            this.typeId = String(this.encashableVoucherTypes?.[0]?.id ?? '');
            this.faceValue = this.encashableVoucherTypes?.[0]?.value || '';
            this.holderName = '';
            this.note = '';
            this.paid = null;
            this.step = this.voucherEncashMode === 'password' ? 'approve' : 'code';
            this.$nextTick(() => (this.step === 'approve' ? this.$refs.encashApproval : this.$refs.encashCode)?.focus());
        },

        close() {
            this.voucherEncashOpen = false;
        },

        pickType(id) {
            this.typeId = String(id);
            const value = Number(this.encashType?.value) || 0;
            if (value > 0) this.faceValue = value;
        },

        async approve() {
            if (this.busy) return;
            const code = String(this.approvalCode ?? '').trim();
            if (code === '') {
                this.error = 'Enter the Administrator password.';
                return;
            }
            this.busy = true;
            this.error = '';
            try {
                const result = await $wire.verifyVoucherEncashApproval(code);
                this.busy = false;
                this.approvalCode = '';
                if (! result?.ok) {
                    this.error = (result?.errors ?? ['Invalid password.'])[0];
                    return;
                }
                this.approvedBy = result.approver ?? null;
                this.step = 'code';
                this.$nextTick(() => this.$refs.encashCode?.focus());
            } catch (_) {
                this.busy = false;
                this.error = 'Could not check the password. Check the connection and try again.';
            }
        },

        async lookup() {
            if (this.busy) return;
            const code = String(this.code ?? '').trim().toUpperCase();
            if (code === '') {
                this.error = 'Enter or scan the voucher code.';
                return;
            }
            this.code = code;
            this.busy = true;
            this.error = '';
            try {
                const result = await $wire.lookupVoucherForEncash(code);
                this.busy = false;
                if (! result?.ok) {
                    this.error = (result?.errors ?? ['That voucher cannot be cashed out.'])[0];
                    return;
                }
                this.found = !! result.found;
                this.quote = result.found ? result : null;
                if (! result.found && (this.encashableVoucherTypes || []).length === 0) {
                    this.error = 'This code is not registered, and no voucher type can be cashed out yet. Turn on &quot;Can be cashed out&quot; on a type (Voucher Types).';
                    return;
                }
                this.step = 'confirm';
                this.$nextTick(() => (this.found ? this.$refs.encashHolder : this.$refs.encashValue)?.focus());
            } catch (_) {
                this.busy = false;
                this.error = 'Could not look the voucher up. Check the connection and try again.';
            }
        },

        onScan(code) {
            if (this.step === 'approve' || this.step === 'done' || this.busy) return;
            this.code = String(code ?? '').trim().toUpperCase();
            this.step = 'code';
            this.lookup();
        },

        async pay() {
            if (this.busy || ! this.shownQuote) return;
            this.busy = true;
            this.error = '';
            try {
                const result = await $wire.encashVoucher({
                    code: this.code,
                    voucher_type_id: this.found ? null : Number(this.typeId) || null,
                    face_value: this.found ? null : Number(this.faceValue) || null,
                    holder_name: this.holderName.trim() || null,
                    note: this.note.trim() || null,
                });
                this.busy = false;
                if (! result?.ok) {
                    if (result?.approval_required) {
                        this.step = 'approve';
                        this.$nextTick(() => this.$refs.encashApproval?.focus());
                    }
                    this.error = (result?.errors ?? ['The voucher could not be cashed out.'])[0];
                    return;
                }
                this.paid = result.encashment;
                if (result.expected_balance !== null && result.expected_balance !== undefined && this.activeSession) {
                    this.activeSession = { ...this.activeSession, expected_cash: Number(result.expected_balance) };
                }
                this.step = 'done';
            } catch (_) {
                this.busy = false;
                this.error = 'Could not reach the server. Check whether the voucher was paid (Till History) before trying again.';
            }
        },

        async printSlip() {
            if (! this.paid) return;
            const doc = await $wire.voucherEncashmentSlip(Number(this.paid.id));
            if (doc?.ok) this.printDocument(doc.html, 'thermal80');
        },

        another() {
            this.reset();
        },
    }"
    x-init="$watch('voucherEncashOpen', (open) => open && reset())"
    x-on:pos-voucher-encash-scan.window="onScan($event.detail.code)"
>
    <div
        x-show="voucherEncashOpen"
        x-cloak
        data-kb-dialog
        x-on:click.stop
        class="fixed inset-0 z-[96] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm"
        role="dialog"
        aria-modal="true"
        aria-label="Cash out a voucher"
    >
        <div class="flex max-h-[92vh] w-full max-w-md flex-col overflow-hidden rounded-2xl bg-white shadow-2xl dark:bg-gray-900">
            <div class="flex shrink-0 items-center justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-white/10">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                        <x-filament::icon icon="heroicon-m-ticket" class="h-5 w-5" />
                    </span>
                    <div class="min-w-0">
                        <h3 class="text-base font-semibold leading-tight">Voucher cash-out</h3>
                        <p class="truncate text-xs text-gray-500 dark:text-gray-400">
                            <span>Pay the holder its value less commission, from this till</span><span x-show="approvedBy" x-text="' · approved by ' + approvedBy"></span>
                        </p>
                    </div>
                </div>
                <button type="button" x-on:click="close()" class="-me-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Close">
                    <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                </button>
            </div>

            <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
                {{-- ① Administrator approval ── --}}
                <template x-if="step === 'approve'">
                    <div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">Paying cash for a voucher needs an Administrator approval password.</p>
                        <input
                            x-ref="encashApproval"
                            type="password"
                            inputmode="numeric"
                            autocomplete="new-password"
                            data-scan-ignore
                            data-pad="numeric"
                            maxlength="{{ \App\Services\ApprovalPasswords::MAX_LENGTH }}"
                            x-model="approvalCode"
                            x-on:click="padField($event, 'approvalCode', { title: 'Administrator password', decimals: 0 })"
                            x-on:keydown.enter.prevent="approve()"
                            :disabled="busy"
                            placeholder="Administrator password"
                            aria-label="Administrator approval password"
                            class="fi-input mt-3 h-14 w-full rounded-lg border-gray-300 text-center font-mono text-2xl font-bold tracking-widest tabular-nums dark:bg-gray-800"
                        >
                    </div>
                </template>

                {{-- ② The voucher ── --}}
                <template x-if="step === 'code' || step === 'confirm'">
                    <div class="space-y-4">
                        <div>
                            <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Voucher code <span class="text-danger-600">*</span></label>
                            <div class="flex gap-2">
                                <input
                                    x-ref="encashCode"
                                    type="text"
                                    maxlength="50"
                                    data-scan-ignore
                                    x-model="code"
                                    x-on:input="if (step === 'confirm') { step = 'code'; quote = null; }"
                                    x-on:keydown.enter.prevent="lookup()"
                                    placeholder="Type or scan the code on the voucher"
                                    class="fi-input h-12 min-w-0 flex-1 rounded-lg border-gray-300 px-3 font-mono text-lg uppercase dark:bg-gray-800"
                                >
                                <x-filament::button size="xl" color="gray" x-show="step === 'code'" x-on:click="lookup()" x-bind:disabled="busy">
                                    <span x-text="busy ? 'Checking…' : 'Check'"></span>
                                </x-filament::button>
                            </div>
                        </div>

                        <template x-if="step === 'confirm'">
                            <div class="space-y-4">
                                {{-- A code the business has: its own value. --}}
                                <template x-if="found">
                                    <p class="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-600 dark:bg-white/5 dark:text-gray-300" x-text="(quote?.type ?? 'Voucher') + ' · ' + (quote?.commission_label ?? '')"></p>
                                </template>

                                {{-- A code it has never seen: registered from its type and value. --}}
                                <template x-if="! found">
                                    <div class="space-y-3">
                                        <p class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">This code is new. It is saved as a voucher of the type you pick, with the value printed on it.</p>
                                        <div class="grid grid-cols-2 gap-3">
                                            <div>
                                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Type <span class="text-danger-600">*</span></label>
                                                <select x-bind:value="typeId" x-on:change="pickType($event.target.value)" class="fi-input h-12 w-full rounded-lg border-gray-300 px-3 text-base dark:bg-gray-800">
                                                    <template x-for="type in encashableVoucherTypes" :key="type.id">
                                                        <option :value="String(type.id)" x-text="type.name" :selected="String(type.id) === String(typeId)"></option>
                                                    </template>
                                                </select>
                                            </div>
                                            <div>
                                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Value on the voucher <span class="text-danger-600">*</span></label>
                                                <input
                                                    x-ref="encashValue"
                                                    type="number"
                                                    min="0.01"
                                                    step="0.01"
                                                    inputmode="decimal"
                                                    data-pad="decimal"
                                                    x-model="faceValue"
                                                    x-on:click="padField($event, 'faceValue', { title: 'Value on the voucher', money: true })"
                                                    class="fi-input h-12 w-full rounded-lg border-gray-300 px-3 text-lg font-semibold tabular-nums dark:bg-gray-800"
                                                >
                                            </div>
                                        </div>
                                    </div>
                                </template>

                                <template x-if="shownQuote">
                                    <div class="rounded-lg border border-gray-200 text-sm dark:border-white/10">
                                        <div class="flex justify-between px-3 py-2"><span class="text-gray-500 dark:text-gray-400">Voucher value</span><span class="tabular-nums" x-text="money(shownQuote.face_value)"></span></div>
                                        <div class="flex justify-between px-3 py-2"><span class="text-gray-500 dark:text-gray-400" x-text="'Commission (' + (shownQuote.commission_label ?? '') + ')'"></span><span class="tabular-nums" x-text="'-' + money(shownQuote.commission)"></span></div>
                                        <div class="flex justify-between border-t border-gray-200 px-3 py-2 text-base font-semibold dark:border-white/10"><span>Cash to pay</span><span class="tabular-nums text-primary-600 dark:text-primary-400" x-text="money(shownQuote.payout)"></span></div>
                                    </div>
                                </template>

                                <div class="grid grid-cols-2 gap-3">
                                    <div class="col-span-2">
                                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Holder's name <span class="font-normal text-gray-400">(optional)</span></label>
                                        <input x-ref="encashHolder" type="text" maxlength="150" x-model="holderName" placeholder="Who brought the voucher" class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-base dark:bg-gray-800">
                                    </div>
                                    <div class="col-span-2">
                                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Note <span class="font-normal text-gray-400">(optional)</span></label>
                                        <input type="text" maxlength="500" x-model="note" placeholder="e.g. school, student" class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-base dark:bg-gray-800">
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>
                </template>

                {{-- ③ Paid ── --}}
                <template x-if="step === 'done' && paid">
                    <div class="space-y-3 text-center">
                        <x-filament::icon icon="heroicon-o-check-circle" class="mx-auto h-12 w-12 text-success-600 dark:text-success-400" />
                        <p class="text-sm text-gray-500 dark:text-gray-400" x-text="(paid.type ?? 'Voucher') + ' ' + paid.code + ' cashed out'"></p>
                        <p class="text-3xl font-bold tabular-nums" x-text="money(paid.payout)"></p>
                        <p class="text-sm text-gray-500 dark:text-gray-400" x-text="'Hand this over. Value ' + money(paid.face_value) + ', commission ' + money(paid.commission) + '.'"></p>
                        <p class="text-xs text-gray-400">Keep the voucher: its full value is claimed back from the issuer.</p>
                    </div>
                </template>

                <p x-show="error" x-text="error" role="alert" class="text-sm text-red-600 dark:text-red-400"></p>
            </div>

            <div class="flex shrink-0 justify-end gap-2 border-t border-gray-200 px-5 py-3 dark:border-white/10">
                <template x-if="step === 'approve'">
                    <div class="flex gap-2">
                        <x-filament::button size="xl" color="gray" x-on:click="close()">Cancel</x-filament::button>
                        <x-filament::button size="xl" data-kb-primary x-on:click="approve()" x-bind:disabled="busy">
                            <span x-text="busy ? 'Checking…' : 'Approve'"></span>
                        </x-filament::button>
                    </div>
                </template>
                <template x-if="step === 'code' || step === 'confirm'">
                    <div class="flex gap-2">
                        <x-filament::button size="xl" color="gray" x-on:click="close()">Cancel</x-filament::button>
                        <x-filament::button size="xl" icon="heroicon-m-banknotes" data-kb-primary x-on:click="step === 'confirm' ? pay() : lookup()" x-bind:disabled="busy || (step === 'confirm' && ! shownQuote)">
                            <span x-text="busy ? 'Working…' : (step === 'confirm' && shownQuote ? 'Pay ' + money(shownQuote.payout) : 'Check')"></span>
                        </x-filament::button>
                    </div>
                </template>
                <template x-if="step === 'done'">
                    <div class="flex gap-2">
                        <x-filament::button size="xl" color="gray" icon="heroicon-m-printer" x-on:click="printSlip()">Print slip</x-filament::button>
                        <x-filament::button size="xl" color="gray" x-on:click="another()">Another voucher</x-filament::button>
                        <x-filament::button size="xl" data-kb-primary x-on:click="close()">Done</x-filament::button>
                    </div>
                </template>
            </div>
        </div>
    </div>
</div>
