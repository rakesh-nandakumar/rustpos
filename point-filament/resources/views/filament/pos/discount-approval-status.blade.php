{{--
    In the bill's totals, in both layouts: the code this sale has been
    authorized with, or a warning that one will be asked for.
--}}
<template x-if="approvalCovers && approvalRequired">
    <div class="flex items-center justify-between gap-2 rounded-lg bg-green-50 px-3 py-1.5 text-xs font-medium text-green-700 dark:bg-green-500/10 dark:text-green-400">
        <span class="flex items-center gap-1.5">
            <x-filament::icon icon="heroicon-m-check-badge" class="h-4 w-4" />
            <span x-text="discountApproval.hint === 'password' ? 'Discount approved by ' + (discountApproval.approver || 'an approval password') : 'Discount authorized · code ending ' + discountApproval.hint"></span>
        </span>
        <button type="button" x-on:click="discountApproval = null" class="flex h-8 w-8 items-center justify-center rounded-md hover:bg-green-100 dark:hover:bg-green-500/20" aria-label="Remove the discount authorization">
            <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4" />
        </button>
    </div>
</template>
<template x-if="approvalRequired && ! approvalCovers && ! amending">
    <button type="button" x-on:click="askApproval({ reasons: approvalNeeds })" class="flex w-full items-center gap-1.5 rounded-lg bg-amber-50 px-3 py-2 text-start text-xs font-medium text-amber-800 hover:bg-amber-100 dark:bg-amber-400/10 dark:text-amber-300 dark:hover:bg-amber-400/20">
        <x-filament::icon icon="heroicon-m-key" class="h-4 w-4 shrink-0" />
        <span>A discount here is beyond the cashier limit. Enter an approval password or a code.</span>
    </button>
</template>
