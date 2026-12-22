<div x-data="{ employeePickerOpen: false, employeeSearch: '' }"
    x-on:click.outside="employeePickerOpen = false"
    x-on:keydown.escape.stop.prevent="employeePickerOpen = false; $refs.employeeToggle.focus()"
    class="space-y-2">
    <button type="button" x-ref="employeeToggle"
        x-on:click="employeePickerOpen = ! employeePickerOpen; if (employeePickerOpen) { employeeSearch = ''; $nextTick(() => $refs.employeeSearch.focus()) }"
        :aria-expanded="employeePickerOpen.toString()" aria-label="Select employees who made this sale"
        class="fi-input flex min-h-11 w-full items-center justify-between gap-2 rounded-lg border border-gray-300 px-3 py-2 text-start text-sm dark:border-white/10 dark:bg-gray-800">
        <span class="min-w-0 truncate" x-text="selectedEmployeeNames || 'Select employees'"></span>
        <x-filament::icon icon="heroicon-m-chevron-down" class="h-4 w-4 shrink-0 text-gray-500" />
    </button>

    <div x-show="employeePickerOpen" x-cloak class="rounded-lg border border-gray-200 bg-white p-2 dark:border-white/10 dark:bg-gray-800">
        <input type="search" x-ref="employeeSearch" x-model="employeeSearch" autocomplete="off"
            placeholder="Search name or employee ID" aria-label="Search employees"
            class="fi-input mb-2 w-full rounded-lg border-gray-300 px-3 py-2 text-sm dark:bg-gray-900">
        <div class="max-h-44 space-y-1 overflow-y-auto" role="group" aria-label="Employees">
            <template x-for="employee in filteredEmployees(employeeSearch)" :key="employee.id">
                <button type="button" x-on:click="toggleEmployeeSelection(employee.id)"
                    :aria-pressed="selectedEmployeeIds.includes(employee.id).toString()"
                    class="flex min-h-10 w-full items-center gap-2 rounded-lg px-2 text-start text-sm hover:bg-gray-100 dark:hover:bg-white/10">
                    <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded border"
                        :class="selectedEmployeeIds.includes(employee.id) ? 'border-primary-600 bg-primary-600 text-white' : 'border-gray-300 dark:border-gray-500'">
                        <x-filament::icon x-show="selectedEmployeeIds.includes(employee.id)" icon="heroicon-m-check" class="h-4 w-4" />
                    </span>
                    <span class="min-w-0 flex-1 truncate" x-text="employee.name"></span>
                    <span class="shrink-0 font-mono text-xs text-gray-500" x-text="employee.id"></span>
                </button>
            </template>
            <p x-show="filteredEmployees(employeeSearch).length === 0" class="px-2 py-2 text-xs text-gray-500 dark:text-gray-400"
                x-text="employees.length ? 'No matching employees.' : 'No active employees available.'"></p>
        </div>
    </div>

    <div x-show="selectedEmployeeIds.length" x-cloak class="flex flex-wrap gap-1.5">
        <template x-for="id in selectedEmployeeIds" :key="id">
            <button type="button" x-on:click="toggleEmployeeSelection(id)"
                :aria-label="'Remove ' + employeeLabel(id)"
                class="inline-flex min-h-8 max-w-full items-center gap-1 rounded-full bg-primary-50 px-2.5 py-1 text-xs font-medium text-primary-700 hover:bg-primary-100 dark:bg-primary-500/10 dark:text-primary-300 dark:hover:bg-primary-500/20">
                <span class="truncate" x-text="employeeLabel(id)"></span>
                <x-filament::icon icon="heroicon-m-x-mark" class="h-3.5 w-3.5 shrink-0" />
            </button>
        </template>
    </div>
</div>
