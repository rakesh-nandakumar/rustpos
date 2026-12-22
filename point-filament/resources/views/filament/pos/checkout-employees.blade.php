<section class="space-y-3 rounded-xl border border-gray-200 p-4 dark:border-white/10">
    <div class="flex items-center gap-2">
        <x-filament::icon icon="heroicon-m-user-group" class="h-5 w-5 text-green-600" />
        <span class="text-sm font-semibold">Employees who made this sale</span>
        <span class="ms-auto text-xs font-medium text-gray-500 dark:text-gray-400">Optional</span>
    </div>
    @include('filament.pos.employee-multiselect')
    <p class="text-xs text-gray-500 dark:text-gray-400">If selected, employees share the sale's 1 point equally.</p>
</section>
