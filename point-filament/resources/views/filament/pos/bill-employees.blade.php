{{--
    Who is making the sale, on the bill itself: each selected employee with a ✕
    to take them off, and a button opening the F1 search to add or change one.
    The same selection the payment panel edits (selectedEmployeeIds).

    $touch: finger-sized targets for the touch layout.
--}}
@php
    $target = $touch ? 'min-h-10 px-3 text-sm' : 'min-h-7 px-2 text-xs';
@endphp
<div x-show="employees.length" data-bill-employees class="flex shrink-0 flex-wrap items-center gap-1.5 border-b border-gray-200 px-3 py-2 dark:border-white/10">
    <x-filament::icon icon="heroicon-m-user-group" class="h-4 w-4 shrink-0 text-gray-400" />
    <template x-for="id in selectedEmployeeIds" :key="id">
        <button
            type="button"
            x-on:mousedown.prevent
            x-on:click="toggleEmployeeSelection(id)"
            :aria-label="'Remove ' + employeeLabel(id) + ' from this sale'"
            class="{{ $target }} inline-flex max-w-full items-center gap-1 rounded-full bg-primary-50 font-medium text-primary-700 hover:bg-primary-100 dark:bg-primary-500/10 dark:text-primary-300 dark:hover:bg-primary-500/20"
        >
            <span class="truncate" x-text="employeeLabel(id)"></span>
            <x-filament::icon icon="heroicon-m-x-mark" class="h-3.5 w-3.5 shrink-0" />
        </button>
    </template>
    <button
        type="button"
        x-on:mousedown.prevent
        x-on:click="openEmployeePicker()"
        class="{{ $target }} inline-flex items-center gap-1.5 rounded-lg font-semibold text-primary-600 hover:bg-primary-50 dark:text-primary-400 dark:hover:bg-primary-500/10"
    >
        <span x-text="selectedEmployeeIds.length ? 'Change' : 'Select employee'"></span>
        <kbd class="rounded border border-gray-300 px-1 font-sans text-[10px] font-semibold text-gray-500 dark:border-white/15 dark:text-gray-400">F1</kbd>
    </button>
</div>
