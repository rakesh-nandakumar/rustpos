{{--
    F1: the employees who made this sale, without the mouse — in both layouts.

    Opens with the cursor in the search, which matches an employee code or a
    name (a scanned badge code lands in it too: data-scan-ignore). ↑ ↓ choose,
    Enter (either one) puts the highlighted employee on the sale — or takes them
    off, when already on it — and the keyboard goes back to where it was: the
    product search, or the amount box mid-payment (closeEmployeePicker()). The
    same selection the payment panel's employee list edits (selectedEmployeeIds).

    A shared dialog (data-kb-dialog): keyboard billing hands it the keyboard
    and Escape closes it, as for every dialog it does not drive itself.
--}}
<div x-show="empPickerOpen" x-cloak data-kb-dialog class="fixed inset-0 z-[85] flex items-start justify-center bg-gray-900/60 p-4 pt-[12vh] backdrop-blur-sm">
    <div
        x-on:click.outside="closeEmployeePicker()"
        class="flex max-h-[70vh] w-full max-w-md flex-col overflow-hidden rounded-xl bg-white shadow-xl dark:bg-gray-900"
        role="dialog"
        aria-modal="true"
        aria-label="Employees on this sale"
    >
        <div class="border-b border-gray-200 p-3 dark:border-white/10">
            <div class="mb-2 flex items-center gap-2">
                <x-filament::icon icon="heroicon-m-user-group" class="h-5 w-5 text-green-600" />
                <h3 class="text-base font-semibold">Employees on this sale</h3>
                <span class="ms-auto truncate text-xs text-gray-500 dark:text-gray-400" x-show="selectedEmployeeIds.length" x-text="selectedEmployeeNames"></span>
            </div>
            <div class="relative">
                <x-filament::icon icon="heroicon-m-magnifying-glass" class="pointer-events-none absolute inset-y-0 start-3 my-auto h-4 w-4 text-gray-400" />
                <input
                    data-emp-search
                    data-scan-ignore
                    type="text"
                    autocomplete="off"
                    x-model="empPickerQuery"
                    x-on:input="empPickerIndex = 0"
                    x-on:keydown="empPickerKeys($event)"
                    placeholder="Employee code or name…"
                    aria-label="Search employees by code or name"
                    class="fi-input h-11 w-full rounded-lg border-gray-300 ps-9 text-base dark:bg-gray-800"
                >
            </div>
        </div>
        <div class="min-h-0 flex-1 overflow-y-auto py-1" role="listbox" aria-label="Employees">
            <template x-for="(employee, i) in empPickerMatches" :key="employee.id">
                <button
                    type="button"
                    role="option"
                    tabindex="-1"
                    :aria-selected="(i === empPickerIndex).toString()"
                    :data-emp-active="i === empPickerIndex ? '' : null"
                    x-on:mousedown.prevent
                    x-on:click="empPickerPick(employee)"
                    x-on:mouseenter="empPickerIndex = i"
                    class="flex w-full items-center gap-3 px-4 py-2 text-start text-sm"
                    :class="i === empPickerIndex ? 'bg-primary-50 dark:bg-primary-500/10' : ''"
                >
                    <span class="w-24 shrink-0 truncate font-mono text-xs text-gray-500 dark:text-gray-400" x-text="employee.id"></span>
                    <span class="min-w-0 flex-1 truncate font-medium text-gray-900 dark:text-gray-100" x-text="employee.name"></span>
                    <x-filament::icon
                        icon="heroicon-m-check"
                        class="h-4 w-4 shrink-0 text-primary-600"
                        x-show="selectedEmployeeIds.includes(employee.id)"
                    />
                </button>
            </template>
            <p x-show="empPickerMatches.length === 0" class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">No employee matches that code or name.</p>
        </div>
        <div class="flex gap-3 border-t border-gray-200 bg-gray-50 px-4 py-1.5 text-[11px] text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
            <span><kbd class="font-sans font-semibold">↑ ↓</kbd> choose</span>
            <span><kbd class="font-sans font-semibold">Enter</kbd> select / remove</span>
            <span><kbd class="font-sans font-semibold">Esc</kbd> close</span>
        </div>
    </div>
</div>
