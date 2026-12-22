{{--
    Modal content of the History table's "Restore…" action: the dry-run report
    of {@see \App\Services\Tenancy\DataPurge\DataRestoreService::check()}, run
    when the modal opens. Nothing has been changed while this is shown.
--}}
@if ($error)
    <x-filament::callout
        color="danger"
        icon="heroicon-o-x-circle"
        heading="This backup cannot be restored"
        :description="$error"
    />
@elseif ($report)
    @php
        $renumbered = $report['renumbered']['total'] ?? 0;
        $skipped = $report['skipped']['total'] ?? 0;
    @endphp

    <div class="space-y-3 text-sm">
        <div class="rounded-lg bg-primary-50 px-4 py-2 text-primary-800 dark:bg-primary-500/10 dark:text-primary-300">
            <span class="font-bold">{{ number_format($report['total_restored']) }}</span> records would be restored.
            @if ($renumbered > 0)
                {{ number_format($renumbered) }} document number(s) will be renumbered because they were reissued since the purge.
            @endif
            @if ($skipped > 0)
                <span class="text-warning-700 dark:text-warning-400">{{ number_format($skipped) }} record(s) cannot be restored.</span>
            @endif
        </div>

        @if ($renumbered > 0)
            <details>
                <summary class="cursor-pointer text-xs font-semibold text-gray-500 dark:text-gray-400">Renumbered ({{ number_format($renumbered) }})</summary>
                <ul class="mt-1 space-y-0.5 ps-4 text-xs text-gray-600 dark:text-gray-300">
                    @foreach (array_slice($report['renumbered']['samples'], 0, 20) as $sample)
                        <li><code>{{ $sample['from'] }}</code> → <code>{{ $sample['to'] }}</code></li>
                    @endforeach
                </ul>
            </details>
        @endif

        @if ($skipped > 0)
            <details>
                <summary class="cursor-pointer text-xs font-semibold text-warning-700 dark:text-warning-400">Cannot be restored ({{ number_format($skipped) }})</summary>
                <ul class="mt-1 space-y-0.5 ps-4 text-xs text-gray-600 dark:text-gray-300">
                    @foreach (array_slice($report['skipped']['samples'], 0, 20) as $sample)
                        <li>{{ $sample['reason'] }}</li>
                    @endforeach
                </ul>
            </details>
        @endif

        <p class="text-xs text-gray-500 dark:text-gray-400">Anything the tenant has entered since the purge is left exactly as it is.</p>

        @include('filament.central.tenant.data.confirm-countdown', ['seconds' => $seconds])
    </div>
@endif
