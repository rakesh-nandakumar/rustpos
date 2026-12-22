{{--
    Edit employee: who made a sale whose invoice already exists. Opened from the
    Sale Complete screen (both layouts; Alt+E in keyboard billing). Only the
    employees change (Pos::updateSaleEmployees()), with their own selection
    (empEditIds), apart from the bill being built behind it.

    Above the sale-complete modal (z-70). A click in here is kept from the
    document (.stop), or that modal would take it as a click outside itself.
--}}
<div
    x-show="empEditOpen"
    x-cloak
    data-kb-dialog
    x-on:click.stop="if ($event.target === $el) closeEmpEdit()"
    class="fixed inset-0 z-[80] flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-sm"
>
    <div class="flex max-h-[85vh] w-full max-w-md flex-col rounded-xl bg-white p-5 shadow-xl dark:bg-gray-900" role="dialog" aria-modal="true" aria-label="Edit employee">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <h3 class="text-base font-semibold">Edit employee</h3>
                <p
                    class="truncate text-xs text-gray-500 dark:text-gray-400"
                    x-text="empEditSale
                        ? 'Sale ' + empEditSale.invoice_number + ' · ' + (empEditSale.customer || 'Walk-in')
                        : 'The sale just completed'"
                ></p>
            </div>
            <button type="button" x-on:click="closeEmpEdit()" class="shrink-0 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200" aria-label="Close">
                <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
            </button>
        </div>

        <p x-show="empEditLoading" class="py-6 text-center text-sm text-gray-500 dark:text-gray-400">Loading the employees…</p>

        <template x-if="empEditSale">
            <div class="mt-4 flex min-h-0 flex-1 flex-col gap-3">
                <div class="flex flex-wrap items-center gap-1.5">
                    <template x-for="id in empEditIds" :key="id">
                        <button
                            type="button"
                            x-on:mousedown.prevent
                            x-on:click="empEditToggle(id)"
                            :aria-label="'Remove ' + empEditName(id)"
                            class="inline-flex min-h-9 max-w-full items-center gap-1 rounded-full bg-primary-50 px-3 text-sm font-medium text-primary-700 hover:bg-primary-100 dark:bg-primary-500/10 dark:text-primary-300 dark:hover:bg-primary-500/20"
                        >
                            <span class="truncate" x-text="empEditName(id)"></span>
                            <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4 shrink-0" />
                        </button>
                    </template>
                    <p x-show="! empEditIds.length" class="py-1.5 text-sm text-gray-500 dark:text-gray-400">No employee selected. The sale will show as General.</p>
                </div>

                <input
                    data-emp-edit-search
                    data-scan-ignore
                    type="text"
                    autocomplete="off"
                    x-model="empEditQuery"
                    x-on:input="empEditIndex = String($event.target.value).trim() ? 0 : -1"
                    x-on:keydown="empEditKeys($event)"
                    placeholder="Employee code or name…"
                    aria-label="Search employees by code or name"
                    class="fi-input h-11 w-full rounded-lg border-gray-300 px-3 text-base dark:bg-gray-800"
                >

                <div class="min-h-0 flex-1 overflow-y-auto" role="listbox" aria-multiselectable="true" aria-label="Employees">
                    <template x-for="(employee, i) in empEditMatches" :key="employee.id">
                        <button
                            type="button"
                            role="option"
                            tabindex="-1"
                            :aria-selected="empEditIds.includes(employee.id).toString()"
                            :data-emp-edit-active="i === empEditIndex ? '' : null"
                            x-on:mousedown.prevent
                            x-on:click="empEditToggle(employee.id)"
                            class="flex min-h-11 w-full items-center gap-3 rounded-lg px-3 py-2 text-start text-sm hover:bg-gray-50 dark:hover:bg-white/5"
                            :class="i === empEditIndex ? 'bg-primary-50 dark:bg-primary-500/10' : ''"
                        >
                            <span class="w-16 shrink-0 truncate font-mono text-xs text-gray-500 dark:text-gray-400" x-text="employee.id"></span>
                            <span class="min-w-0 flex-1 truncate font-medium text-gray-900 dark:text-gray-100" x-text="employee.name"></span>
                            <x-filament::icon icon="heroicon-m-check" class="h-4 w-4 shrink-0 text-primary-600" x-show="empEditIds.includes(employee.id)" />
                        </button>
                    </template>
                    <p x-show="empEditMatches.length === 0" class="px-3 py-3 text-sm text-gray-500 dark:text-gray-400">No employee matches that code or name.</p>
                </div>
            </div>
        </template>

        <p x-show="empEditError" class="mt-3 text-sm font-medium text-red-600 dark:text-red-400" x-text="empEditError"></p>

        <div class="mt-5 flex justify-end gap-2">
            <x-filament::button color="gray" x-on:click="closeEmpEdit()">Close</x-filament::button>
            <x-filament::button
                data-kb-primary
                x-show="empEditSale"
                x-on:click="confirmEmpEdit()"
                x-bind:disabled="empEditBusy || ! empEditChanged"
            >
                <span x-text="empEditBusy ? 'Saving…' : 'Save employee'"></span>
            </x-filament::button>
        </div>
    </div>
</div>
