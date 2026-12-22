@php
    $statePath = $getStatePath();
@endphp
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div wire:ignore wire:key="stock-transfer-editor-{{ $getId() }}" class="grn-editor"
        x-data="window.VellixStockTransferEditor({
            items: $wire.$entangle(@js($statePath)),
            fromBranchPath: @js(preg_replace('/[^.]+$/', 'from_branch_id', $statePath)),
        })">
        <div class="grn-toolbar">
            <div class="grn-search" x-on:click.outside="pickerOpen = false">
                <label for="stock-transfer-product-search">Add products</label>
                <input id="stock-transfer-product-search" type="search" x-model="search" data-scan-ignore
                    placeholder="Scan, or search by product name, SKU or barcode…" autocomplete="off"
                    x-on:focus="searchProducts()" x-on:input.debounce.120ms="searchProducts()"
                    x-on:keydown.escape.prevent="pickerOpen = false"
                    x-on:keydown.arrow-down.prevent="highlighted = Math.min(highlighted + 1, results.length - 1)"
                    x-on:keydown.arrow-up.prevent="highlighted = Math.max(0, highlighted - 1)"
                    x-on:keydown.enter.prevent="chooseHighlighted()">
                <div class="grn-search-results" x-show="pickerOpen" x-cloak role="listbox">
                    <p x-show="searching">Loading products…</p>
                    <p x-show="!searching && results.length === 0">No matching products.</p>
                    <template x-for="(product, index) in results" :key="product.id">
                        <button type="button" role="option" :aria-selected="highlighted === index"
                            :class="{ 'is-highlighted': highlighted === index }" x-on:click="addProduct(product.id)">
                            <span><strong x-text="product.name"></strong><small x-text="product.sku"></small></span>
                            <span class="grn-muted" x-text="product.barcode || ''"></span>
                        </button>
                    </template>
                </div>
            </div>
        </div>
        <p class="grn-error" x-show="lookupError" x-text="lookupError" role="alert" x-cloak></p>
        <p class="grn-muted grn-scan-notice" x-show="scanNotice && !lookupError" x-text="scanNotice" role="status" aria-live="polite" x-cloak></p>

        <div class="grn-table-scroll">
            <table class="grn-items-table">
                <thead><tr>
                    <th>#</th><th class="grn-product-col">Product</th><th>Lot / serials</th><th>Quantity</th><th><span class="sr-only">Row actions</span></th>
                </tr></thead>
                <template x-for="(row, index) in rows()" :key="row.key">
                    <tbody><tr>
                        <td class="grn-muted" x-text="index + 1"></td>
                        <td>
                            <strong x-text="product(row.line).name || 'Loading product…'"></strong>
                            <small class="grn-muted" x-text="product(row.line).sku || ''"></small>
                        </td>
                        <td>
                            <template x-if="product(row.line).serial_tracked">
                                <template x-if="isInwardExternal()">
                                    <textarea x-model="row.line.serial_numbers" rows="2" placeholder="Enter one serial number per line"
                                        :aria-label="'Received serial numbers, row ' + (index + 1)"></textarea>
                                </template>
                                <template x-if="!isInwardExternal()">
                                    <select multiple x-model="row.line.serial_ids" :aria-label="'Serial numbers, row ' + (index + 1)">
                                        <template x-for="serial in product(row.line).serials || []" :key="serial.id">
                                            <option :value="serial.id" x-text="serial.serial_number"></option>
                                        </template>
                                    </select>
                                </template>
                            </template>
                            <template x-if="!product(row.line).serial_tracked">
                                <select x-model="row.line.stock_batch_id" :aria-label="'Lot, row ' + (index + 1)">
                                    <option value="">Choose lot</option>
                                    <template x-for="lot in product(row.line).lots || []" :key="lot.id">
                                        <option :value="lot.id" x-text="lot.label"></option>
                                    </template>
                                </select>
                            </template>
                        </td>
                        <td>
                            <input x-show="!product(row.line).serial_tracked" type="number" min="0.01" step="0.0001"
                                x-model="row.line.quantity" :data-quantity-for="row.key" :aria-label="'Quantity, row ' + (index + 1)">
                            <span x-show="product(row.line).serial_tracked && !isInwardExternal()" x-text="qty((row.line.serial_ids || []).length)"></span>
                            <span x-show="product(row.line).serial_tracked && isInwardExternal()" x-text="qty((row.line.serial_numbers || '').split(/[\n,]+/).filter(value => value.trim()).length)"></span>
                        </td>
                        <td><button type="button" class="grn-icon-button grn-remove" x-on:click="removeLine(row.key)" :aria-label="'Remove row ' + (index + 1)">×</button></td>
                    </tr></tbody>
                </template>
                <tbody x-show="rows().length === 0"><tr><td colspan="5" class="grn-empty">Search or scan above to add products.</td></tr></tbody>
            </table>
        </div>
    </div>
    @foreach (collect($errors->getMessages())->filter(fn ($messages, $key) => $key === $statePath || str_starts_with($key, $statePath.'.'))->flatten()->unique() as $message)
        <p class="text-sm text-danger-600 dark:text-danger-400" role="alert">{{ $message }}</p>
    @endforeach
</x-dynamic-component>
