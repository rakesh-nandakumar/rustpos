{{--
    Master Control → tenant → Data ({@see \App\Filament\Central\Resources\TenantResource\Pages\ManageTenantData}).
    Select categories (with their filters) → preview exactly what goes →
    confirm with password + countdown; History lists every purge with its
    backup, downloadable and restorable until it expires.
--}}
<x-filament-panels::page>
    <x-filament::tabs>
        <x-filament::tabs.item
            :active="$tab !== 'history'"
            icon="heroicon-m-circle-stack"
            wire:click="showTab('select')"
        >
            Select data
        </x-filament::tabs.item>

        <x-filament::tabs.item
            :active="$tab === 'history'"
            icon="heroicon-m-clock"
            wire:click="showTab('history')"
        >
            History
        </x-filament::tabs.item>
    </x-filament::tabs>

    @if ($tab === 'select')
        <x-filament::section compact>
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs font-semibold text-gray-500 dark:text-gray-400">Quick select:</span>

                <x-filament::button size="xs" color="gray" wire:click="quickSelect">
                    All transactional (keep catalogue &amp; stock)
                </x-filament::button>

                <x-filament::button size="xs" color="gray" wire:click="clearSelection">
                    Clear all
                </x-filament::button>

                @foreach ($this->catalog as $module)
                    @if (collect($module['categories'])->contains('quick_select', true))
                        <x-filament::button size="xs" color="gray" wire:click="quickSelect('{{ $module['key'] }}')">
                            {{ $module['label'] }} transactional
                        </x-filament::button>
                    @endif
                @endforeach
            </div>
        </x-filament::section>

        @foreach ($this->catalog as $module)
            <x-filament::section :heading="$module['label']" wire:key="module-{{ $module['key'] }}">
                <div class="grid gap-3 md:grid-cols-2">
                    @foreach ($module['categories'] as $category)
                        @php($on = (bool) ($selected[$category['key']] ?? false))

                        <div
                            wire:key="category-{{ $category['key'] }}"
                            @class([
                                'rounded-xl border p-3 transition',
                                'border-primary-500 bg-primary-50 dark:border-primary-400 dark:bg-primary-500/10' => $on,
                                'border-gray-200 hover:border-gray-300 dark:border-white/10 dark:hover:border-white/20' => ! $on,
                            ])
                        >
                            <label class="flex cursor-pointer items-start gap-3">
                                <x-filament::input.checkbox
                                    class="mt-0.5"
                                    wire:model.live="selected.{{ $category['key'] }}"
                                />

                                <span class="min-w-0 flex-1">
                                    <span class="flex flex-wrap items-center gap-2">
                                        <span class="text-sm font-semibold text-gray-950 dark:text-white">{{ $category['label'] }}</span>

                                        @if ($category['master'])
                                            <x-filament::badge color="danger" size="sm" icon="heroicon-m-shield-exclamation">
                                                Master data
                                            </x-filament::badge>
                                        @endif

                                        <span class="ms-auto text-xs font-medium text-gray-500 dark:text-gray-400">
                                            {{ number_format($category['count']) }} {{ \Illuminate\Support\Str::plural('row', $category['count']) }}
                                        </span>
                                    </span>

                                    <span class="mt-1 block text-xs leading-snug text-gray-500 dark:text-gray-400">
                                        {{ $category['description'] }}
                                    </span>
                                </span>
                            </label>

                            @if ($on && $category['filters'] !== [])
                                <div class="mt-3 space-y-3 ps-7">
                                    @foreach ($category['filters'] as $filter)
                                        <div wire:key="filter-{{ $category['key'] }}-{{ $filter['key'] }}">
                                            <p class="mb-1 text-xs font-medium text-gray-700 dark:text-gray-300">{{ $filter['label'] }}</p>

                                            @if ($filter['type'] === 'date')
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <x-filament::input.wrapper class="w-44">
                                                        <x-filament::input
                                                            type="date"
                                                            aria-label="{{ $filter['label'] }} from"
                                                            wire:model="filters.{{ $category['key'] }}.{{ $filter['key'] }}.from"
                                                        />
                                                    </x-filament::input.wrapper>

                                                    <span class="text-xs text-gray-500 dark:text-gray-400">to</span>

                                                    <x-filament::input.wrapper class="w-44">
                                                        <x-filament::input
                                                            type="date"
                                                            aria-label="{{ $filter['label'] }} to"
                                                            wire:model="filters.{{ $category['key'] }}.{{ $filter['key'] }}.to"
                                                        />
                                                    </x-filament::input.wrapper>
                                                </div>
                                            @else
                                                <div class="flex flex-wrap gap-1.5">
                                                    @forelse ($filter['options'] as $option)
                                                        <label
                                                            wire:key="option-{{ $category['key'] }}-{{ $filter['key'] }}-{{ $option['id'] }}"
                                                            class="cursor-pointer rounded-full border border-gray-300 bg-white px-2.5 py-0.5 text-xs font-medium text-gray-700 transition has-checked:border-primary-500 has-checked:bg-primary-100 has-checked:text-primary-800 dark:border-white/15 dark:bg-white/5 dark:text-gray-300 dark:has-checked:border-primary-400 dark:has-checked:bg-primary-500/20 dark:has-checked:text-primary-200"
                                                        >
                                                            <input
                                                                type="checkbox"
                                                                class="sr-only"
                                                                value="{{ $option['id'] }}"
                                                                wire:model="filters.{{ $category['key'] }}.{{ $filter['key'] }}"
                                                            />
                                                            {{ $option['name'] }}
                                                        </label>
                                                    @empty
                                                        <span class="text-xs text-gray-400 dark:text-gray-500">No options</span>
                                                    @endforelse
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach

                                    <p class="text-xs text-gray-400 dark:text-gray-500">Leave a filter empty to include everything.</p>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </x-filament::section>
        @endforeach

        <div class="flex flex-wrap items-center justify-between gap-3">
            <span class="text-sm text-gray-500 dark:text-gray-400">
                {{ $this->selectedCount() }} {{ $this->selectedCount() === 1 ? 'category' : 'categories' }} selected
            </span>

            <x-filament::button
                icon="heroicon-m-eye"
                wire:click="preview"
                :disabled="$this->selectedCount() === 0"
            >
                Preview deletion
            </x-filament::button>
        </div>

        @if ($previewError)
            <x-filament::callout
                color="danger"
                icon="heroicon-o-x-circle"
                heading="Nothing was previewed"
                :description="$previewError"
            />
        @endif
    @elseif ($tab === 'preview' && $plan !== null)
        <x-filament::section heading="Deletion preview">
            @include('filament.central.tenant.data.plan-preview', ['plan' => $plan])
        </x-filament::section>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <x-filament::button color="gray" icon="heroicon-m-arrow-left" wire:click="showTab('select')">
                Back to selection
            </x-filament::button>

            {{ $this->purgeAction }}
        </div>
    @else
        {{ $this->table }}
    @endif

    {{--
        A page that implements HasTable leaves the action modals to its table,
        which only renders on the History tab — without this the purge
        confirmation would have nowhere to open. Renders once per request:
        skipped when the table already rendered them.
    --}}
    <x-filament-actions::modals />
</x-filament-panels::page>
