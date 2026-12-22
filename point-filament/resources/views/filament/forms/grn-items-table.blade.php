{{--
    The GRN goods grid, keyed in the way the POS keyboard bill is: one row
    per product, and under the last row the entry box where the next item is
    scanned or typed. Behaviour: resources/js/grn-editor.js ("Keyboard
    entry"); the side column's totals, bill discounts and expenses are
    grn-summary.blade.php, drawn from this same editor.

    One view for both ways of costing (Master Control → Inventory):
    calculated costs show the Supplier Price, the Cost Price worked out from
    it and the three price levels; entered costs show the Cost Price as typed
    and, with Last Prices on, the Last Price and the discount it leaves.

    Buttons take x-on:mousedown.prevent so a click never pulls the cursor
    out of the cell it is in.
--}}
@php
    $statePath = $getStatePath();
    $sibling = fn (string $name): string => preg_replace('/[^.]+$/', $name, $statePath);
    $calculated ??= true;
    $lastPrices = ! $calculated && ($lastPrices ?? false);
    // The typing cells, in the order Enter goes through them.
    $kbFields = array_values(array_filter([
        ['field' => 'quantity', 'label' => 'Qty'],
        $costsEnabled ? ['field' => 'free_quantity', 'label' => 'Free'] : null,
        $costsEnabled ? ['field' => 'unit_cost', 'label' => $calculated ? 'Supplier Price' : 'Cost Price'] : null,
        $calculated ? ['field' => 'min_sale_price', 'label' => 'Min. Price'] : null,
        $calculated ? ['field' => 'discount_limit_price', 'label' => 'Cashier Limit'] : null,
        ['field' => 'sale_price', 'label' => 'Selling Price'],
        $lastPrices ? ['field' => 'discount_limit_price', 'label' => 'Last Price'] : null,
        $lastPrices ? ['field' => 'max_discount', 'label' => 'Max. Discount'] : null,
    ]));
    // #, product, the typing cells, the Cost Price and line total read-outs, row actions.
    $columnCount = 2 + count($kbFields) + ($costsEnabled && $calculated ? 1 : 0) + ($costsEnabled ? 1 : 0) + 1;
    $locked = "!isPriceFieldUnlocked()";
@endphp
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div wire:ignore wire:key="grn-editor-{{ $getId() }}" class="grn-desk" data-grn-desk
        x-on:keydown="kbKeydown($event)" x-on:focusin="kbFocusIn($event)"
        x-data="window.VellixGrnEditor({
            items: $wire.$entangle(@js($statePath)),
            billDiscounts: $wire.$entangle(@js($sibling('discounts'))),
            freeGoods: $wire.$entangle(@js($sibling('free_goods_allocation'))),
            expenses: $wire.$entangle(@js($sibling('expenses'))),
            supplierAdjustment: $wire.$entangle(@js($sibling('supplier_adjustment_amount'))),
            paymentAmount: $wire.$entangle(@js($sibling('payment_amount'))),
            paymentAllocations: $wire.$entangle(@js($sibling('payment_allocations'))),
            prnCredits: $wire.$entangle(@js($sibling('prn_credit_details'))),
            paymentType: $wire.$entangle(@js($sibling('payment_type'))),
            branchPath: @js($sibling('branch_id')),
            supplierPath: @js($sibling('supplier_id')),
            filterSupplierPath: @js($sibling('filter_supplier_id')),
            filterPaths: {
                department_id: @js($sibling('filter_department_id')),
                main_category_id: @js($sibling('filter_main_category_id')),
                sub_category_id: @js($sibling('filter_sub_category_id')),
            },
            costsEnabled: @js($costsEnabled),
            cashierShare: @js($cashierShare),
            showBarcodeModal: false,
            selectedBarcodes: [],
            barcodeQuantityMode: 'grn',
            barcodeFixedCopies: 1,
            barcodeSize: '38x25',
            barcodeShowPrice: true,
            hasApprovalPasswordAccess: @js($hasApprovalPasswordAccess ?? false),
            kbFields: @js($kbFields),
        })">

        {{-- What just happened, in one line — never a popup to dismiss. --}}
        <div class="gd-status">
            <p class="gd-notice" role="status" aria-live="polite">
                <span class="gd-notice-error" x-show="lookupError" x-text="lookupError" x-cloak></span>
                <span class="gd-notice-hint" x-show="!lookupError && pendingQty !== null" x-cloak>
                    Next item × <strong x-text="quantityText(pendingQty)"></strong> — scan or pick it. <kbd>Esc</kbd> cancels.
                </span>
                <span class="gd-notice-ok" x-show="!lookupError && pendingQty === null && scanNotice" x-text="scanNotice" x-cloak></span>
                <span class="gd-notice-idle" x-show="!lookupError && pendingQty === null && !scanNotice" x-text="idleText()"></span>
            </p>
            <div class="gd-tools">
                <details class="gd-stops">
                    <summary title="The cells Enter stops at on a row, in order">Enter: <strong x-text="stopsText()"></strong></summary>
                    <div class="gd-stops-list">
                        <template x-for="entry in kbFields" :key="entry.field">
                            <label>
                                <input type="checkbox" :checked="isStop(entry.field)" :disabled="entry.field === 'quantity'" x-on:change="toggleStop(entry.field)">
                                <span x-text="entry.label"></span>
                            </label>
                        </template>
                        <p>Kept in this browser. Dated and serial-numbered products also stop at their expiry date and serial numbers.</p>
                    </div>
                </details>
                <button type="button" class="gd-tool" x-on:mousedown.prevent x-on:click="openLabels()" title="Print barcode labels for these goods">Labels <kbd>F9</kbd></button>
                <button type="button" class="gd-tool" x-on:mousedown.prevent x-on:click="helpOpen = true" title="Every key on this page">Keys <kbd>F1</kbd></button>
            </div>
        </div>

        <div class="gd-scroll">
            <table class="gd-grid">
                <thead>
                    <tr>
                        <th scope="col" class="gd-col-num">#</th>
                        <th scope="col" class="gd-col-product" :class="activeField === 'product' && 'is-active'">Product</th>
                        <th scope="col" :class="activeField === 'quantity' && 'is-active'" title="The quantity you pay for. Free units are not counted here{{ $costsEnabled ? ': enter them under Free' : '' }}">Qty</th>
                        @if ($costsEnabled)
                            <th scope="col" :class="activeField === 'free_quantity' && 'is-active'" title="Free units, on top of the quantity">Free</th>
                            <th scope="col" :class="activeField === 'unit_cost' && 'is-active'"
                                title="{{ $calculated ? 'What the supplier charges per unit, before any discount' : 'Price per charged unit, before supplier discounts' }}">{{ $calculated ? 'Supplier Price' : 'Cost Price' }}</th>
                            @if ($calculated)
                                <th scope="col" class="gd-read" title="What each unit received really costs, after every discount and the free goods">Cost Price</th>
                            @endif
                        @endif
                        @if ($calculated)
                            <th scope="col" :class="activeField === 'min_sale_price' && 'is-active'" title="The lowest price this can be sold at, even with a discount authorization code. Blank: the Cost Price + the product's markup">Min. Price</th>
                            <th scope="col" :class="activeField === 'discount_limit_price' && 'is-active'" title="The lowest price a cashier may give without a discount authorization code">Cashier Limit</th>
                        @endif
                        <th scope="col" :class="activeField === 'sale_price' && 'is-active'" title="What each unit sells for">Selling Price</th>
                        @if ($lastPrices)
                            <th scope="col" :class="activeField === 'discount_limit_price' && 'is-active'" title="The lowest price a cashier may sell at without an approval password. Blank: the selling price, so no discount without one.">Last Price</th>
                            <th scope="col" :class="activeField === 'max_discount' && 'is-active'" title="The same, as the discount it leaves off the selling price">Max. Disc.</th>
                        @endif
                        @if ($costsEnabled)
                            <th scope="col" class="gd-read" title="What the line comes to after its discounts and its share of the bill's">Line Total</th>
                        @endif
                        <th scope="col" class="gd-col-actions"><span class="sr-only">Row actions</span></th>
                    </tr>
                </thead>

                <template x-for="(row, index) in rows()" :key="row.key">
                    <tbody :data-kb-row="row.key" :class="{ 'is-current': activeKey === row.key, 'is-last': activeKey === null && lastRowKey === row.key }">
                        <tr class="grn-main-row">
                            <td class="gd-num" x-text="index + 1"></td>
                            <td class="gd-product">
                                @include('filament.forms.grn-row-product-search')
                                <button type="button" class="gd-product-btn" data-kb-field="product" x-show="rowSearchKey !== row.key"
                                    x-on:click="searchInRow(row.key)" :title="'Change the product — Enter, or type its name'">
                                    <span class="gd-product-name" x-text="productName(row.line)"></span>
                                    <span class="gd-product-meta">
                                        <span class="gd-code" x-show="product(row.line).sku" x-text="product(row.line).sku"></span>
                                        <span class="gd-tag gd-tag-info" x-show="product(row.line).from_list" x-cloak>Price list</span>
                                        <template x-for="badge in rowBadges(row)" :key="badge.text">
                                            <span class="gd-tag" :class="'gd-tag-' + badge.tone" x-text="badge.text"></span>
                                        </template>
                                    </span>
                                </button>
                            </td>
                            <td class="gd-qty">
                                <input class="gd-cell" type="text" inputmode="decimal" autocomplete="off" spellcheck="false" data-kb-numeric
                                    x-model="row.line.quantity" data-kb-field="quantity" :aria-label="'Quantity, row ' + (index + 1)">
                                <span class="gd-unit" x-text="product(row.line).unit_label"></span>
                            </td>
                            @if ($costsEnabled)
                                <td>
                                    <input class="gd-cell" type="text" inputmode="decimal" autocomplete="off" spellcheck="false" data-kb-numeric placeholder="0"
                                        x-model="row.line.free_quantity" data-kb-field="free_quantity" :aria-label="'Free quantity, row ' + (index + 1)">
                                </td>
                                <td>
                                    <input class="gd-cell" type="text" inputmode="decimal" autocomplete="off" spellcheck="false" data-kb-numeric placeholder="Unknown"
                                        x-model="row.line.unit_cost" data-kb-field="unit_cost" :aria-label="'{{ $calculated ? 'Supplier Price' : 'Cost Price' }}, row ' + (index + 1)"
                                        :data-price-field="row.key + '-unit_cost'" x-on:dblclick="requestPriceEdit(row.key + '-unit_cost')"
                                        :readonly="{{ $locked }}" :class="{{ $locked }} && 'is-locked'">
                                </td>
                                @if ($calculated)
                                    <td class="gd-read gd-cost">
                                        <span x-text="unitMoney(linePricing(row.key).effective_unit_cost)"></span>
                                        <button type="button" class="gd-info" tabindex="-1" data-grn-cost-btn x-show="breakdown(row.key).length"
                                            :class="costInfoKey === row.key && 'is-on'" x-on:mousedown.prevent
                                            x-on:click="toggleCostInfo(row.key, $el)" :aria-expanded="costInfoKey === row.key"
                                            :aria-label="'How the Cost Price is worked out, row ' + (index + 1)" title="How it is worked out — i">i</button>
                                    </td>
                                @endif
                            @endif
                            @if ($calculated)
                                <td>
                                    <input class="gd-cell" type="text" inputmode="decimal" autocomplete="off" spellcheck="false" data-kb-numeric
                                        x-model="row.line.min_sale_price" data-kb-field="min_sale_price"
                                        :placeholder="calculatedMinimum(row) ?? 'None'" :title="'Blank: ' + minimumSource(row, true)"
                                        :aria-label="'Minimum Selling Price, row ' + (index + 1)">
                                </td>
                                <td>
                                    <input class="gd-cell" type="text" inputmode="decimal" autocomplete="off" spellcheck="false" data-kb-numeric
                                        x-model="row.line.discount_limit_price" data-kb-field="discount_limit_price"
                                        :placeholder="levelsFor(row).limit ?? 'None'" :aria-label="'Cashier Discount Limit, row ' + (index + 1)">
                                </td>
                            @endif
                            <td class="gd-sell">
                                <input class="gd-cell" type="text" inputmode="decimal" autocomplete="off" spellcheck="false" data-kb-numeric placeholder="Required"
                                    x-model="row.line.sale_price" data-kb-field="sale_price" :aria-label="'Selling Price, row ' + (index + 1)"
                                    :data-price-field="row.key + '-sale_price'" x-on:dblclick="requestPriceEdit(row.key + '-sale_price')"
                                    :readonly="{{ $locked }}" :class="{{ $locked }} && 'is-locked'">
                                @if ($calculated && $costsEnabled)
                                    <span class="gd-margin" x-show="marginFor(row) !== null" x-text="(marginFor(row) ?? 0).toFixed(1) + '%'" :class="marginFor(row) < 0 && 'is-negative'" title="Margin on the Cost Price"></span>
                                @endif
                            </td>
                            @if ($lastPrices)
                                <td>
                                    <input class="gd-cell" type="text" inputmode="decimal" autocomplete="off" spellcheck="false" data-kb-numeric
                                        x-model="row.line.discount_limit_price" data-kb-field="discount_limit_price" :placeholder="row.line.sale_price || 'Selling'"
                                        :class="numeric(row.line.discount_limit_price) && Number(row.line.discount_limit_price) > Number(row.line.sale_price) && 'is-wrong'"
                                        :aria-label="'Last price, row ' + (index + 1)">
                                </td>
                                <td>
                                    <input class="gd-cell" type="text" inputmode="decimal" autocomplete="off" spellcheck="false" data-kb-numeric placeholder="0"
                                        :value="maxDiscountOf(row.line)" x-on:change="setMaxDiscount(row.line, $event.target.value)"
                                        data-kb-field="max_discount" :aria-label="'Max. cashier discount, row ' + (index + 1)">
                                </td>
                            @endif
                            @if ($costsEnabled)
                                <td class="gd-read gd-total">
                                    <span x-text="money(linePricing(row.key).net_total)"></span>
                                    <small x-show="linePricing(row.key).bill_discount_total > 0" x-text="'bill −' + money(linePricing(row.key).bill_discount_total)" x-cloak></small>
                                </td>
                            @endif
                            <td class="gd-actions">
                                <button type="button" class="gd-icon" tabindex="-1" x-on:mousedown.prevent x-on:click="kbToggleDetails(row.key)"
                                    :class="expanded[row.key] && 'is-on'" :aria-expanded="!!expanded[row.key]"
                                    :aria-label="'Details, row ' + (index + 1)" title="Details: dates, serial numbers{{ $costsEnabled ? ', discounts' : '' }} — F4">
                                    <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>
                                </button>
                                <button type="button" class="gd-icon gd-remove" tabindex="-1" x-on:mousedown.prevent x-on:click="removeRow(row.key)"
                                    :aria-label="'Remove row ' + (index + 1)" title="Remove — Ctrl+Del (Ctrl+Z brings it back)">
                                    <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z"/></svg>
                                </button>
                            </td>
                        </tr>
                        @if ($calculated)
                            <tr x-show="levelWarning(row)" x-cloak class="grn-warning-row">
                                <td></td>
                                <td colspan="{{ $columnCount - 1 }}" x-text="levelWarning(row)" role="status"></td>
                            </tr>
                        @endif
                        <tr x-show="expanded[row.key]" x-cloak class="grn-detail-row">
                            <td></td>
                            <td colspan="{{ $columnCount - 1 }}">
                                <div class="gd-details">
                                    <div class="gd-details-fields" x-show="product(row.line).is_serial_tracked || (product(row.line).is_batch_tracked && product(row.line).is_expiry_tracked)">
                                        <label x-show="product(row.line).is_batch_tracked && product(row.line).is_expiry_tracked">Expiry date <em>required</em>
                                            <input type="date" x-model="row.line.expiry_date" data-kb-field="expiry_date">
                                        </label>
                                        <label x-show="product(row.line).is_batch_tracked && product(row.line).is_expiry_tracked">Manufacture date <em>optional</em>
                                            <input type="date" x-model="row.line.manufacture_date" data-kb-field="manufacture_date">
                                        </label>
                                        <label x-show="product(row.line).is_serial_tracked" class="gd-serials">
                                            <span>Serial numbers <em x-text="values(row.line.serial_numbers).length + ' of ' + quantityText(received(row.line)) + ' — one a line; Enter on an empty line when done'"></em></span>
                                            <textarea rows="3" :value="serialText(row.line)" x-on:input="updateSerials(row.key, $event.target.value)" data-kb-field="serials" data-scan-ignore></textarea>
                                        </label>
                                    </div>
                                    @if ($costsEnabled)
                                        <div class="gd-details-block" x-data="{ discountTarget: row.key }">
                                            <div class="gd-block-head">
                                                <strong>Line discounts</strong>
                                                <span>Off the {{ $calculated ? 'Supplier Price' : 'cost' }} of the charged units, in this order. <kbd>%</kbd> on the row adds one.</span>
                                                <button type="button" class="gd-link" data-grn-add x-on:click="kbAddToList('line', row.key)">+ Add</button>
                                            </div>
                                            @include('filament.forms.grn-discount-rows', ['lineDiscounts' => true, 'scope' => ''])
                                        </div>
                                    @endif
                                    <p class="gd-details-empty" x-show="!{{ $costsEnabled ? 'true' : 'false' }} && !product(row.line).is_serial_tracked && !(product(row.line).is_batch_tracked && product(row.line).is_expiry_tracked)">
                                        Nothing more to enter for this product.
                                    </p>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </template>

                {{-- The entry row: under the last row, and stuck to the foot of a long receipt. --}}
                <tbody class="gd-entry">
                    <tr>
                        <td class="gd-num">
                            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10.75 4.75a.75.75 0 0 0-1.5 0v4.5h-4.5a.75.75 0 0 0 0 1.5h4.5v4.5a.75.75 0 0 0 1.5 0v-4.5h4.5a.75.75 0 0 0 0-1.5h-4.5v-4.5Z"/></svg>
                        </td>
                        <td colspan="{{ $columnCount - 1 }}">
                            <div class="gd-entry-box" x-ref="entryBox"
                                x-on:scroll.window.capture="pickerOpen && rowSearchKey === null && placeRowResults($el)" x-on:resize.window="pickerOpen && rowSearchKey === null && placeRowResults($el)">
                                <span class="gd-mult" x-show="pendingQty !== null" x-text="quantityText(pendingQty) + ' ×'" x-cloak></span>
                                <input id="grn-product-search" x-ref="productSearch" type="search" x-model="search" data-scan-ignore
                                    placeholder="Scan a barcode, or type a name, SKU or code…" autocomplete="off" spellcheck="false" role="combobox"
                                    aria-label="Add an item: scan, or search by name, SKU or barcode" aria-controls="grn-product-results"
                                    :aria-expanded="pickerOpen && search.trim() !== ''"
                                    x-on:focus="closeRowSearch(rowSearchKey)"
                                    x-on:input.debounce.80ms="searchProducts(); placeRowResults($refs.entryBox)"
                                    x-on:keydown="kbEntryKeys($event)">
                                <span class="gd-entry-keys" x-show="search.trim() === ''"><kbd>F2</kbd> here · <kbd>6*</kbd> six of the next · <kbd>+</kbd><kbd>−</kbd> last row · <kbd>↑</kbd> into the rows</span>
                            </div>
                            <div id="grn-product-results" class="gd-results" role="listbox" :style="rowResultsStyle"
                                x-show="pickerOpen && rowSearchKey === null && search.trim() !== ''" x-cloak
                                x-on:click.outside="if (rowSearchKey === null) pickerOpen = false">
                                <p x-show="searching">Loading products…</p>
                                <p x-show="!searching && results.length === 0" x-text="narrowId() ? 'Nothing from this supplier matches.' : 'Nothing matches. Check the code, or try part of the name.'"></p>
                                <template x-for="(product, resultIndex) in results" :key="product.id">
                                    <button type="button" role="option" :aria-selected="highlighted === resultIndex" tabindex="-1"
                                        :class="{ 'is-highlighted': highlighted === resultIndex }" x-on:mousedown.prevent
                                        x-on:mousemove="highlighted = resultIndex"
                                        x-on:click="lastRowKey = null; pickProduct(product).then(() => kbAfterPick())">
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
            <span><strong x-text="rows().length"></strong> <span x-text="rows().length === 1 ? 'line' : 'lines'"></span> · <strong x-text="unitsText()"></strong></span>
            @if ($costsEnabled)
                <span class="gd-foot-total">Net <strong x-text="money(pricing?.header.net_total)"></strong></span>
            @endif
            <span class="gd-foot-keys"><kbd>Enter</kbd> next cell · <kbd>←</kbd><kbd>↑</kbd><kbd>↓</kbd><kbd>→</kbd> move · <kbd>Esc</kbd> undo cell · <kbd>F4</kbd> details · <kbd>Ctrl</kbd>+<kbd>S</kbd> save</span>
        </div>

        @if ($costsEnabled && $calculated)
            {{-- How a row's Cost Price is worked out: its ⓘ, or i on the row. Placed
                 on the screen, clear of the grid's scrolling; Esc or a click away closes it. --}}
            <div class="gd-pop" role="dialog" aria-label="How the Cost Price is worked out" x-show="costInfoRow()" x-cloak :style="costInfoStyle"
                x-on:click.outside="if (!$event.target.closest('[data-grn-cost-btn]')) closeCostInfo()"
                x-on:scroll.window.capture="if (costInfoKey !== null && !$el.contains($event.target)) closeCostInfo()">
                <template x-if="costInfoRow()">
                    <div x-data="{ get row() { return costInfoRow() } }">
                        <div class="gd-pop-head">
                            <strong x-text="productName(row.line)"></strong>
                            <button type="button" class="gd-icon" x-on:click="closeCostInfo(true)" aria-label="Close">×</button>
                        </div>
                        <table>
                            <thead><tr><th scope="col">How the Cost Price is worked out</th><th scope="col">Per unit</th><th scope="col">Line</th></tr></thead>
                            <tbody>
                                <template x-for="(step, stepIndex) in breakdown(row.key)" :key="stepIndex">
                                    <tr :class="'grn-step-' + step.kind">
                                        <td><span x-text="step.label"></span><small x-show="step.detail" x-text="step.detail"></small></td>
                                        <td x-text="step.unit === null ? '—' : unitMoney(step.unit)"></td>
                                        <td x-text="step.line === null ? '—' : money(step.line)"></td>
                                    </tr>
                                </template>
                            </tbody>
                            <tbody class="grn-step-levels">
                                <tr><td>Minimum Selling Price <small x-text="minimumSource(row, true)"></small></td><td x-text="money(minimumFor(row))"></td><td></td></tr>
                                <tr><td>Cashier Discount Limit <small>Lower than this needs an authorization code</small></td><td x-text="money(levelsFor(row).limit)"></td><td></td></tr>
                                <tr><td>Selling Price</td><td x-text="money(levelsFor(row).selling)"></td><td></td></tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </div>
        @endif

        @include('filament.forms.grn-desk-dialogs')

        {{-- A row's own errors (the field wrapper shows the grid's as a whole). --}}
        @foreach (collect($errors->getMessages())->filter(fn ($messages, $key) => str_starts_with($key, $statePath.'.'))->flatten()->unique() as $message)
            <p class="gd-error" role="alert">{{ $message }}</p>
        @endforeach
    </div>
</x-dynamic-component>
