@props(['text' => ''])

<div
    x-data="{ open: false }"
    x-on:click="open = ! open"
    @class([
        'fi-table-info-box',
        'flex flex-col gap-2 rounded-lg border border-gray-200 bg-gray-50/80 px-3 py-2 text-sm leading-snug text-gray-600 dark:border-white/10 dark:bg-white/5 dark:text-gray-300',
        'cursor-pointer select-none overflow-hidden' => true,
    ])
    role="button"
    tabindex="0"
    aria-expanded="false"
    x-bind:aria-expanded="open"
    x-on:keydown.enter.stop="open = ! open"
    x-on:keydown.space.stop="open = ! open"
    transition-all duration-350 ease-out
    style="max-height: 36px"
    :style="open ? 'max-height: 120px' : 'max-height: 36px'"
>
    <!-- Always visible: compact header row with icon, label and toggle chevron -->
    <div class="flex items-center gap-2 w-full">
        <x-filament::icon icon="heroicon-m-information-circle" class="mt-0.5 shrink-0 h-4 w-4 text-primary-500 dark:text-primary-400" />
        <span class="font-semibold text-gray-700 dark:text-gray-200">Information</span>
        <span
            class="ml-auto shrink-0 text-gray-400 transition-transform duration-350"
            :class="open ? '-rotate-180' : ''"
        >
            <x-filament::icon icon="heroicon-m-chevron-down" class="h-3.5 w-3.5" />
        </span>
    </div>

    <!-- Expandable body: full explanation, revealed with a downward slide + fade -->
    <div
        x-show="open"
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="opacity-0 -translate-y-1"
        x-transition:enter-end="opacity-100 translate-y-0"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="opacity-100 translate-y-0"
        x-transition:leave-end="opacity-0 -translate-y-1"
        class="mt-2 text-gray-600 dark:text-gray-300"
    >
        <span>{{ $text }}</span>
    </div>
</div>
