{{--
    A cart line's serial numbers as chips, for the POS terminal's touch layout
    (both the card and the table view of the cart). Rendered inside the cart's
    `x-for="line in cart"`.

    This used to be a <select multiple>. On a Windows touchscreen that control
    cannot pick more than one serial at all — adding to the selection needs
    Ctrl held down, and every tap replaces it — so a line of two serial-tracked
    units could not be completed by touch. A chip is one tap on, one tap off.
    Once the line has as many serials as units, the rest stand aside rather
    than silently replacing one already chosen (the keyboard layout's
    kbToggleSerial() refuses the same way).
--}}
<div class="mt-2 space-y-1.5 rounded-lg border border-gray-200 bg-gray-100/60 p-2 text-xs dark:border-white/10 dark:bg-white/5">
    <div :class="line.serial_ids.length === line.quantity ? 'text-gray-500 dark:text-gray-400' : 'font-medium text-amber-600'" x-text="serialLabel(line)"></div>
    <div class="flex max-h-40 flex-wrap gap-1.5 overflow-y-auto">
        <template x-for="serial in serialsFor(line)" :key="serial.id">
            <button
                type="button"
                x-on:click="toggleLineSerial(line, serial.id)"
                :disabled="! line.serial_ids.includes(serial.id) && line.serial_ids.length >= Math.max(1, Math.round(line.quantity))"
                :aria-pressed="line.serial_ids.includes(serial.id).toString()"
                :class="line.serial_ids.includes(serial.id)
                    ? 'border-primary-600 bg-primary-600 text-white'
                    : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5'"
                class="inline-flex h-10 items-center gap-1 rounded-lg border px-3 font-mono text-xs font-semibold transition-colors disabled:opacity-40"
            >
                <x-filament::icon x-show="line.serial_ids.includes(serial.id)" icon="heroicon-m-check" class="h-4 w-4" />
                <span x-text="serial.serial_number"></span>
            </button>
        </template>
    </div>
</div>
