@if ($paginator->hasPages())
    <nav aria-label="Pagination" class="flex items-center justify-between mt-6">
        <div class="text-xs text-gray-500 uppercase tracking-wider">
            <span class="text-gray-300 font-semibold">{{ $paginator->firstItem() }}-{{ $paginator->lastItem() }}</span>
            of {{ $paginator->total() }}
        </div>

        <div class="flex items-center gap-1">
            {{-- Previous --}}
            @if ($paginator->onFirstPage())
                <span class="w-8 h-8 flex items-center justify-center rounded-full text-gray-600 bg-gray-800/30 cursor-not-allowed opacity-30">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 bg-gray-800 hover:bg-blue-600 hover:text-white transition-all duration-300 hover:scale-110">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </a>
            @endif

            {{-- ALL Pages --}}
            @foreach ($paginator->getUrlRange(1, $paginator->lastPage()) as $url => $page)
                @if ($page == $paginator->currentPage())
                    <span class="w-8 h-8 flex items-center justify-center rounded-full text-sm font-bold text-white bg-blue-500 shadow-lg shadow-blue-500/40 ring-2 ring-blue-500/30">
                        {{ $page }}
                    </span>
                @else
                    <a href="{{ $url }}" class="w-8 h-8 flex items-center justify-center rounded-full text-sm font-medium text-gray-300 bg-gray-800 hover:bg-gray-700 hover:text-white transition-all duration-300 hover:scale-105">
                        {{ $page }}
                    </a>
                @endif
            @endforeach

            {{-- Next --}}
            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" class="w-8 h-8 flex items-center justify-center rounded-full text-gray-400 bg-gray-800 hover:bg-blue-600 hover:text-white transition-all duration-300 hover:scale-110">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                    </svg>
                </a>
            @else
                <span class="w-8 h-8 flex items-center justify-center rounded-full text-gray-600 bg-gray-800/30 cursor-not-allowed opacity-30">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                    </svg>
                </span>
            @endif
        </div>
    </nav>
@endif
