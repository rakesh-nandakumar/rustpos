@php
    use App\Support\Quantity;
@endphp
<div x-data="{
    selectedBarcodes: [],
    barcodeQuantityMode: 'grn',
    barcodeFixedCopies: 1,
    barcodeSize: '38x25',
    barcodeShowPrice: true,
    labelError: null,
    customQuantities: {},
    labelPrices: {},
    originalQuantities: @js($grn->items->pluck('quantity', 'id')->map(fn($q) => (float) $q)->all()),
    originalLabelPrices: @js($grn->items->map(fn($item) => [
        'id' => $item->id,
        'cost_price' => $item->unit_cost ?? $item->product?->default_supplier_price ?? 0,
        'label_price' => $item->product?->label_price ?? null
    ])->pluck('cost_price', 'id')->all()),
    allLabelsSelected() {
        return this.selectedBarcodes.length === @js($grn->items->count());
    },
    toggleAllLabels() {
        if (this.allLabelsSelected()) {
            this.selectedBarcodes = [];
        } else {
            this.selectedBarcodes = @js($grn->items->pluck('id')->map(fn($id) => (string) $id)->all());
        }
    },
    getQuantity(id) {
        if (this.barcodeQuantityMode === 'custom') {
            return this.customQuantities[id] || this.originalQuantities[id] || 0;
        }
        return this.originalQuantities[id] || 0;
    },
    calculateLabelCount() {
        if (this.selectedBarcodes.length === 0) return 0;
        if (this.barcodeQuantityMode === 'one') return this.selectedBarcodes.length;
        if (this.barcodeQuantityMode === 'fixed') return this.selectedBarcodes.length * this.barcodeFixedCopies;
        if (this.barcodeQuantityMode === 'custom') {
            return this.selectedBarcodes.reduce((sum, id) => sum + (this.customQuantities[id] || this.originalQuantities[id] || 0), 0);
        }
        const quantities = this.originalQuantities;
        return this.selectedBarcodes.reduce((sum, id) => sum + (quantities[id] || 0), 0);
    },
    printSelectedBarcodes() {
        if (this.selectedBarcodes.length === 0) {
            this.labelError = 'Please select at least one product';
            return;
        }
        let url = `{{ route('grns.barcode.print', ['grn' => $grn->id]) }}?size=${this.barcodeSize}&copies=${this.barcodeQuantityMode === 'fixed' ? this.barcodeFixedCopies : 1}&show_price=${this.barcodeShowPrice ? 1 : 0}&ids=${this.selectedBarcodes.join(',')}&quantity_mode=${this.barcodeQuantityMode}`;
        if (this.barcodeQuantityMode === 'custom') {
            const counts = this.selectedBarcodes.map(id => this.customQuantities[id] || this.originalQuantities[id] || 0).join(',');
            url += `&counts=${counts}`;
        }
        // Add label prices
        const prices = this.selectedBarcodes.map(id => this.labelPrices[id] || this.originalLabelPrices[id] || 0).join(',');
        url += `&label_prices=${prices}`;
        window.open(url, '_blank');
    }
}" class="p-4">
    <div class="mb-4">
        <table class="w-full">
            <thead>
                <tr>
                    <th class="text-left p-2">
                        <input type="checkbox" :checked="allLabelsSelected()" @change="toggleAllLabels()">
                    </th>
                    <th class="text-left p-2">Product</th>
                    <th class="text-left p-2">SKU</th>
                    <th class="text-right p-2">Qty</th>
                    <th class="text-right p-2">Label Price</th>
                </tr>
            </thead>
            <tbody>
                @foreach($grn->items as $item)
                    <tr>
                        <td class="p-2">
                            <input type="checkbox" :value="'{{ $item->id }}'" x-model="selectedBarcodes">
                        </td>
                        <td class="p-2">{{ $item->product?->name ?? 'Product unavailable' }}</td>
                        <td class="p-2">{{ $item->product?->sku ?? '' }}</td>
                        <td class="p-2 text-right">
                            <input type="number" 
                                   x-model.number="customQuantities['{{ $item->id }}']" 
                                   :placeholder="{{ $item->quantity }}"
                                   min="0" 
                                   class="w-20 text-right border rounded p-1"
                                   x-show="barcodeQuantityMode === 'custom'">
                            <span x-show="barcodeQuantityMode !== 'custom'">{{ Quantity::format($item->quantity, $item->unit) }}</span>
                        </td>
                        <td class="p-2 text-right">
                            <input type="number" 
                                   x-model.number="labelPrices['{{ $item->id }}']" 
                                   :placeholder="{{ number_format($item->unit_cost ?? $item->product?->default_supplier_price ?? 0, 2) }}"
                                   min="0" 
                                   step="0.01"
                                   class="w-24 text-right border rounded p-1">
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="mb-4 space-y-3">
        <div>
            <label class="block text-sm font-medium mb-1">Labels per product</label>
            <select x-model="barcodeQuantityMode" class="w-full border rounded p-2">
                <option value="grn">One per unit received</option>
                <option value="one">One per product</option>
                <option value="fixed">A fixed number each</option>
                <option value="custom">Custom quantity each</option>
            </select>
        </div>
        <div x-show="barcodeQuantityMode === 'fixed'">
            <label class="block text-sm font-medium mb-1">Copies each</label>
            <input type="number" x-model="barcodeFixedCopies" min="1" class="w-full border rounded p-2">
        </div>
        <div>
            <label class="block text-sm font-medium mb-1">Label size</label>
            <select x-model="barcodeSize" class="w-full border rounded p-2">
                <option value="38x25">38 × 25 mm roll</option>
                <option value="50x25">50 × 25 mm roll</option>
                <option value="50x25_windows10">50 × 25 mm roll and windows 10</option>
                <option value="60x40">60 × 40 mm roll</option>
                <option value="100x50">100 × 50 mm roll</option>
                <option value="zebra_gt800_3up">Zebra GT800 (3 per row)</option>
                <option value="a4">A4 sheet (3 × 8)</option>
            </select>
        </div>
        <div>
            <label class="flex items-center">
                <input type="checkbox" x-model="barcodeShowPrice" class="mr-2">
                <span class="text-sm">Price on the label</span>
            </label>
        </div>
    </div>

    <p x-show="labelError" x-text="labelError" class="text-red-500 mb-4"></p>

    <div class="flex justify-between items-center">
        <span x-text="selectedBarcodes.length ? selectedBarcodes.length + ' products · ' + calculateLabelCount() + ' labels' : 'No products ticked'"></span>
        <button type="button" @click="printSelectedBarcodes()" class="bg-blue-600 text-white px-4 py-2 rounded hover:bg-blue-700">
            Print
        </button>
    </div>
</div>
