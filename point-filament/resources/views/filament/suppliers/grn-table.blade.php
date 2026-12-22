@php
    use App\Services\CurrentContext;
    $currency = app(CurrentContext::class)->currencyCode();
    $grns = $supplier->grns()->with('grnStatus')->whereHas('grnStatus', fn($q) => $q->where('name', 'Confirmed'))->latest('grn_date')->get();
    $grnAmounts = [];
    $grnMaxAmounts = [];
    foreach ($grns as $grn) {
        $maxAmount = round((float) ($grn->net_total - $grn->expense_total), 2);
        $grnAmounts[$grn->id] = $maxAmount;
        $grnMaxAmounts[$grn->id] = $maxAmount;
    }
@endphp

@if ($grns->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400">No GRNs recorded.</p>
@else
    <div x-data="{
        selectedGrns: [],
        selectedGrnAmounts: @js($grnAmounts),
        selectedGrnMaxAmounts: @js($grnMaxAmounts),
        currency: '{{ $currency }}',
        toggleAll() {
            if (this.selectedGrns.length === @js($grns->count())) {
                this.selectedGrns = [];
            } else {
                this.selectedGrns = @js($grns->pluck('id')->map(fn($id) => (string) $id)->all());
            }
        },
        isSelected(id) {
            return this.selectedGrns.includes(String(id));
        },
        isOverLimit(grnId) {
            const entered = parseFloat(this.selectedGrnAmounts[grnId]) || 0;
            const max = parseFloat(this.selectedGrnMaxAmounts[grnId]) || 0;
            return entered < 0 || entered > max;
        },
        getLimitError(grnId) {
            const entered = parseFloat(this.selectedGrnAmounts[grnId]) || 0;
            const max = parseFloat(this.selectedGrnMaxAmounts[grnId]) || 0;
            if (entered < 0) {
                return 'Amount cannot be negative';
            }
            if (entered > max) {
                return 'Amount exceeds GRN amount (' + this.currency + ' ' + max.toFixed(2) + ')';
            }
            return null;
        },
        hasOverLimit() {
            return this.selectedGrns.some(grnId => this.isOverLimit(grnId));
        },
        paySelectedGrns() {
            // Check if any amount exceeds the limit or is negative
            for (const grnId of this.selectedGrns) {
                const entered = parseFloat(this.selectedGrnAmounts[grnId]) || 0;
                const max = parseFloat(this.selectedGrnMaxAmounts[grnId]) || 0;
                if (entered < 0) {
                    alert('Payment amount cannot be negative.');
                    return;
                }
                if (entered > max) {
                    alert('Payment amount for selected GRN exceeds the GRN amount. Please reduce the amount.');
                    return;
                }
            }

            const url = new URL('{{ route('filament.app.resources.supplier-payments.create', ['supplier' => $supplier->id]) }}', window.location.origin);
            if (this.selectedGrns.length > 0) {
                url.searchParams.set('grns', this.selectedGrns.join(','));
                Object.keys(this.selectedGrnAmounts).forEach(grnId => {
                    if (this.selectedGrns.includes(grnId)) {
                        url.searchParams.set(`amount_${grnId}`, this.selectedGrnAmounts[grnId]);
                    }
                });
            }
            window.open(url.toString(), '_blank');
        }
    }">
        <div class="mb-4">
            <label class="flex items-center gap-2 text-sm cursor-pointer">
                <input type="checkbox" :checked="selectedGrns.length === @js($grns->count())" @change="toggleAll()" class="rounded">
                <span>Select all GRNs for payment</span>
            </label>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 dark:border-gray-700">
                        <th class="text-left p-2 font-medium w-10"></th>
                        <th class="text-left p-2 font-medium">GRN no.</th>
                        <th class="text-left p-2 font-medium">Date</th>
                        <th class="text-right p-2 font-medium">Amount (excluding expenses)</th>
                        <th class="text-right p-2 font-medium">Products</th>
                        <th class="text-left p-2 font-medium">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($grns as $grn)
                        <tr class="border-b border-gray-100 dark:border-gray-800 hover:bg-gray-50 dark:hover:bg-gray-800">
                            <td class="p-2">
                                <input type="checkbox" :value="'{{ $grn->id }}'" x-model="selectedGrns" class="rounded">
                            </td>
                            <td class="p-2">{{ $grn->grn_number }}</td>
                            <td class="p-2">{{ $grn->grn_date?->format('M d, Y') ?? '—' }}</td>
                            <td class="p-2 text-right">{{ $currency }} {{ number_format($grn->net_total - $grn->expense_total, 2) }}</td>
                            <td class="p-2 text-right">{{ $grn->items()->count() }}</td>
                            <td class="p-2">
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium
                                    @if($grn->grnStatus->name === 'Confirmed') bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200
                                    @elseif($grn->grnStatus->name === 'Draft') bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200
                                    @elseif($grn->grnStatus->name === 'Deleted') bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200
                                    @else bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200 @endif">
                                    {{ $grn->grnStatus->name }}
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div x-show="selectedGrns.length > 0" class="mt-4 p-4 bg-blue-50 dark:bg-blue-900/20 rounded-lg">
            <p class="text-sm font-medium mb-2" x-text="selectedGrns.length + ' GRN(s) selected for payment'"></p>
            <div class="space-y-2">
                @foreach($grns as $grn)
                    <div x-show="selectedGrns.includes('{{ $grn->id }}')" class="flex items-center gap-4 text-sm">
                        <span class="w-32 truncate">{{ $grn->grn_number }}</span>
                        <span class="flex-1 text-gray-600 dark:text-gray-400">Pay:</span>
                        <div class="flex-1">
                            <input type="number"
                                   x-model.number="selectedGrnAmounts['{{ $grn->id }}']"
                                   min="0"
                                   :max="selectedGrnMaxAmounts['{{ $grn->id }}']"
                                   step="0.01"
                                   @focus="$el.select()"
                                   :class="isOverLimit('{{ $grn->id }}') ? 'border-red-500 dark:border-red-500' : 'border-gray-300 dark:border-gray-600'"
                                   class="w-32 text-right border rounded p-1 dark:bg-gray-800">
                            <p x-show="isOverLimit('{{ $grn->id }}')" class="text-red-600 text-xs mt-1" x-text="getLimitError('{{ $grn->id }}')"></p>
                        </div>
                        <span class="text-gray-500">{{ $currency }}</span>
                    </div>
                @endforeach
            </div>
            <div class="mt-4 pt-4 border-t border-gray-200 dark:border-gray-700">
                <div class="flex items-center justify-between text-sm font-medium">
                    <span>Total amount to pay:</span>
                    <span class="text-lg">{{ $currency }} <span x-text="Object.keys(selectedGrnAmounts).reduce((sum, grnId) => {
                        if (selectedGrns.includes(grnId)) {
                            return sum + (parseFloat(selectedGrnAmounts[grnId]) || 0);
                        }
                        return sum;
                    }, 0).toFixed(2)"></span></span>
                </div>
                <div x-show="hasOverLimit()" class="mt-2 text-red-600 text-sm">
                    ⚠️ Some amounts exceed GRN limits. Payment will be blocked.
                </div>
            </div>
            <button @click="paySelectedGrns()" class="inline-flex items-center gap-2 mt-4 bg-blue-600 text-white px-4 py-2 rounded hover:bg-blue-700 text-sm disabled:opacity-50 disabled:cursor-not-allowed" :disabled="hasOverLimit()">
                <span>Pay Selected GRNs</span>
            </button>
        </div>
    </div>
@endif
