@php
    $statePath = $getStatePath();
    $sibling = fn (string $name): string => preg_replace('/[^.]+$/', $name, $statePath);
@endphp
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    {{-- Styled by the GRN editor's classes (resources/css/filament/app/grn-editor.css). --}}
    <div wire:ignore wire:key="quotation-editor-{{ $getId() }}" class="grn-editor"
        x-data="window.VellixQuotationEditor({
            items: $wire.$entangle(@js($statePath)),
            branchPath: @js($sibling('branch_id')),
            unlistedEnabled: @js($unlistedEnabled),
            units: @js($units),
            currency: @js($currency),
        })">
        <div class="grn-toolbar">
            <div class="grn-search" x-on:click.outside="pickerOpen = false">
                <label for="quotation-product-search">Add products</label>
                <input id="quotation-product-search" x-ref="productSearch" type="search" x-model="search" data-scan-ignore
                    placeholder="Scan, or search by product name, SKU or barcode…" autocomplete="off" role="combobox"
                    aria-controls="quotation-product-results" :aria-expanded="pickerOpen"
                    x-on:focus="searchProducts()" x-on:input.debounce.120ms="searchProducts()"
                    x-on:keydown.escape.prevent="pickerOpen = false"
                    x-on:keydown.arrow-down.prevent="highlighted = Math.min(highlighted + 1, results.length - 1)"
                    x-on:keydown.arrow-up.prevent="highlighted = Math.max(0, highlighted - 1)"
                    x-on:keydown.enter.prevent="chooseHighlighted()">
                <div id="quotation-product-results" class="grn-search-results" x-show="pickerOpen" x-cloak role="listbox">
                    <p x-show="searching">Loading products…</p>
                    <p x-show="!searching && results.length === 0">No matching products.</p>
                    <template x-for="(product, index) in results" :key="product.id">
                        <button type="button" role="option" :aria-selected="highlighted === index"
                            :class="{ 'is-highlighted': highlighted === index }" x-on:click="addProduct(product.id)">
                            <span><strong x-text="product.name"></strong><small x-text="product.sku"></small></span>
                            <span class="grn-muted"><span x-text="[product.barcode, product.unit_label].filter(Boolean).join(' · ')"></span></span>
                        </button>
                    </template>
                </div>
            </div>
            <template x-if="unlistedEnabled">
                <button type="button" class="grn-button" x-on:click="addUnlisted()" title="A line for something not in the product list">+ Unlisted item</button>
            </template>
        </div>
        <p class="grn-error" x-show="lookupError" x-text="lookupError" role="alert" x-cloak></p>
        <p class="grn-muted grn-scan-notice" x-show="scanNotice && !lookupError" x-text="scanNotice" role="status" aria-live="polite" x-cloak></p>

        <div class="grn-table-scroll">
            <table class="grn-items-table">
                <thead><tr>
                    <th scope="col">#</th>
                    <th scope="col" class="grn-product-col">Item</th>
                    <th scope="col">Quantity</th>
                    <th scope="col" title="Excluding VAT">Quoted unit price</th>
                    <th scope="col" class="grn-money">Line total</th>
                    <th scope="col"><span class="sr-only">Row actions</span></th>
                </tr></thead>
                <template x-for="(row, index) in rows()" :key="row.key">
                    <tbody>
                        <tr>
                            <td class="grn-muted" x-text="index + 1"></td>
                            <td>
                                <template x-if="isUnlisted(row.line)">
                                    <div>
                                        <input type="text" maxlength="255" placeholder="Unlisted item name" x-model="row.line.product_name"
                                            :data-name-for="row.key" :aria-label="'Unlisted item name, row ' + (index + 1)">
                                        <select x-model="row.line.unit_id" :aria-label="'Unit, row ' + (index + 1)">
                                            <option value="">No unit</option>
                                            <template x-for="(label, id) in units" :key="id">
                                                <option :value="id" x-text="label" :selected="String(row.line.unit_id) === String(id)"></option>
                                            </template>
                                        </select>
                                        <small class="grn-muted">Unlisted item · no stock is kept for it</small>
                                    </div>
                                </template>
                                <template x-if="!isUnlisted(row.line)">
                                    <div>
                                        <strong x-text="productName(row.line)"></strong>
                                        <small class="grn-muted" x-text="[product(row.line).sku, product(row.line).unit_label].filter(Boolean).join(' · ')"></small>
                                        <small class="grn-muted" x-show="product(row.line).stock !== undefined && Number(product(row.line).stock) > 0"
                                            x-text="'In stock: ' + qty(product(row.line).stock)"></small>
                                        <small class="grn-error" x-show="stockNote(row.line)" x-text="stockNote(row.line)"></small>
                                    </div>
                                </template>
                            </td>
                            <td><input type="number" min="0.0001" step="0.0001" x-model="row.line.quantity" :aria-label="'Quantity, row ' + (index + 1)"></td>
                            <td><input type="number" min="0" step="0.01" placeholder="Required" x-model="row.line.unit_price"
                                :data-price-for="row.key" :aria-label="'Quoted unit price, row ' + (index + 1)"></td>
                            <td class="grn-money"><strong x-text="money(lineTotal(row.line))"></strong></td>
                            <td><div class="grn-row-actions">
                                <button type="button" class="grn-icon-button grn-remove" x-on:click="removeLine(row.key)" :aria-label="'Remove row ' + (index + 1)">×</button>
                            </div></td>
                        </tr>
                    </tbody>
                </template>
                <tbody x-show="rows().length === 0"><tr><td colspan="6" class="grn-empty">Search or scan above to add products.</td></tr></tbody>
            </table>
        </div>
        <div class="grn-totals" aria-live="polite">
            <dl><div class="grn-grand-total"><dt>Quoted subtotal (excl. VAT)</dt><dd x-text="money(subtotal())"></dd></div></dl>
        </div>
    </div>
    @foreach (collect($errors->getMessages())->filter(fn ($messages, $key) => $key === $statePath || str_starts_with($key, $statePath.'.'))->flatten()->unique() as $message)
        <p class="text-sm text-danger-600 dark:text-danger-400" role="alert">{{ $message }}</p>
    @endforeach
</x-dynamic-component>
