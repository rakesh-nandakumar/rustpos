<div class="flex min-h-20 items-center gap-4 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
    @if (filled($url))
        <img src="{{ $url }}" alt="Current logo" class="max-h-16 max-w-48 object-contain">
        <span class="text-sm text-gray-500 dark:text-gray-400">Current logo</span>
    @else
        <span class="text-sm text-gray-500 dark:text-gray-400">No logo uploaded.</span>
    @endif
</div>
