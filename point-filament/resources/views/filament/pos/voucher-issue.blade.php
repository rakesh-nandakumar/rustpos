{{--
    "Issue voucher" at the till: an Administrator approval password first
    (voucherIssueMode 'password'), then the voucher — its type fills in the
    defaults from the Voucher Types master. Saving issues it (Pos::issueVoucher)
    and applies it to the sale on screen. Opened by openVoucherIssue().
--}}
<div
    x-show="voucherIssueOpen"
    x-cloak
    data-kb-dialog
    data-pos-voucher-issue
    x-on:click.stop
    class="fixed inset-0 z-[96] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm"
    role="dialog"
    aria-modal="true"
    aria-label="Issue a voucher"
>
    {{-- ① Administrator approval ── --}}
    <template x-if="voucherIssueOpen && voucherIssueStep === 'approve'">
        <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900">
            <div class="flex items-start justify-between gap-3">
                <div class="flex items-center gap-2">
                    <x-filament::icon icon="heroicon-m-key" class="h-5 w-5 text-amber-600 dark:text-amber-400" />
                    <h3 class="text-lg font-semibold">Administrator approval required</h3>
                </div>
                <button type="button" x-on:click="closeVoucherIssue()" class="-me-2 -mt-1 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Cancel">
                    <x-filament::icon icon="heroicon-m-x-mark" class="h-6 w-6" />
                </button>
            </div>

            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Issuing a voucher at the till requires an Administrator approval password. Ask someone with an Administrator password to enter it.</p>

            <input
                x-ref="voucherIssueApprovalInput"
                type="password"
                inputmode="numeric"
                autocomplete="new-password"
                autofocus
                data-scan-ignore
                data-pad="numeric"
                maxlength="{{ \App\Services\ApprovalPasswords::MAX_LENGTH }}"
                x-model="voucherIssueApprovalCode"
                x-on:click="padField($event, 'voucherIssueApprovalCode', { title: 'Administrator password', decimals: 0 })"
                x-on:keydown.enter.prevent="submitVoucherIssueApproval()"
                :disabled="voucherIssueBusy"
                placeholder="Administrator password"
                aria-label="Administrator approval password"
                class="fi-input mt-4 h-14 w-full rounded-lg border-gray-300 text-center font-mono text-2xl font-bold tracking-widest tabular-nums dark:bg-gray-800"
            >

            <p x-show="voucherIssueError" x-text="voucherIssueError" role="alert" class="mt-2 text-sm text-red-600 dark:text-red-400"></p>

            <div class="mt-5 flex justify-end gap-2">
                <x-filament::button size="xl" color="gray" x-on:click="closeVoucherIssue()">Cancel</x-filament::button>
                <x-filament::button size="xl" data-kb-primary x-on:click="submitVoucherIssueApproval()" x-bind:disabled="voucherIssueBusy">
                    <span x-text="voucherIssueBusy ? 'Checking…' : 'Approve'"></span>
                </x-filament::button>
            </div>
        </div>
    </template>

    {{-- ② The voucher ── --}}
    <template x-if="voucherIssueOpen && voucherIssueStep === 'form'">
        <div
            class="flex max-h-[92vh] w-full max-w-lg flex-col overflow-hidden rounded-2xl bg-white shadow-2xl dark:bg-gray-900"
            x-on:keydown.ctrl.enter.prevent="submitVoucherIssue()"
        >
            <div class="flex shrink-0 items-center justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-white/10">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                        <x-filament::icon icon="heroicon-m-ticket" class="h-5 w-5" />
                    </span>
                    <div class="min-w-0">
                        <h3 class="text-base font-semibold leading-tight">Issue voucher</h3>
                        <p class="truncate text-xs text-gray-500 dark:text-gray-400">
                            <span>Applied to this sale as soon as it is issued</span><span x-show="voucherIssueApprovedBy" x-text="' · approved by ' + voucherIssueApprovedBy"></span>
                        </p>
                    </div>
                </div>
                <button type="button" x-on:click="closeVoucherIssue()" class="-me-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-white/10 dark:hover:text-gray-200" aria-label="Close">
                    <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                </button>
            </div>

            <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
                {{-- Type --}}
                <div>
                    <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Voucher type <span class="text-danger-600">*</span></label>
                    <select
                        x-bind:value="voucherIssueForm.voucher_type_id"
                        x-on:change="voucherIssuePickType($event.target.value)"
                        class="fi-input h-12 w-full rounded-lg border-gray-300 px-3 text-base dark:bg-gray-800"
                    >
                        <template x-for="type in voucherTypes" :key="type.id">
                            <option :value="String(type.id)" x-text="type.name" :selected="String(type.id) === String(voucherIssueForm.voucher_type_id)"></option>
                        </template>
                    </select>
                    <p x-show="voucherIssueType?.description" x-text="voucherIssueType?.description" class="mt-1 text-xs text-gray-500 dark:text-gray-400"></p>
                </div>

                {{-- Amount --}}
                <div class="grid grid-cols-2 gap-3">
                    <template x-if="voucherIssueType && ! voucherIssueType.is_balance_based">
                        <div>
                            <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Discount</label>
                            <div class="grid h-12 grid-cols-2 overflow-hidden rounded-lg border border-gray-300 text-sm font-semibold dark:border-white/10">
                                <button type="button" x-on:click="voucherIssueForm.discount_type = 'fixed'" :class="voucherIssueForm.discount_type === 'fixed' ? 'bg-primary-600 text-white' : 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5'">Amount</button>
                                <button type="button" x-on:click="voucherIssueForm.discount_type = 'percentage'" :class="voucherIssueForm.discount_type === 'percentage' ? 'bg-primary-600 text-white' : 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5'">%</button>
                            </div>
                        </div>
                    </template>
                    <div :class="voucherIssueType?.is_balance_based ? 'col-span-2' : ''">
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                            <span x-text="voucherIssueType?.is_balance_based ? 'Voucher value' : (voucherIssueForm.discount_type === 'percentage' ? 'Discount %' : 'Discount amount')"></span>
                            <span class="text-danger-600">*</span>
                        </label>
                        <input
                            x-ref="voucherIssueValue"
                            type="number"
                            min="0.01"
                            step="0.01"
                            inputmode="decimal"
                            data-pad="decimal"
                            x-model="voucherIssueForm.value"
                            x-on:click="padField($event, 'voucherIssueForm.value', { title: voucherIssueForm.discount_type === 'percentage' && ! voucherIssueType?.is_balance_based ? 'Discount %' : 'Amount', money: ! (voucherIssueForm.discount_type === 'percentage' && ! voucherIssueType?.is_balance_based) })"
                            x-on:keydown.enter.prevent="submitVoucherIssue()"
                            class="fi-input h-12 w-full rounded-lg border-gray-300 px-3 text-lg font-semibold tabular-nums dark:bg-gray-800"
                        >
                    </div>
                </div>

                <template x-if="voucherIssueType && ! voucherIssueType.is_balance_based && voucherIssueForm.discount_type === 'percentage'">
                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Maximum discount <span class="font-normal text-gray-400">(optional)</span></label>
                        <input type="number" min="0" step="0.01" inputmode="decimal" x-model="voucherIssueForm.maximum_discount" placeholder="No cap" class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-base tabular-nums dark:bg-gray-800">
                    </div>
                </template>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Uses allowed</label>
                        <input type="number" min="1" step="1" inputmode="numeric" x-model="voucherIssueForm.usage_limit" placeholder="Unlimited" class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-base tabular-nums dark:bg-gray-800">
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Valid until</label>
                        <input type="date" x-model="voucherIssueForm.valid_until" class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-base dark:bg-gray-800">
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Minimum purchase</label>
                        <input type="number" min="0" step="0.01" inputmode="decimal" x-model="voucherIssueForm.minimum_purchase" placeholder="None" class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-base tabular-nums dark:bg-gray-800">
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Code <span class="font-normal text-gray-400">(optional)</span></label>
                        <input type="text" maxlength="50" data-scan-ignore x-model="voucherIssueForm.code" placeholder="Auto" class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 font-mono text-base uppercase dark:bg-gray-800">
                    </div>
                </div>

                <div>
                    <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Note <span class="font-normal text-gray-400">(optional)</span></label>
                    <input type="text" maxlength="500" x-model="voucherIssueForm.notes" placeholder="Why it was given" class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-base dark:bg-gray-800">
                </div>

                <div x-show="voucherIssuePreview !== null" class="flex items-center justify-between rounded-lg border border-primary-500/40 bg-primary-500/5 px-3 py-2 text-sm">
                    <span class="text-gray-600 dark:text-gray-300">Off this sale</span>
                    <span class="font-semibold tabular-nums text-primary-600 dark:text-primary-400" x-text="'-' + money(voucherIssuePreview ?? 0)"></span>
                </div>

                <p x-show="voucherIssueError" x-text="voucherIssueError" role="alert" class="text-sm text-red-600 dark:text-red-400"></p>
            </div>

            <div class="flex shrink-0 justify-end gap-2 border-t border-gray-200 px-5 py-3 dark:border-white/10">
                <x-filament::button size="xl" color="gray" x-on:click="closeVoucherIssue()">Cancel</x-filament::button>
                <x-filament::button size="xl" icon="heroicon-m-check" data-kb-primary x-on:click="submitVoucherIssue()" x-bind:disabled="voucherIssueBusy">
                    <span x-text="voucherIssueBusy ? 'Issuing…' : 'Issue & apply'"></span>
                </x-filament::button>
            </div>
        </div>
    </template>
</div>
