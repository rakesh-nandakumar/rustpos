{{--
    The product's active + parked lots, on the edit form. Toggling calls
    EditProduct::toggleLotStatus() (a plain Livewire method — this table is
    read-only HTML, not a Filament table, so there is no row action to hook
    into).

    A lot's stock is what makes toggling it meaningful, so the button only
    shows for a lot that still has available_quantity to sell — one already
    run dry needs no activate/deactivate control either way.

    The price boxes are part of the product's own form (data.lot_rows, keyed
    l<lot id>) and the lots added under the table are too (data.new_lots):
    nothing here saves by itself, the product's Save button saves it all.
--}}
<div
    class="rounded-lg border border-gray-200 dark:border-white/10"
    x-data="{
        rows: $wire.$entangle('data.lot_rows'),
        newLots: $wire.$entangle('data.new_lots'),
        addLot() {
            if (! Array.isArray(this.newLots)) this.newLots = [];
            this.newLots.push({ branch_id: @js($defaultBranchId ?? null), quantity: '', sale_price: '', batch_cost: '', expiry_date: '', manufacture_date: '', note: '' });
            this.$nextTick(() => this.$refs.newLots?.querySelector('[data-new-lot]:last-of-type input[data-first]')?.focus());
        },
        dropLot(index) { this.newLots.splice(index, 1); },
    }"
