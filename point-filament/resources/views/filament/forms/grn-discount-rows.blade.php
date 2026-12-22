{{--
    A GRN's discounts, one compact row each: a line's (in its details, inside
    the goods grid) or the bill's (in the side column). The order matters —
    each comes off what the ones above it leave — so they can be moved.

    Keyed in like the till's payments (grn-editor.js, kbListKeys): the
    amount first — "10" is rupees, % switches to a percentage — then Enter to
    the description, and Enter again starts the next discount. Enter on a new
    one left empty finishes. Ctrl+Del removes one, Alt+↑ ↓ moves it.

    $lineDiscounts: a line's, which can be per unit or for the whole line;
    a bill's can instead have minimum conditions.
    $scope: how the surrounding Alpine scope reaches the editor — '' inside
    the grid, 'ed.' in the side column (grn-summary.blade.php).
    discountTarget (Alpine): the row key, or null for the bill.
--}}
@php($e = $scope ?? '')
<div class="gd-discounts">
    <template x-for="(discount, discountIndex) in {{ $e }}discountsFor(discountTarget)" :key="discount._key || discountIndex">
        <div class="gd-discount" data-grn-list-row data-grn-list="{{ $lineDiscounts ? 'line' : 'bill' }}"
            @if ($lineDiscounts) :data-grn-owner="discountTarget" @endif :data-grn-index="discountIndex">
            <div class="gd-discount-fields">
                <div class="gd-discount-value">
                    <input type="text" inputmode="decimal" autocomplete="off" data-grn-step="value" x-model="discount.value"
                        placeholder="Amount" aria-label="Discount (type % for a percentage)" title="% switches between rupees and a percentage">
                    <button type="button" tabindex="-1" class="gd-unit-toggle" x-on:mousedown.prevent
                        x-on:click="discount.type = discount.type === 'percentage' ? 'fixed' : 'percentage'"
                        x-text="discount.type === 'percentage' ? '%' : 'Rs.'" title="Rupees or a percentage (% key)"></button>
                </div>
                @if ($lineDiscounts)
                    <select x-model="discount.scope" aria-label="Apply to" title="Off the whole line, or off every charged unit">
                        <option value="line">Whole line</option><option value="unit">Each unit</option>
                    </select>
                @endif
                <input type="text" maxlength="100" data-grn-step="label" placeholder="{{ $lineDiscounts ? 'What for (optional)' : 'Cash payment, volume… (optional)' }}"
                    x-model="discount.label" aria-label="Description">
            </div>
            @unless ($lineDiscounts)
                <details class="gd-conditions" :open="discount.minimum_amount != null || discount.minimum_quantity != null">
                    <summary>Only above a minimum…</summary>
                    <div class="gd-discount-fields">
                        <label>Subtotal (Rs.)<input type="text" inputmode="decimal" placeholder="No minimum" x-model="discount.minimum_amount"></label>
                        <label>Units received<input type="text" inputmode="decimal" placeholder="No minimum" x-model="discount.minimum_quantity"></label>
                    </div>
                </details>
            @endunless
            <div class="gd-discount-foot">
                <span x-text="{{ $e }}discountAmount(discountTarget, discountIndex)?.eligible === false ? 'Minimum not met' : '−' + {{ $e }}money({{ $e }}discountAmount(discountTarget, discountIndex)?.amount)"></span>
                <span class="gd-discount-actions">
                    <button type="button" tabindex="-1" class="gd-icon" x-show="{{ $e }}discountsFor(discountTarget).length > 1" :disabled="discountIndex === 0" x-on:click="{{ $e }}moveDiscount(discountTarget, discountIndex, -1)" aria-label="Move up" title="Move up — Alt+↑">↑</button>
                    <button type="button" tabindex="-1" class="gd-icon" x-show="{{ $e }}discountsFor(discountTarget).length > 1" :disabled="discountIndex === {{ $e }}discountsFor(discountTarget).length - 1" x-on:click="{{ $e }}moveDiscount(discountTarget, discountIndex, 1)" aria-label="Move down" title="Move down — Alt+↓">↓</button>
                    <button type="button" tabindex="-1" class="gd-icon gd-remove" x-on:click="{{ $e }}removeDiscount(discountTarget, discountIndex)" aria-label="Remove discount" title="Remove — Ctrl+Del">×</button>
                </span>
            </div>
        </div>
    </template>
</div>
