{{--
    The body of a product's "View barcode" dialog: the barcode as the till will
    read it, and a Print button.

    Print is the card's Print - the Barcode Labels dialog (label size, copies of
    each, show price) and the same label sheet - mounted by
    ListProducts::printBarcodeAction(). The View dialog closes first, so the
    print dialog opens on its own rather than stacked on top of this one.
--}}
@php
    $value = $product->barcode ?: $product->sku;
@endphp

<div class="flex flex-col items-center gap-4 py-2">
    <div class="text-xl font-bold text-gray-900 dark:text-gray-100">{{ $product->name }}</div>
    <img
        src="{{ route('barcode.show', ['product' => $product, 'format' => 'svg']) }}"
        alt="{{ $value }}"
        style="height: 5rem; width: auto;"
    >
    <div class="text-base font-bold text-gray-700 dark:text-gray-300">{{ $value }}</div>
    <button
        type="button"
        x-on:click="$dispatch('close-modal', { id: 'product-barcode-{{ $product->getKey() }}' })"
        wire:click="mountAction('printBarcode', @js(['product' => $product->getKey()]))"
        class="fi-link fi-color-primary fi-size-sm rounded-lg"
    >
        Print
    </button>
</div>
