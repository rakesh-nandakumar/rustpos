<div class="space-y-4">
    @if (! $available)
        <p>Device sessions are available when database session storage is enabled.</p>
    @else
        @forelse ($sessions as $session)
            <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                <p class="break-words text-sm font-medium">{{ $session['user_agent'] ?: 'Unknown device' }}</p>
                <p class="mt-1 text-sm">IP address: {{ $session['ip_address'] ?: 'Unknown' }}</p>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    Last active {{ $session['last_active'] }}
                    @if ($session['is_current'])
                        <span class="font-medium">· This device</span>
                    @endif
                </p>
            </div>
        @empty
            <p>No active sessions.</p>
        @endforelse
    @endif
</div>
