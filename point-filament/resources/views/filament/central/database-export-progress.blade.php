<x-filament-panels::page>
    <div @if (! $operation->isFinished()) wire:poll.2s="refreshProgress" @endif>
        <x-filament::section heading="{{ \Illuminate\Support\Str::headline($operation->stage) }}">
            <div class="space-y-4" role="status" aria-live="polite">
                @php
                    $percent = $operation->total_rows > 0 ? min(100, floor($operation->processed_rows * 100 / $operation->total_rows)) : 0;
                    $elapsed = $operation->started_at ? max(1, (int) $operation->started_at->diffInSeconds(now())) : 0;
                    $copying = str_starts_with($operation->stage, 'Exporting ');
                    $remaining = $copying && $elapsed >= 5 && $operation->processed_rows > 0
                        ? (int) ceil(($operation->total_rows - $operation->processed_rows) * $elapsed / $operation->processed_rows) : null;
                @endphp

                @if ($operation->status === 'queued')
                    <p>Your export request is saved and waiting to start. You can cancel it or leave this page; it will continue in the background.</p>
                    @if ($operation->created_at->diffInSeconds(now()) > 30)
                        <p class="text-sm text-gray-500">Still waiting for an available export worker. If this continues, ask your system operator to check the export worker.</p>
                    @endif
                @elseif ($operation->status === 'running' || $operation->status === 'cancelling')
                    <progress max="100" value="{{ $percent }}" class="w-full h-4" aria-label="Database rows written to SQL">{{ $percent }}%</progress>
                    <p>{{ number_format($operation->processed_rows) }} of {{ number_format($operation->total_rows) }} rows written ({{ $percent }}%).</p>
                    <p class="text-sm text-gray-500">{{ number_format($operation->bytes / 1048576, 1) }} MiB written · {{ number_format($elapsed) }} seconds elapsed</p>
                    @if ($remaining !== null && $remaining > 0)
                        <p>About {{ $remaining < 60 ? $remaining.' seconds' : ceil($remaining / 60).' minutes' }} of row writing remaining, followed by saving and verification. This estimate updates with actual throughput.</p>
                    @elseif ($copying)
                        <p>Calculating remaining time from actual throughput…</p>
                    @elseif ($operation->processed_rows && $operation->processed_rows === $operation->total_rows)
                        <p>All rows are written. The archive is being finalized, saved and verified before download.</p>
                    @endif
                    <p class="text-sm text-gray-500">You can leave this page and return later. Normal business activity can continue during export.</p>
                @elseif ($operation->status === 'completed')
                    <p>Your verified database backup is ready. Use <strong>Download SQL</strong> above. It is also available in Database Backups.</p>
                    <p>{{ number_format($operation->processed_rows) }} rows · {{ number_format($operation->bytes / 1048576, 1) }} MiB</p>
                @elseif ($operation->status === 'cancelled')
                    <p>The export was cancelled. No partial backup is available for download. Your business data is unchanged.</p>
                @else
                    <p class="text-danger-600">{{ $operation->error }}</p>
                    <p>Your business data is unchanged. Return to the business database page to retry.</p>
                @endif
                <p class="text-sm text-gray-500">Export reference: {{ $operation->id }}</p>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
