{{--
    The body of a discount popover (a cart line's, or the invoice's), for the
    POS terminal's touch layout. Rendered inside an element carrying
    `x-data="discountPopover({...})"` — see that component in
    resources/views/filament/pages/pos.blade.php — whose draftType,
    draftValue, hasDiscount, apply() and clear() it binds to.

    A mouse gets this popover. A finger never sees it: discountPopover's
    toggle() opens the full-size on-screen keypad instead (openPad()), with
    the same Rs. / % choice on it.

    Blade data:
      $heading  — the popover's title
      $note     — optional line of help under it
      $position — the placement utilities (which side, above or below)
--}}
<div x-show="open" x-cloak class="absolute {{ $position }} z-30 w-72 space-y-3 rounded-xl border border-gray-200 bg-white p-3 text-start shadow-lg dark:border-white/10 dark:bg-gray-900">
    <div class="text-sm font-semibold">{{ $heading }}</div>
    @if (filled($note ?? null))
        <p class="text-xs leading-snug text-gray-400 dark:text-gray-500">{{ $note }}</p>
    @endif
    <p x-show="limitText" x-text="limitText" class="text-xs leading-snug text-amber-700 dark:text-amber-400"></p>
    <div class="flex gap-2">
        <div class="flex shrink-0 overflow-hidden rounded-lg border border-gray-300 dark:border-white/10">
            <button
                type="button"
                x-on:click="draftType = 'fixed'"
                class="h-11 w-12 text-sm font-semibold"
                :class="draftType === 'fixed' ? 'bg-primary-600 text-white' : 'bg-white text-gray-500 hover:bg-gray-100 dark:bg-gray-800 dark:hover:bg-white/10'"
            >Rs.</button>
            <button
                type="button"
                x-on:click="draftType = 'percentage'"
                class="h-11 w-12 text-sm font-semibold"
                :class="draftType === 'percentage' ? 'bg-primary-600 text-white' : 'bg-white text-gray-500 hover:bg-gray-100 dark:bg-gray-800 dark:hover:bg-white/10'"
            >%</button>
        </div>
        <input
            type="number" min="0" x-model="draftValue"
            x-on:keydown.enter="apply"
            class="fi-input h-11 min-w-0 flex-1 rounded-lg border-gray-300 text-base tabular-nums dark:bg-gray-800"
            placeholder="0.00"
        >
    </div>
    <div class="flex justify-end gap-2">
        <template x-if="hasDiscount">
            <button type="button" x-on:click="clear()" class="h-10 rounded-lg px-3 text-sm font-medium text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/10">Remove</button>
        </template>
        <button type="button" x-on:click="apply" class="h-10 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-500">Apply</button>
    </div>
</div>
