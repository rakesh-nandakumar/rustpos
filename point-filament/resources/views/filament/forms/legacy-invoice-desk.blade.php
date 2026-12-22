{{--
    The legacy invoice's products, keyed in the way the POS keyboard bill and
    the GRN are: one row per product, and under the last row the entry box
    where the next item is scanned or typed. Beside the grid (below it on a
    narrower screen): what the invoice comes to, the bill's discounts, and
    what was already settled. Behaviour: resources/js/legacy-invoice-editor.js.
    Styled by the GRN desk's classes (resources/css/filament/app/grn-editor.css).

    One Alpine editor owns the grid and the side column, so every total follows
    what is typed with no request to the server; the rows, the discounts, the
    lump-sum total and the settled amount are the form's own state (entangled),
    validated again by CreateLegacyInvoice when the invoice is saved.

    Buttons take x-on:mousedown.prevent so a click never pulls the cursor out
    of the box it is in.
--}}
@php
    $statePath = $getStatePath();
    $sibling = fn (string $name): string => preg_replace('/[^.]+$/', $name, $statePath);
    $canDiscount ??= false;
    // #, product, qty, price, [discount], line total, row actions.
    $columnCount = $canDiscount ? 7 : 6;
    $watched = array_map($sibling, ['total', 'bill_discounts', 'settled_amount']);
