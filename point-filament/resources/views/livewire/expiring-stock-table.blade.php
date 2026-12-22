<div class="pm-table-container">
    <div class="vx-table-header">
        <div class="vx-th-wrap">
            <span class="vx-th-icon">
                <svg viewBox="0 0 20 20" fill="currentColor" width="18" height="18"><path fill-rule="evenodd" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" clip-rule="evenodd"/></svg>
            </span>
            <span>Expiring Stock</span>
        </div>
        @if ($batches->isEmpty())
            <p class="vx-description">No expiring stock in the next {{ $windowDays }} days.</p>
        @else
            <div class="vx-pills">
                <span class="vx-pill vx-pill-warn">{{ $batches->count() }} batches expiring</span>
                @php
                    $expiredCount = $batches->filter(fn ($b) => $today->diffInDays($b->expiry_date, false) < 0)->count();
                @endphp
                @if ($expiredCount > 0)
                    <span class="vx-pill vx-pill-out">{{ $expiredCount }} expired</span>
                @endif
                <span class="vx-pill vx-pill-mute">Window: {{ $windowDays }} days</span>
            </div>
        @endif
    </div>

    @if ($batches->isEmpty())
        <div class="vx-empty">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" width="48" height="48">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
            </svg>
            <p class="vx-empty-title">All good</p>
            <p class="vx-empty-sub">No stock expiring in the next {{ $windowDays }} days.</p>
        </div>
    @else
        <table class="pm-data-table">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>SKU</th>
                    <th>Batch</th>
                    <th>Expiry</th>
                    <th>Days</th>
                    <th>Quantity</th>
                    <th>Value</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($batches as $batch)
                    @php
                        [$status, $statusLabel, $statusColor, $statusIcon] = $this->getExpiryStatus($batch, $today);
                        $days = (int) $today->diffInDays($batch->expiry_date, false);
                        $value = (float) $batch->available_quantity * (float) ($batch->batch_cost ?? 0);
                        $pct = $days < 0 ? 100 : max(4, round((1 - $days / $windowDays) * 100));
                    @endphp
                    <tr class="fi-ta-row vx-row vx-row-{{ $status }}">
                        <td>
                            <div style="display:flex;align-items:center;gap:0.5rem;">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" width="18" height="18" class="text-primary-500">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 7.5l-9-5.25L3 7.5m18 0l-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9" />
                                </svg>
                                <span style="font-weight:700;">{{ $batch->product?->name ?? '—' }}</span>
                            </div>
                        </td>
                        <td>
                            @if ($batch->product?->sku)
                                <span style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:0.75rem;padding:0.15rem 0.5rem;border-radius:999px;background:rgb(100 116 139 / .14);color:rgb(100 116 139);">{{ $batch->product->sku }}</span>
                            @else
                                <span style="color:rgb(100 116 139);">—</span>
                            @endif
                        </td>
                        <td>
                            <span style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:0.75rem;color:rgb(100 116 139);">{{ $batch->internal_batch_number }}</span>
                        </td>
                        <td style="color:rgb(100 116 139);">{{ $batch->expiry_date?->format('M d, Y') }}</td>
                        <td>
                            <span style="display:inline-flex;align-items:center;gap:0.25rem;padding:0.15rem 0.5rem;border-radius:999px;font-size:0.72rem;font-weight:700;color:{{ $statusColor === 'danger' ? '#e11d48' : '#d97706' }};background:{{ $statusColor === 'danger' ? 'rgb(244 63 94 / .14)' : 'rgb(245 158 11 / .14)' }};border:1px solid {{ $statusColor === 'danger' ? 'rgb(244 63 94 / .3)' : 'rgb(245 158 11 / .3)' }};">
                                @if ($statusIcon === 'heroicon-m-x-circle')
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" width="12" height="12"><path stroke-linecap="round" stroke-linejoin="round" d="m9.75 9.75 4.5 4.5m0-4.5-4.5 4.5M21 12a9 9 0 1 1-18 0 9 9 0 0118 0Z" /></svg>
                                @elseif ($statusIcon === 'heroicon-m-exclamation-triangle')
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" width="12" height="12"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" /></svg>
                                @else
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" width="12" height="12"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0118 0" /></svg>
                                @endif
                                {{ $this->getDaysText($days) }}
                            </span>
                        </td>
                        <td style="text-align:right;font-weight:700;">
                            {{ \App\Support\Quantity::format($batch->available_quantity, $batch->product?->baseUnit) }}
                        </td>
                        <td style="text-align:right;color:rgb(100 116 139);">
                            Rs. {{ number_format($value, 2) }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        
        <!-- Custom Livewire Pagination -->
        <div class="pm-pagination">
            @if($batches->hasPages())
                <button wire:click="gotoPage({{ $batches->currentPage() - 1 }})" {{ $batches->onFirstPage() ? 'disabled' : '' }} class="pm-page-btn pm-page-btn-prev">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" /></svg>
                    Previous
                </button>
                @php
                    $currentPage = $batches->currentPage();
                    $lastPage = $batches->lastPage();
                    $start = max(1, $currentPage - 2);
                    $end = min($lastPage, $currentPage + 2);
                @endphp
                @if($start > 1)
                    <button wire:click="gotoPage(1)" class="pm-page-btn">1</button>
                    @if($start > 2)
                        <span class="pm-page-ellipsis">...</span>
                    @endif
                @endif
                @for($i = $start; $i <= $end; $i++)
                    @if($i == $currentPage)
                        <span class="pm-page-btn pm-page-btn-active" style="background: linear-gradient(135deg, #3b82f6, #2563eb) !important; border-color: #3b82f6 !important; color: #fff !important; font-weight: 700 !important; transform: scale(1.1) !important; box-shadow: 0 4px 12px -4px rgb(59 130 246 / 0.5) !important;">{{ $i }}</span>
                    @else
                        <button wire:click="gotoPage({{ $i }})" class="pm-page-btn">{{ $i }}</button>
                    @endif
                @endfor
                @if($end < $lastPage)
                    @if($end < $lastPage - 1)
                        <span class="pm-page-ellipsis">...</span>
                    @endif
                    <button wire:click="gotoPage({{ $lastPage }})" class="pm-page-btn">{{ $lastPage }}</button>
                @endif
                <button wire:click="gotoPage({{ $batches->currentPage() + 1 }})" {{ $batches->hasMorePages() ? '' : 'disabled' }} class="pm-page-btn pm-page-btn-next">
                    Next
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" /></svg>
                </button>
            @endif
        </div>
    @endif
</div>

<style>
    .pm-table-container { background: #1f2937; border-radius: 1rem; padding: 1rem; }
    .pm-data-table { width: 100%; border-collapse: collapse; }
    .pm-data-table th { text-align: left; padding: 0.75rem; border-bottom: 2px solid #374151; font-weight: 600; color: #e5e7eb; }
    .pm-data-table td { padding: 0.75rem; border-bottom: 1px solid #374151; color: #d1d5db; }
    .pm-data-table tr:hover { background: #374151; }

    .vx-table-header { display: flex; align-items: center; gap: .85rem; margin-bottom: .9rem; justify-content: space-between; }
    .vx-th-wrap { display: inline-flex; align-items: center; gap: .65rem; }
    .vx-th-icon {
        display: grid; place-items: center; width: 2rem; height: 2rem; border-radius: .6rem; color: #fff;
        background: linear-gradient(135deg, #f97316, #f43f5e);
        box-shadow: 0 8px 16px -8px rgb(244 63 94 / .7);
    }
    .vx-description { font-size: .8rem; color: #9ca3af; }

    .vx-pills { display: flex; flex-wrap: wrap; gap: .4rem; }
    .vx-pill { padding: .15rem .65rem; font-size: .72rem; font-weight: 700; border-radius: 999px; border: 1px solid transparent; }
    .vx-pill-warn { color: #d97706; background: rgb(245 158 11 / .14); border-color: rgb(245 158 11 / .3); }
    .vx-pill-out { color: #e11d48; background: rgb(244 63 94 / .14); border-color: rgb(244 63 94 / .3); }
    .vx-pill-mute { color: rgb(100 116 139); background: rgb(148 163 184 / .14); border-color: rgb(148 163 184 / .25); }

    .vx-empty { text-align: center; padding: 2rem 1rem; }
    .vx-empty-title { font-weight: 700; color: #d1d5db; }
    .vx-empty-sub { font-size: .82rem; color: #9ca3af; margin-top: .25rem; }

    /* Modern pagination */
    .pm-pagination { display: flex; gap: 0.5rem; justify-content: center; margin-top: 1rem; align-items: center; }
    .pm-page-btn {
        width: 40px; height: 40px; border-radius: 999px;
        display: inline-flex; align-items: center; justify-content: center;
        font-size: 0.875rem; font-weight: 600;
        background: #374151; border: 1px solid #4b5563;
        color: #d1d5db; cursor: pointer;
        transition: all 0.2s ease;
    }
    .pm-page-btn:hover:not(:disabled) { background: #4b5563; color: #f3f4f6; }
    .pm-page-btn:disabled { opacity: 0.3; cursor: not-allowed; }
    .pm-page-btn-active {
        background: linear-gradient(135deg, #3b82f6, #2563eb); border-color: #3b82f6; color: #fff;
        box-shadow: 0 4px 12px -4px rgb(59 130 246 / 0.5);
        font-weight: 700;
        transform: scale(1.1);
    }
    .pm-page-btn-prev, .pm-page-btn-next {
        width: auto; padding: 0 1rem; gap: 0.5rem;
    }
    .pm-page-ellipsis {
        width: 40px; height: 40px;
        display: inline-flex; align-items: center; justify-content: center;
        font-size: 0.875rem; color: #9ca3af;
    }

    /* Low stock row styles from vx-stats-css */
    .fi-ta-row.vx-row > td:first-child { position: relative; }
    .fi-ta-row.vx-row > td:first-child::before {
        content: ""; position: absolute; inset: 0 auto 0 0; width: 4px;
        background: var(--vx-edge, #f97316);
    }
    .fi-ta-row.vx-row-low { --vx-edge: #f59e0b; background: rgb(245 158 11 / .05); }
    .fi-ta-row.vx-row-crit { --vx-edge: #f97316; background: rgb(249 115 22 / .07); }
    .fi-ta-row.vx-row-out { --vx-edge: #f43f5e; background: rgb(244 63 94 / .08); }
    .fi-ta-row.vx-row:hover { background: color-mix(in srgb, var(--primary-500) 10%, transparent); }
</style>