>
    @if ($lots === null || $lots->isEmpty())
        <p class="p-3 text-sm text-gray-500 dark:text-gray-400">{{ ($canAddLot ?? false) ? 'No lots yet — add the first one below, or receive stock through a GRN.' : 'No sellable lots yet — receive stock through a GRN to give this product a price.' }}</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-gray-500 dark:text-gray-400">
                        <th class="px-2 py-1">GRN</th>
                        <th class="px-2 py-1">Batch</th>
                        <th class="px-2 py-1 text-right">Selling Price</th>
                        @if ($lastPrices ?? false)
                            <th class="px-2 py-1 text-right" title="The lowest price a cashier may sell at without an approval password. Blank: the Selling Price, so no discount without one.">Last Price</th>
                            <th class="px-2 py-1 text-right" title="Selling Price − Last Price. Enter either; only the Last Price is kept.">Max. Cashier Discount</th>
                        @endif
                        @if ($limits ?? false)<th class="px-2 py-1 text-right" title="The lowest price a cashier may give without a discount authorization code">Cashier Discount Limit</th>@endif
                        @if ($limits ?? false)<th class="px-2 py-1 text-right" title="The lowest price this can be sold at, even with a discount authorization code. Blank: the Cost Price + the product's markup">Min. Selling Price</th>@endif
                        @if (app(\App\Services\CostTracking::class)->enabled())
                            <th class="px-2 py-1 text-right">Cost Price</th>
                        @endif
                        <th class="px-2 py-1">Expiry</th>
                        <th class="px-2 py-1 text-right">Qty</th>
                        <th class="px-2 py-1">Status</th>
                        <th class="px-2 py-1"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lots as $lot)
                        <tr wire:key="lot-pricing-{{ $lot->id }}" x-data="{ k: 'l{{ $lot->id }}' }" x-init="if (! rows || ! rows[k]) { rows = { ...(rows || {}), [k]: { cost: @js(app(\App\Services\CostTracking::class)->enabled() ? $lot->batch_cost : null), price: @js($lot->sale_price), limit: @js($lot->discount_limit_price), minimum: @js($lot->min_sale_price), off: @js($lot->discount_limit_price !== null && $lot->sale_price !== null ? round(max(0, (float) $lot->sale_price - (float) $lot->discount_limit_price), 2) : '') } } }">
                            <td class="px-2 py-1">{{ $lot->grn?->grn_number ?? 'Opening balance' }}</td>
                            <td class="px-2 py-1">{{ $lot->internal_batch_number }}</td>
                            <td class="px-2 py-1 text-right tabular-nums">
                                @if ($canPrice ?? false)<input aria-label="Selling Price {{ $lot->internal_batch_number }}" type="number" min="0.01" step="0.01" x-model="rows[k].price" @if ($lastPrices ?? false) x-on:input="if (rows[k].off !== '' && rows[k].off !== null) rows[k].limit = Math.max(0, Math.round(($event.target.value - rows[k].off) * 100) / 100)" @endif class="w-32 rounded border border-gray-300 bg-transparent p-2 text-right dark:border-white/20">
                                @else {{ number_format((float) $lot->sale_price, 2) }} @endif
                            </td>
                            {{-- Entered costs: the Last Price, or the Max. Cashier Discount it leaves (PriceSettings::lastPrices()). --}}
                            @if ($lastPrices ?? false)
                            <td class="px-2 py-1 text-right tabular-nums">
                                @if ($canPrice ?? false)<input aria-label="Last Price {{ $lot->internal_batch_number }}" type="number" min="0" step="0.01" :placeholder="rows[k].price ?? ''" x-model="rows[k].limit" x-on:input="rows[k].off = $event.target.value === '' ? '' : Math.max(0, Math.round((rows[k].price - $event.target.value) * 100) / 100)" class="w-32 rounded border border-gray-300 bg-transparent p-2 text-right dark:border-white/20">
                                @else {{ number_format((float) ($lot->discount_limit_price ?? $lot->sale_price), 2) }} @endif
                            </td>
                            <td class="px-2 py-1 text-right tabular-nums">
                                @if ($canPrice ?? false)<input aria-label="Max. Cashier Discount {{ $lot->internal_batch_number }}" type="number" min="0" step="0.01" placeholder="0" x-model="rows[k].off" x-on:input="rows[k].limit = $event.target.value === '' ? '' : Math.max(0, Math.round((rows[k].price - $event.target.value) * 100) / 100)" class="w-32 rounded border border-gray-300 bg-transparent p-2 text-right dark:border-white/20">
                                @else {{ number_format($lot->discount_limit_price !== null ? max(0, (float) $lot->sale_price - (float) $lot->discount_limit_price) : 0, 2) }} @endif
                            </td>
                            @endif
                            @if ($limits ?? false)
                            <td class="px-2 py-1 text-right tabular-nums">
                                @if ($canPrice ?? false)<input aria-label="Cashier Discount Limit {{ $lot->internal_batch_number }}" type="number" min="0" step="0.01" placeholder="{{ ($levels[$lot->id] ?? null)?->limit !== null ? number_format($levels[$lot->id]->limit, 2, '.', '') : 'None' }}" x-model="rows[k].limit" class="w-32 rounded border border-gray-300 bg-transparent p-2 text-right dark:border-white/20">
                                @else {{ ($levels[$lot->id] ?? null)?->limit !== null ? number_format($levels[$lot->id]->limit, 2) : '—' }} @endif
                            </td>
                            @endif
                            @if ($limits ?? false)
                            <td class="px-2 py-1 text-right tabular-nums">
                                @if ($canPrice ?? false)<input aria-label="Minimum Selling Price {{ $lot->internal_batch_number }}" type="number" min="0" step="0.01" placeholder="{{ $lot->min_sale_price === null && ($levels[$lot->id] ?? null)?->minimum !== null ? number_format($levels[$lot->id]->minimum, 2, '.', '') : 'None' }}" x-model="rows[k].minimum" class="w-32 rounded border border-gray-300 bg-transparent p-2 text-right dark:border-white/20">
                                @else {{ ($levels[$lot->id] ?? null)?->minimum !== null ? number_format($levels[$lot->id]->minimum, 2) : '—' }} @endif
                            </td>
                            @endif
                            @if (app(\App\Services\CostTracking::class)->enabled())
                            <td class="px-2 py-1 text-right tabular-nums">
                                @if ($canPrice ?? false)<input aria-label="Cost Price {{ $lot->internal_batch_number }}" type="number" min="0" step="0.000001" placeholder="Unknown" x-model="rows[k].cost" class="w-32 rounded border border-gray-300 bg-transparent p-2 text-right dark:border-white/20">
                                @else {{ $lot->batch_cost !== null ? number_format((float) $lot->batch_cost, 6) : '—' }} @endif
                            </td>
                            @endif
                            <td class="px-2 py-1">{{ $lot->expiry_date?->toDateString() ?? '—' }}</td>
                            <td class="whitespace-nowrap px-2 py-1 text-right tabular-nums">{{ \App\Support\Quantity::format((float) $lot->available_quantity, $product?->baseUnit) }}</td>
                            <td class="whitespace-nowrap px-2 py-1">
                                <x-filament::badge :color="\App\Filament\Support\StatusLookup::colorOfStatus($lot->status)">
                                    {{ $lot->status?->name }}
                                </x-filament::badge>
                            </td>
                            <td class="whitespace-nowrap px-2 py-1 text-right">
                                @if (($canToggle ?? false) && $lot->hasAvailableStock())
                                    @if ($lot->isActive())
                                        <button
                                            type="button"
                                            wire:click="toggleLotStatus({{ $lot->id }})"
                                            wire:confirm="Deactivate batch {{ $lot->internal_batch_number }}? It keeps its stock but stops appearing at the POS, on sales orders, and in transfer, adjustment and write-off pickers."
                                            wire:loading.attr="disabled"
                                            wire:target="toggleLotStatus({{ $lot->id }})"
                                            class="inline-flex items-center whitespace-nowrap rounded-md border border-warning-300 bg-warning-50 px-2 py-1 text-xs font-medium text-warning-700 hover:bg-warning-100 dark:border-warning-500/40 dark:bg-warning-500/10 dark:text-warning-400 dark:hover:bg-warning-500/20"
                                        >
                                            Deactivate
                                        </button>
                                    @elseif ($lot->isInactive())
                                        <button
                                            type="button"
                                            wire:click="toggleLotStatus({{ $lot->id }})"
                                            wire:confirm="Reactivate batch {{ $lot->internal_batch_number }}?"
                                            wire:loading.attr="disabled"
                                            wire:target="toggleLotStatus({{ $lot->id }})"
                                            class="inline-flex items-center whitespace-nowrap rounded-md border border-success-300 bg-success-50 px-2 py-1 text-xs font-medium text-success-700 hover:bg-success-100 dark:border-success-500/40 dark:bg-success-500/10 dark:text-success-400 dark:hover:bg-success-500/20"
                                        >
                                            Reactivate
                                        </button>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- A new lot: its stock goes in as a stock adjustment when the product is saved. --}}
    @if ($canAddLot ?? false)
        <div class="border-t border-gray-200 p-3 dark:border-white/10">
            <div x-ref="newLots" class="space-y-2">
                <template x-for="(lot, index) in (Array.isArray(newLots) ? newLots : [])" :key="index">
                    <div data-new-lot class="grid grid-cols-2 items-end gap-2 rounded-lg bg-gray-50 p-2 sm:grid-cols-4 lg:grid-cols-6 dark:bg-white/5">
                        @if (count($branchOptions ?? []) > 1)
                            <label class="text-xs text-gray-500 dark:text-gray-400">Branch
                                <select x-model="lot.branch_id" class="mt-1 block w-full rounded border border-gray-300 bg-transparent p-2 text-sm dark:border-white/20">
                                    @foreach ($branchOptions as $option)
                                        <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif
                        <label class="text-xs text-gray-500 dark:text-gray-400">Quantity
                            <input data-first type="number" min="0" step="any" x-model="lot.quantity" aria-label="New lot quantity" class="mt-1 block w-full rounded border border-gray-300 bg-transparent p-2 text-right text-sm dark:border-white/20">
                        </label>
                        <label class="text-xs text-gray-500 dark:text-gray-400">Selling Price
                            <input type="number" min="0.01" step="0.01" x-model="lot.sale_price" aria-label="New lot selling price" class="mt-1 block w-full rounded border border-gray-300 bg-transparent p-2 text-right text-sm dark:border-white/20">
                        </label>
                        @if ($costTracked ?? false)
                            <label class="text-xs text-gray-500 dark:text-gray-400">Cost Price
                                <input type="number" min="0" step="0.000001" placeholder="Unknown" x-model="lot.batch_cost" aria-label="New lot cost price" class="mt-1 block w-full rounded border border-gray-300 bg-transparent p-2 text-right text-sm dark:border-white/20">
                            </label>
                        @endif
                        @if ($tracksExpiry ?? false)
                            <label class="text-xs text-gray-500 dark:text-gray-400">Expiry
                                <input type="date" x-model="lot.expiry_date" aria-label="New lot expiry date" class="mt-1 block w-full rounded border border-gray-300 bg-transparent p-2 text-sm dark:border-white/20">
                            </label>
                            <label class="text-xs text-gray-500 dark:text-gray-400">Manufactured
                                <input type="date" x-model="lot.manufacture_date" aria-label="New lot manufacture date" class="mt-1 block w-full rounded border border-gray-300 bg-transparent p-2 text-sm dark:border-white/20">
                            </label>
                        @endif
                        <div class="flex items-end justify-end">
                            <button type="button" x-on:click="dropLot(index)" class="rounded border border-gray-300 px-3 py-2 text-xs text-gray-600 hover:bg-gray-100 dark:border-white/20 dark:text-gray-300 dark:hover:bg-white/10">Remove</button>
                        </div>
                    </div>
                </template>
            </div>
            <div class="mt-2 flex flex-wrap items-center gap-3">
                <button type="button" x-on:click="addLot()" class="rounded border border-primary-300 bg-primary-50 px-3 py-2 text-sm font-medium text-primary-700 hover:bg-primary-100 dark:border-primary-500/40 dark:bg-primary-500/10 dark:text-primary-400">+ Add new lot</button>
                <p x-show="Array.isArray(newLots) && newLots.length" x-cloak class="text-xs text-gray-500 dark:text-gray-400">Saved with the product. The stock is added as a stock adjustment.</p>
            </div>
        </div>
    @endif
</div>