@endphp
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div wire:ignore wire:key="legacy-desk-{{ $getId() }}" class="ld-layout" data-legacy-desk
        x-on:keydown="kbKeydown($event)" x-on:focusin="kbFocusIn($event)" x-on:keydown.window="kbPageKeydown($event)"
        x-data="window.VellixLegacyInvoiceEditor({
            items: $wire.$entangle(@js($statePath)),
            billDiscounts: $wire.$entangle(@js($sibling('bill_discounts'))),
            total: $wire.$entangle(@js($sibling('total'))),
            settled: $wire.$entangle(@js($sibling('settled_amount'))),
            branchPath: @js($sibling('branch_id')),
            currency: @js($currency),
            canDiscount: @js($canDiscount),
        })">

        <div class="grn-desk">
            {{-- What just happened, in one line — never a popup to dismiss. --}}
            <div class="gd-status">
                <p class="gd-notice" role="status" aria-live="polite">
                    <span class="gd-notice-error" x-show="lookupError" x-text="lookupError" x-cloak></span>
                    <span class="gd-notice-hint" x-show="!lookupError && pendingQty !== null" x-cloak>
                        Next item × <strong x-text="qty(pendingQty)"></strong> — scan or pick it. <kbd>Esc</kbd> cancels.
                    </span>
                    <span class="gd-notice-ok" x-show="!lookupError && pendingQty === null && scanNotice" x-text="scanNotice" x-cloak></span>
                    <span class="gd-notice-idle" x-show="!lookupError && pendingQty === null && !scanNotice" x-text="idleText()"></span>
                </p>
                <div class="gd-tools">
                    <button type="button" class="gd-tool" x-on:mousedown.prevent x-on:click="kbFocusSearch()" title="Scan or type the next item">Add item <kbd>F2</kbd></button>
                </div>
            </div>

            <div class="gd-scroll">
                <table class="gd-grid ld-grid">
                    <thead>
                        <tr>
                            <th scope="col" class="gd-col-num">#</th>
                            <th scope="col" class="gd-col-product" :class="activeField === 'product' && 'is-active'">Product</th>
                            <th scope="col" :class="activeField === 'quantity' && 'is-active'" title="How many were sold">Qty</th>
                            <th scope="col" :class="activeField === 'unit_price' && 'is-active'" title="The price of one unit on the paper invoice">Price</th>
                            @if ($canDiscount)
                                <th scope="col" :class="activeField === 'discount' && 'is-active'" title="Rs.: an amount off each unit. %: a share of the line. Press % in the box to switch.">Discount</th>
                            @endif
                            <th scope="col" class="gd-read" title="Quantity × price, less the line's discount">Line total</th>
                            <th scope="col" class="gd-col-actions"><span class="sr-only">Row actions</span></th>
                        </tr>
                    </thead>

                    <template x-for="(row, index) in rows()" :key="row.key">
                        <tbody :data-kb-row="row.key" :class="{ 'is-current': activeKey === row.key, 'is-last': activeKey === null && lastRowKey === row.key }">
                            <tr class="grn-main-row">
                                <td class="gd-num" x-text="index + 1"></td>
                                <td class="gd-product">
                                    <div class="ld-product">
                                        <span class="gd-product-name" x-text="productName(row.line)"></span>
                                        <span class="gd-product-meta">
                                            <span class="gd-code" x-show="product(row.line).sku" x-text="product(row.line).sku"></span>
                                            <span x-show="product(row.line).unit_label" x-text="product(row.line).unit_label"></span>
                                            <span class="gd-tag gd-tag-warn" x-show="rowIssue(row.line)" x-cloak>Needs attention</span>
                                        </span>
                                    </div>
                                </td>
                                <td class="gd-qty">
                                    <input class="gd-cell" type="text" inputmode="decimal" autocomplete="off" spellcheck="false"
                                        x-model="row.line.quantity" data-kb-field="quantity" :aria-label="'Quantity, row ' + (index + 1)">
                                </td>
                                <td class="gd-sell">
                                    <input class="gd-cell" type="text" inputmode="decimal" autocomplete="off" spellcheck="false" placeholder="Price"
                                        x-model="row.line.unit_price" data-kb-field="unit_price" :aria-label="'Price of one unit, row ' + (index + 1)"
                                        :class="blankPrice(row.line) && 'is-wrong'">
                                </td>
                                @if ($canDiscount)
                                    <td class="ld-discount-cell">
                                        <div class="ld-discount">
                                            <input class="gd-cell" type="text" inputmode="decimal" autocomplete="off" spellcheck="false" placeholder="0"
                                                x-model="row.line.discount_value" x-on:input="discountTyped(row.line)" data-kb-field="discount"
                                                :aria-label="'Discount, row ' + (index + 1) + ' — ' + (row.line.discount_type === 'percentage' ? 'a percentage of the line' : 'an amount off each unit')">
                                            <button type="button" tabindex="-1" class="ld-toggle" x-on:mousedown.prevent x-on:click="toggleLineType(row.line)"
                                                x-text="row.line.discount_type === 'percentage' ? '%' : 'Rs.'"
                                                :title="row.line.discount_type === 'percentage' ? 'A percentage of the line — click for an amount off each unit' : 'An amount off each unit — click for a percentage'"></button>
                                        </div>
                                        <small class="ld-caption" x-show="discountCaption(row.line)" x-text="discountCaption(row.line)" x-cloak></small>
                                    </td>
                                @endif
                                <td class="gd-read gd-total">
                                    <span x-text="num(linePart(row.line).line_total)"></span>
                                    <small class="ld-struck" x-show="linePart(row.line).discount_amount > 0" x-text="num(linePart(row.line).gross_total)" x-cloak></small>
                                </td>
                                <td class="gd-actions">
                                    <button type="button" class="gd-icon gd-remove" tabindex="-1" x-on:mousedown.prevent x-on:click="removeRow(row.key)"
                                        :aria-label="'Remove row ' + (index + 1)" title="Remove — Ctrl+Del (Ctrl+Z brings it back)">
                                        <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z"/></svg>
                                    </button>
                                </td>
                            </tr>
                            <tr x-show="rowIssue(row.line)" x-cloak class="grn-warning-row">
                                <td></td>
                                <td colspan="{{ $columnCount - 1 }}" x-text="rowIssue(row.line)" role="status"></td>
                            </tr>
                        </tbody>
                    </template>

                    {{-- The entry row: under the last row, and stuck to the foot of a long invoice. --}}
                    <tbody class="gd-entry">
                        <tr>
                            <td class="gd-num">
                                <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10.75 4.75a.75.75 0 0 0-1.5 0v4.5h-4.5a.75.75 0 0 0 0 1.5h4.5v4.5a.75.75 0 0 0 1.5 0v-4.5h4.5a.75.75 0 0 0 0-1.5h-4.5v-4.5Z"/></svg>
                            </td>
                            <td colspan="{{ $columnCount - 1 }}">
                                <div class="gd-entry-box" x-ref="entryBox"
                                    x-on:scroll.window.capture="pickerOpen && placeResults()" x-on:resize.window="pickerOpen && placeResults()">
                                    <span class="gd-mult" x-show="pendingQty !== null" x-text="qty(pendingQty) + ' ×'" x-cloak></span>
                                    <input id="legacy-product-search" x-ref="productSearch" type="search" x-model="search" data-scan-ignore
                                        placeholder="Scan a barcode, or type a name, SKU or code…" autocomplete="off" spellcheck="false" role="combobox"
                                        aria-label="Add an item: scan, or search by name, SKU or barcode" aria-controls="legacy-product-results"
                                        :aria-expanded="pickerOpen && search.trim() !== ''"
                                        x-on:input.debounce.80ms="searchProducts()"
                                        x-on:keydown="kbEntryKeys($event)">
                                </div>
                                <div id="legacy-product-results" class="gd-results" role="listbox" :style="resultsStyle"
                                    x-show="pickerOpen && search.trim() !== ''" x-cloak
                                    x-on:click.outside="pickerOpen = false">
                                    <p x-show="searching">Loading products…</p>
                                    <p x-show="!searching && results.length === 0">Nothing matches. Check the code, or try part of the name.</p>
                                    <template x-for="(product, resultIndex) in results" :key="product.id">
                                        <button type="button" role="option" :aria-selected="highlighted === resultIndex" tabindex="-1"
                                            :class="{ 'is-highlighted': highlighted === resultIndex }" x-on:mousedown.prevent
                                            x-on:mousemove="highlighted = resultIndex"
                                            x-on:click="pick(product.id)">
                                            <span class="gd-result-name" x-text="product.name"></span>
                                            <span class="gd-result-meta" x-text="[product.sku, product.barcode !== product.sku ? product.barcode : null, product.unit_label].filter(Boolean).join(' · ')"></span>
                                        </button>
                                    </template>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="gd-foot">
                <span><strong x-text="rows().length"></strong> <span x-text="rows().length === 1 ? 'line' : 'lines'"></span> · <strong x-text="qty(units())"></strong> units</span>
                <span class="gd-foot-total ld-problems" x-show="problems() > 0" x-cloak><strong x-text="problems()"></strong> <span x-text="problems() === 1 ? 'thing to fix' : 'things to fix'"></span></span>
                <span class="gd-foot-keys">
                    <kbd>Enter</kbd> next box · <kbd>↑</kbd><kbd>↓</kbd> rows · <kbd>←</kbd><kbd>→</kbd> boxes · <kbd>Esc</kbd> undo typing
                    · <kbd>6*</kbd> six of the next · <kbd>+</kbd><kbd>−</kbd> last row's quantity
                    @if ($canDiscount)· <kbd>%</kbd> percentage discount · <kbd>F6</kbd> bill discount @endif
                    · <kbd>F8</kbd> paid · <kbd>Ctrl</kbd>+<kbd>Del</kbd> remove · <kbd>Ctrl</kbd>+<kbd>S</kbd> save
                </span>
            </div>
        </div>

        {{-- ── Beside the grid: what the invoice comes to ── --}}
        <aside class="grn-summary ld-summary" aria-label="Invoice totals, discounts and payment">
            <div class="gs-body">
                <div class="gs-hero" aria-live="polite">
                    <span class="gs-hero-label">Invoice total</span>
                    <strong class="gs-hero-value" x-text="money(calc().net_total)"></strong>
                    <span class="gs-hero-meta" x-text="rows().length ? rows().length + (rows().length === 1 ? ' line · ' : ' lines · ') + qty(units()) + ' units' : 'No items — the total is entered below'"></span>
                </div>

                <dl class="gs-lines">
                    <div><dt x-text="rows().length ? 'Goods' : 'Entered total'"></dt><dd x-text="money(calc().subtotal)"></dd></div>
                    <div x-show="calc().line_discount_total > 0" x-cloak><dt>Line discounts</dt><dd x-text="'−' + money(calc().line_discount_total)"></dd></div>
                    <template x-for="applied in calc().bill_discounts" :key="applied.index">
                        <div><dt x-text="applied.label || ('Discount ' + (applied.index + 1))"></dt><dd x-text="'−' + money(applied.amount)"></dd></div>
                    </template>
                </dl>

                {{-- A paper invoice nobody itemised: its total stands alone. --}}
                <section class="gs-section" x-show="rows().length === 0" x-cloak>
                    <div class="gs-section-head"><h3>Invoice total</h3></div>
                    <label class="ld-field">
                        <span>The paper has no list of items? Type what it came to.</span>
                        <input type="text" inputmode="decimal" autocomplete="off" spellcheck="false" placeholder="0.00" x-model="total"
                            x-on:keydown="amountKeys($event)" aria-label="Invoice total, for a paper with no item list">
                    </label>
                </section>

                @if ($canDiscount)
                    <section class="gs-section">
                        <div class="gs-section-head">
                            <h3>Bill discounts</h3>
                            <button type="button" class="gs-add" x-on:mousedown.prevent x-on:click="addBill()">+ Add <kbd>F6</kbd></button>
                        </div>
                        <p class="gs-note" x-show="billList().length === 0">Off the whole bill, after the line discounts: a trade discount, a cash discount… Add as many as the paper shows, in the order they were taken off.</p>
                        <div class="gd-discounts">
                            <template x-for="(discount, discountIndex) in billList()" :key="discountIndex">
                                <div class="gd-discount" data-ld-bill-row :data-ld-index="discountIndex">
                                    <div class="gd-discount-fields">
                                        <div class="gd-discount-value">
                                            <input type="text" inputmode="decimal" autocomplete="off" spellcheck="false" data-ld-step="value" x-model="discount.value"
                                                placeholder="Amount" aria-label="Discount — press % for a percentage"
                                                :title="discount.type === 'percentage' ? 'A percentage of what is left' : 'An amount, in rupees'">
                                            <button type="button" tabindex="-1" class="gd-unit-toggle" x-on:mousedown.prevent x-on:click="toggleBillType(discount)"
                                                x-text="discount.type === 'percentage' ? '%' : 'Rs.'" title="Rupees or a percentage (the % key does the same)"></button>
                                        </div>
                                        <input type="text" maxlength="100" data-ld-step="label" placeholder="What for (optional)" x-model="discount.label" aria-label="What the discount was for">
                                    </div>
                                    <div class="gd-discount-foot">
                                        <span :class="billIssue(discountIndex) && 'ld-bad'" x-text="billIssue(discountIndex) || (billAmount(discountIndex) > 0 ? '−' + money(billAmount(discountIndex)) : 'Enter the amount')"></span>
                                        <span class="gd-discount-actions">
                                            <button type="button" tabindex="-1" class="gd-icon" x-show="billList().length > 1" :disabled="discountIndex === 0" x-on:mousedown.prevent x-on:click="moveBill(discountIndex, -1)" aria-label="Move up" title="Move up — Alt+↑">↑</button>
                                            <button type="button" tabindex="-1" class="gd-icon" x-show="billList().length > 1" :disabled="discountIndex === billList().length - 1" x-on:mousedown.prevent x-on:click="moveBill(discountIndex, 1)" aria-label="Move down" title="Move down — Alt+↓">↓</button>
                                            <button type="button" tabindex="-1" class="gd-icon gd-remove" x-on:mousedown.prevent x-on:click="removeBill(discountIndex)" aria-label="Remove discount" title="Remove — Ctrl+Del">×</button>
                                        </span>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </section>
                @endif

                <section class="gs-section">
                    <div class="gs-section-head"><h3>Already paid</h3><kbd>F8</kbd></div>
                    <label class="ld-field">
                        <span>Settled before this invoice was entered</span>
                        <input x-ref="settled" type="text" inputmode="decimal" autocomplete="off" spellcheck="false" placeholder="0.00" x-model="settled"
                            x-on:keydown="amountKeys($event)" aria-label="Amount already settled">
                    </label>
                    <p class="gs-error" x-show="settledIssue()" x-text="settledIssue()" role="alert" x-cloak></p>
                    <dl class="gs-lines">
                        <div class="ld-balance"><dt>Balance still due</dt><dd x-text="money(balance())"></dd></div>
                    </dl>
                </section>
            </div>
        </aside>
    </div>

    {{-- The server's own refusals after a save: the totals and the discounts, and anything under a row. The row-level refusals on the grid's own key are shown by Filament's field wrapper. --}}
    @foreach (collect($errors->getMessages())->filter(fn ($messages, $key) => str_starts_with($key, $statePath.'.') || collect($watched)->contains(fn ($path) => $key === $path || str_starts_with($key, $path.'.')))->flatten()->unique() as $message)
        <p class="gd-error" role="alert">{{ $message }}</p>
    @endforeach
</x-dynamic-component>
