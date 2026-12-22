{{--
    The products a deal covers, on the deal form. Data and actions:
    App\Filament\Resources\DealResource\Concerns\ChoosesDealProducts.
--}}
@php
    use App\Services\DealPriceCheck;

    $money = fn ($amount): string => number_format((float) $amount, 2);
    $range = fn ($from, $to): string => $from === null ? '—' : ((float) $to - (float) $from > 0.004 ? $money($from).' – '.$money($to) : $money($from));
    $show = $this->dealList;
    $searching = trim($this->dealSearch) !== '';
@endphp

<div class="space-y-4">
    @if (! $list['chosen'])
        <p class="rounded-lg border border-dashed border-gray-300 p-4 text-sm text-gray-500 dark:border-white/10 dark:text-gray-400">
            Nothing chosen yet, so this deal applies to no products. Choose a supplier, a category, a product, or all products, and they are listed here.
        </p>
    @else
        @php($counts = $list['counts'])

        @if ($counts['below'] > 0)
            <x-filament::callout color="danger" icon="heroicon-o-exclamation-triangle"
                :heading="number_format($counts['below']).' '.($counts['below'] === 1 ? 'product sells' : 'products sell').' below cost with this discount'"
                description="You can still save the deal. Choose “Below cost” to see them, and leave out the ones you do not want to sell at a loss." />
        @endif

        @foreach ($list['overlaps'] as $overlap)
            <x-filament::callout color="warning" icon="heroicon-o-information-circle"
                :heading="number_format($overlap['count']).' '.($overlap['count'] === 1 ? 'product is' : 'products are').' also in the deal “'.$overlap['name'].'”'"
                :description="$overlap['wins']
                    ? 'A product gets one deal at a time, and the one created first applies: “'.$overlap['name'].'” is used for them, not this deal.'
                    : 'A product gets one deal at a time, and the one created first applies: this deal is used for them.'" />
        @endforeach

        <div class="flex flex-wrap items-center gap-3">
            <div class="flex flex-wrap gap-1" role="group" aria-label="Products to show">
                @foreach ([
                    DealPriceCheck::ALL => ['All', $counts['matched']],
                    DealPriceCheck::BELOW_COST => ['Below cost', $counts['below']],
                    DealPriceCheck::EXEMPT => ['Left out', $counts['exempt']],
                ] as $key => [$label, $count])
                    @continue($key === DealPriceCheck::BELOW_COST && ! $list['costs'])
                    <button type="button" wire:click="$set('dealList', '{{ $key }}')" aria-pressed="{{ $show === $key ? 'true' : 'false' }}"
                        @class([
                            'rounded-lg px-3 py-1.5 text-sm font-medium',
                            'bg-primary-600 text-white' => $show === $key,
                            'text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5' => $show !== $key,
                        ])>
                        {{ $label }} ({{ number_format($count) }})
                    </button>
                @endforeach
            </div>

            <x-filament::input.wrapper class="min-w-56 flex-1" prefix-icon="heroicon-m-magnifying-glass">
                {{-- Enter would save the deal: this box is inside its form. --}}
                <x-filament::input type="search" wire:model.live.debounce.500ms="dealSearch" x-on:keydown.enter.prevent="true"
                    placeholder="Search these products by name, SKU or barcode" aria-label="Search these products" />
            </x-filament::input.wrapper>

            @if ($list['total'] > 0)
                @if ($show === DealPriceCheck::EXEMPT)
                    <x-filament::button size="sm" color="gray" wire:click="includeDealList">Put back all {{ number_format($list['total']) }}</x-filament::button>
                @elseif ($show === DealPriceCheck::BELOW_COST || $searching)
                    <x-filament::button size="sm" color="gray" wire:click="exemptDealList">Leave out all {{ number_format($list['total']) }}</x-filament::button>
                @endif
            @endif
        </div>

        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ number_format($counts['covered']) }} {{ $counts['covered'] === 1 ? 'product gets' : 'products get' }} this deal. Untick a product to leave it out.
            @if (! $list['priced'])
                Enter the discount above to see the prices after it.
            @endif
            @if ($counts['unknown'] > 0)
                {{ number_format($counts['unknown']) }} {{ $counts['unknown'] === 1 ? 'has' : 'have' }} no cost on file, so {{ $counts['unknown'] === 1 ? 'it' : 'they' }} cannot be checked against cost.
            @endif
        </p>

        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10" wire:loading.class="opacity-60" wire:target="dealList, dealSearch, dealPage, toggleDealProduct, exemptDealList, includeDealList">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-left text-xs text-gray-500 dark:bg-white/5 dark:text-gray-400">
                    <tr>
                        <th class="w-10 px-3 py-2"><span class="sr-only">In the deal</span></th>
                        <th class="px-3 py-2 font-medium">Product</th>
                        <th class="px-3 py-2 text-right font-medium">Selling price</th>
                        <th class="px-3 py-2 text-right font-medium">Deal price</th>
                        @if ($list['costs'])
                            <th class="px-3 py-2 text-right font-medium">Cost</th>
                            <th class="px-3 py-2 text-right font-medium">Profit</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @forelse ($list['rows'] as $row)
                        @php($below = $row->is_below && ! $row->is_exempt)
                        <tr wire:key="deal-product-{{ $row->id }}" @class(['bg-danger-50 dark:bg-danger-500/10' => $below, 'text-gray-400 dark:text-gray-500' => $row->is_exempt])>
                            <td class="px-3 py-2">
                                <x-filament::input.checkbox :checked="! $row->is_exempt" wire:key="deal-tick-{{ $row->id }}-{{ $row->is_exempt ? 0 : 1 }}"
                                    wire:click="toggleDealProduct({{ (int) $row->id }})" aria-label="{{ $row->name }} is in the deal" />
                            </td>
                            <td class="px-3 py-2">
                                <div class="font-medium">{{ $row->name }}</div>
                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ $row->sku }}
                                    @if ($below)
                                        <span class="font-semibold text-danger-600 dark:text-danger-400">· {{ (float) $row->deal_price <= 0 ? 'Sold for nothing' : 'Below cost' }}</span>
                                    @endif
                                    @if ($other = $list['elsewhere'][(int) $row->id] ?? null)
                                        <span class="text-warning-600 dark:text-warning-400">· {{ $other['wins'] ? 'Gets “'.$other['name'].'” instead' : 'Also in “'.$other['name'].'”' }}</span>
                                    @endif
                                    @unless ($row->in_stock)
                                        · Not in stock
                                    @endunless
                                </div>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ $range($row->price, $row->price_max) }}</td>
                            <td class="px-3 py-2 text-right font-medium tabular-nums">{{ $list['priced'] && ! $row->is_exempt ? $range($row->deal_price, $row->deal_price_max) : '—' }}</td>
                            @if ($list['costs'])
                                <td class="px-3 py-2 text-right tabular-nums">{{ $row->cost === null ? '—' : $money($row->cost) }}</td>
                                <td @class(['px-3 py-2 text-right tabular-nums', 'font-semibold text-danger-600 dark:text-danger-400' => $below])>
                                    {{ $list['priced'] && ! $row->is_exempt && $row->margin !== null ? $money($row->margin) : '—' }}
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-3 py-6 text-center text-gray-500 dark:text-gray-400">
                                {{ $searching ? 'No product here matches that search.' : match ($show) {
                                    DealPriceCheck::BELOW_COST => 'No product sells below cost with this discount.',
                                    DealPriceCheck::EXEMPT => 'No product is left out.',
                                    default => 'There are no products in what you chose.',
                                } }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($list['pages'] > 1)
            <div class="flex items-center justify-between gap-3 text-sm text-gray-500 dark:text-gray-400">
                <span>{{ number_format(($this->dealPage - 1) * $list['perPage'] + 1) }}–{{ number_format(min($list['total'], $this->dealPage * $list['perPage'])) }} of {{ number_format($list['total']) }}</span>
                <div class="flex gap-2">
                    <x-filament::button size="sm" color="gray" :disabled="$this->dealPage <= 1" wire:click="$set('dealPage', {{ $this->dealPage - 1 }})">Previous</x-filament::button>
                    <x-filament::button size="sm" color="gray" :disabled="$this->dealPage >= $list['pages']" wire:click="$set('dealPage', {{ $this->dealPage + 1 }})">Next</x-filament::button>
                </div>
            </div>
        @endif
    @endif
</div>
