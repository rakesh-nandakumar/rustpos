{{--
    The "Free codes" window's list - see App\Filament\Forms\Components\BarcodeSlotPicker
    and App\Services\BarcodeSlots.

    Each free code is a submit button: clicking it sets this field with a
    DEFERRED `$wire.$set()` (no request of its own) and submits the window's
    form, so the code rides along with that one request and the action puts it
    in the Barcode box. A series button sets the search instead, live.
--}}
@php
    $statePath = $getStatePath();
    $chip = 'rounded-md border border-gray-300 bg-white px-2 py-0.5 font-mono text-xs text-gray-700 transition hover:border-primary-500 hover:bg-primary-50 hover:text-primary-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:border-white/15 dark:bg-white/5 dark:text-gray-200 dark:hover:border-primary-400 dark:hover:bg-primary-500/10 dark:hover:text-primary-300';
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    {{-- Dimmed, and not clickable, while a new search loads: no picking from the list it replaces. --}}
    <div class="space-y-5" wire:loading.delay.class="pointer-events-none opacity-50">
        @if (filled($lookup['message']))
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $lookup['message'] }}</p>
        @endif

        @if ($lookup['series'] !== [])
            <div class="space-y-2">
                <p class="text-sm text-gray-600 dark:text-gray-300">Pick a series to see its slots:</p>

                <div class="flex flex-wrap gap-2">
                    @foreach ($lookup['series'] as $series)
                        <button
                            type="button"
                            x-on:click="$wire.$set(@js($searchStatePath), @js($series['prefix']))"
                            class="{{ $chip }}"
                        >
                            {{ $series['prefix'] }}
                            <span class="text-gray-400 dark:text-gray-500">{{ number_format($series['codes']) }}</span>
                        </button>
                    @endforeach
                </div>
            </div>
        @endif

        @foreach ($lookup['results'] as $result)
            <section class="space-y-2" wire:key="barcode-slots-{{ $result['prefix'] }}">
                <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                    <h3 class="font-mono text-base font-semibold text-gray-950 dark:text-white">{{ $result['prefix'] }}</h3>

                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        {{ number_format($result['used']) }} {{ \Illuminate\Support\Str::plural('code', $result['used']) }} in use, the highest {{ $result['top'] }}
                        @if ($result['strays'] !== [])
                            - left out, far above the rest: {{ implode(', ', array_slice($result['strays'], 0, 3)) }}{{ count($result['strays']) > 3 ? '…' : '' }}
                        @endif
                    </p>
                </div>

                @if ($result['slots'] === [])
                    <p class="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-600 dark:bg-white/5 dark:text-gray-300">
                        {{ $result['empty'] }} Start a new slot below, or change the search or the switches above.
                    </p>
                @else
                    <div class="max-h-96 overflow-auto rounded-lg border border-gray-200 dark:border-white/10">
                        <table class="w-full text-left text-sm">
                            <thead class="sticky top-0 bg-gray-50 text-xs text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                                <tr>
                                    <th class="px-3 py-2 font-medium">Slot</th>
                                    @if ($showSuppliers)
                                        <th class="min-w-40 px-3 py-2 font-medium">Supplier</th>
                                    @endif
                                    <th class="min-w-32 px-3 py-2 font-medium">Sub category</th>
                                    <th class="px-3 py-2 text-right font-medium">Used</th>
                                    <th class="px-3 py-2 font-medium">Free codes - click one to use it</th>
                                </tr>
                            </thead>

                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($result['slots'] as $slot)
                                    <tr
                                        @class([
                                            'align-top',
                                            'bg-primary-50/60 dark:bg-primary-500/10' => $productSupplierId !== null && $slot['supplier_id'] === $productSupplierId,
                                        ])
                                    >
                                        <td class="whitespace-nowrap px-3 py-2 font-mono text-gray-950 dark:text-white">{{ $slot['range'] }}</td>
                                        @if ($showSuppliers)
                                            <td class="px-3 py-2 text-gray-700 dark:text-gray-200">{{ $slot['supplier'] }}</td>
                                        @endif
                                        <td class="px-3 py-2 text-gray-500 dark:text-gray-400">{{ $slot['sub_categories'] !== '' ? $slot['sub_categories'] : '—' }}</td>
                                        <td class="px-3 py-2 text-right tabular-nums text-gray-700 dark:text-gray-200">{{ $slot['used'] }}</td>
                                        <td class="px-3 py-2">
                                            @if ($slot['free_count'] === 0)
                                                <span class="text-xs text-gray-400 dark:text-gray-500">Full</span>
                                            @else
                                                <div class="flex flex-wrap items-center gap-1">
                                                    @foreach ($slot['codes'] as $code)
                                                        <button
                                                            type="submit"
                                                            x-on:click="$wire.$set(@js($statePath), @js($code), false)"
                                                            class="{{ $chip }}"
                                                        >{{ $code }}</button>
                                                    @endforeach

                                                    @if ($slot['free_count'] > count($slot['codes']))
                                                        <span class="text-xs text-gray-500 dark:text-gray-400">
                                                            {{ number_format($slot['free_count']) }} free: {{ \Illuminate\Support\Str::limit($slot['free'], 70) }}
                                                        </span>
                                                    @endif
                                                </div>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if ($result['matching'] > count($result['slots']))
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            Showing {{ count($result['slots']) }} of {{ number_format($result['matching']) }} slots. Add the start of a number ({{ $result['prefix'] }}9) @if ($showSuppliers)or a supplier's name @endif to the search to find the rest.
                        </p>
                    @endif
                @endif

                @if ($result['new'] !== null)
                    <div class="flex flex-wrap items-center gap-2 rounded-lg border border-dashed border-gray-300 px-3 py-2 dark:border-white/20">
                        <span class="text-sm text-gray-700 dark:text-gray-200">
                            No room? Start a new slot: <span class="font-mono">{{ $result['new']['range'] }}</span> - no product uses any of these codes.
                        </span>

                        <button
                            type="submit"
                            x-on:click="$wire.$set(@js($statePath), @js($result['new']['first']), false)"
                            class="{{ $chip }}"
                        >{{ $result['new']['first'] }}</button>
                    </div>
                @endif
            </section>
        @endforeach
    </div>
</x-dynamic-component>
