{{--
    The product search of one GRN row, in its product cell: opened by Enter or
    a typed letter on that cell (or a click), to put another product on the
    row. The same search as the entry box under the grid, and the product
    picked fills this row. Included by grn-items-table inside its x-for over
    rows(); see grn-editor.js (searchInRow, closeRowSearch).

    The results are placed on the screen (position: fixed), not inside the
    grid, which scrolls and would cut them off.
--}}
<template x-if="rowSearchKey === row.key">
    <div class="gd-row-search" x-on:click.outside="closeRowSearch(row.key)"
        x-init="$nextTick(() => { const input = $el.querySelector('input'); input.focus(); input.setSelectionRange?.(input.value.length, input.value.length); placeRowResults($el); })"
        x-on:scroll.window.capture="placeRowResults($el)" x-on:resize.window="placeRowResults($el)">
        <input type="search" x-model="rowSearch" data-scan-ignore
            placeholder="Scan, or type a name, SKU or code…" autocomplete="off" spellcheck="false" role="combobox"
            :aria-label="'Product, row ' + (index + 1)" aria-controls="grn-row-product-results" :aria-expanded="pickerOpen"
            x-on:input.debounce.80ms="searchProducts()"
            x-on:keydown.escape.prevent.stop="const key = row.key; closeRowSearch(key); if (items[key]?.product_id) kbFocusCell(key, 'product'); else kbFocusSearch()"
            x-on:keydown.arrow-down.prevent="highlighted = Math.min(highlighted + 1, results.length - 1)"
            x-on:keydown.arrow-up.prevent="highlighted = Math.max(0, highlighted - 1)"
            x-on:keydown.enter.prevent="kbSearchEnter($event)">
        <div id="grn-row-product-results" class="gd-results" x-show="pickerOpen" :style="rowResultsStyle" role="listbox">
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
    </div>
</template>
