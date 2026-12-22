{{--
    The touch checkout sheet's order notes. Where it sits depends on the sheet's
    shape: with the checkout keypad it closes the left-hand column, under what is
    being paid for; without it the sheet is one column and the notes come after
    the payment, as they always used to. See the checkout sheet in
    resources/views/filament/pages/pos.blade.php.
--}}
<section class="space-y-2 rounded-xl border border-gray-200 p-4 dark:border-white/10">
    <label class="text-xs font-medium tracking-wide text-gray-500 uppercase dark:text-gray-400">Order Notes (optional)</label>
    <textarea
        x-model="orderNotes"
        rows="2"
        placeholder="Add a note to this sale…"
        class="fi-input w-full resize-none rounded-lg border-gray-300 text-sm dark:bg-gray-800"
    ></textarea>
</section>
