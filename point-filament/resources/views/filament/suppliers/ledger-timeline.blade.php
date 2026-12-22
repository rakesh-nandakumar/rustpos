@php
    use App\Models\Lookups\LedgerEntryType;
    use App\Services\CurrentContext;
    use Illuminate\Support\Str;

    $record = $getRecord();
    $currency = app(CurrentContext::class)->currencyCode();

    $debitId = LedgerEntryType::idOf(LedgerEntryType::DEBIT);
    $creditId = LedgerEntryType::idOf(LedgerEntryType::CREDIT);

    // Credit = green (supplier owes us, asset), debit = red (we owe supplier, liability)
    $positiveTypeId = $creditId;

    $entries = $record->ledgers()->reorder()
        ->orderBy('created_at')->orderBy('id')
        ->limit(100)->get();

    // Works out what kind of transaction this is from reference_type and reference_number.
    $classify = function ($entry) use ($creditId) {
        $refType = $entry->reference_type;
        $refNumber = (string) $entry->reference_number;

        if ($refNumber === 'OPENING') {
            return ['Opening Balance', 'heroicon-o-flag'];
        }

        if ($refNumber === 'SUPPLIER-ADJ') {
            return ['Supplier Adjustment', 'heroicon-o-adjustments-horizontal'];
        }

        if ($refType && str_contains($refType, 'ReturnGrn')) {
            return ['Purchase Return', 'heroicon-o-arrow-uturn-left'];
        }

        if ($refType && str_contains($refType, 'SupplierInvoice')) {
            return ['Supplier Invoice', 'heroicon-o-document-text'];
        }

        if ($refType && str_contains($refType, 'Grn')) {
            return ['GRN', 'heroicon-o-clipboard-document-check'];
        }

        if ($entry->ledger_entry_type_id === $creditId) {
            return ['Payment', 'heroicon-o-banknotes'];
        }

        return ['Adjustment', 'heroicon-o-adjustments-horizontal'];
    };
@endphp

<style>
    .tl-empty {
        padding: 2rem 1rem; text-align: center; font-size: .85rem; opacity: .55;
        border: 1px dashed rgba(128,128,128,.3); border-radius: .9rem;
    }

    .tl { position: relative; }
    .tl-row {
        position: relative; display: grid;
        grid-template-columns: 7.5rem 2.5rem minmax(0, 1fr);
        column-gap: .25rem; padding-bottom: 1.25rem;
    }
    .tl-row:last-child { padding-bottom: 0; }

    /* ---- date column ---- */
    .tl-when { text-align: right; padding-top: .15rem; padding-right: .5rem; }
    .tl-day { font-size: 1.05rem; font-weight: 700; line-height: 1.2; }
    .tl-mon { font-size: .75rem; font-weight: 500; opacity: .7; }
    .tl-time {
        display: inline-block; margin-top: .3rem; padding: .1rem .5rem; border-radius: 9999px;
        font-size: .68rem; font-weight: 500; background: rgba(128,128,128,.14); opacity: .85;
    }

    /* ---- rail + marker ---- */
    .tl-rail { position: relative; display: flex; justify-content: center; }
    .tl-rail::before {
        content: ''; position: absolute; top: 0; bottom: -1.25rem; left: 50%; width: 2px; transform: translateX(-50%);
        background: rgba(128,128,128,.28);
    }
    .tl-row:first-child .tl-rail::before { top: 1.1rem; }
    .tl-row:last-child .tl-rail::before  { bottom: calc(100% - 1.1rem); }
    .tl-row:only-child .tl-rail::before  { display: none; }
    .tl-marker {
        position: relative; z-index: 1; margin-top: .1rem;
        width: 2.1rem; height: 2.1rem; border-radius: 9999px;
        display: flex; align-items: center; justify-content: center;
        background: rgb(var(--c)); color: #fff;
        box-shadow: 0 0 0 4px rgba(var(--c), .18);
        transition: transform .2s ease, box-shadow .2s ease;
    }
    .tl-marker svg { width: 1rem; height: 1rem; }
    .tl-row:hover .tl-marker { transform: scale(1.1); box-shadow: 0 0 0 6px rgba(var(--c), .22); }

    /* ---- content ---- */
    .tl-card {
        display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem; flex-wrap: wrap;
        padding: .85rem 1.05rem; border-radius: .8rem;
        background: linear-gradient(150deg, rgba(var(--c), .07), rgba(var(--c), .015) 75%);
        border: 1px solid rgba(var(--c), .2);
        transition: transform .2s ease, border-color .2s ease, box-shadow .2s ease;
    }
    .tl-row:hover .tl-card {
        transform: translateX(3px); border-color: rgba(var(--c), .45);
        box-shadow: 0 8px 18px -12px rgba(var(--c), .55);
    }
    .tl-main { min-width: 0; flex: 1 1 13rem; }
    .tl-title { display: flex; align-items: center; gap: .55rem; flex-wrap: wrap; }
    .tl-type { font-size: .95rem; font-weight: 700; }
    .tl-ref {
        padding: .1rem .5rem; border-radius: .4rem; font-size: .7rem; font-weight: 600;
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        background: rgba(var(--c), .14); color: rgb(var(--c));
    }
    .tl-desc { margin-top: .3rem; font-size: .82rem; opacity: .7; overflow-wrap: anywhere; }

    .tl-side { text-align: right; }
    .tl-amount {
        font-size: 1.1rem; font-weight: 700; letter-spacing: -.01em;
        font-variant-numeric: tabular-nums; white-space: nowrap; color: rgb(var(--c));
    }
    .tl-bal { margin-top: .15rem; font-size: .72rem; opacity: .6; font-variant-numeric: tabular-nums; }
    .tl-bal.negative { color: rgb(239, 68, 68); }
    .tl-ago { font-size: .68rem; opacity: .45; }

    @media (max-width: 640px) {
        .tl-row { grid-template-columns: 2.5rem minmax(0, 1fr); }
        .tl-when { grid-column: 2; grid-row: 1; text-align: left; padding: 0 0 .35rem; display: flex; gap: .5rem; align-items: baseline; flex-wrap: wrap; }
        .tl-time { margin-top: 0; }
        .tl-rail { grid-column: 1; grid-row: 1 / span 2; }
        .tl-card { grid-column: 2; grid-row: 2; }
        .tl-side { text-align: left; }
    }
</style>

@if ($entries->isEmpty())
    <div class="tl-empty">No ledger transactions yet.</div>
@else
    <div class="tl">
        @foreach ($entries as $entry)
            @php
                $positive = $entry->ledger_entry_type_id === $positiveTypeId;
                $rgb = $positive ? '34, 197, 94' : '239, 68, 68';
                [$typeLabel, $icon] = $classify($entry);
                $reference = $entry->reference_number;
                $balance = $entry->balance_after ?? $entry->balance ?? null;
            @endphp

            <div class="tl-row" style="--c: {{ $rgb }};">
                <div class="tl-when">
                    <div class="tl-day">{{ $entry->created_at->format('d M') }}</div>
                    <div class="tl-mon">{{ $entry->created_at->format('Y') }}</div>
                    <span class="tl-time">{{ $entry->created_at->format('h:i A') }}</span>
                </div>

                <div class="tl-rail">
                    <span class="tl-marker"><x-filament::icon :icon="$icon" /></span>
                </div>

                <div class="tl-card">
                    <div class="tl-main">
                        <div class="tl-title">
                            <span class="tl-type">{{ $typeLabel }}</span>
                            @if ($reference && $reference !== 'OPENING')
                                <span class="tl-ref">{{ Str::upper($reference) }}</span>
                            @endif
                        </div>
                        @if ($entry->note)
                            <div class="tl-desc">{{ $entry->note }}</div>
                        @endif
                    </div>

                    <div class="tl-side">
                        <div class="tl-amount">
                            {{ $positive ? '+' : '−' }} {{ $currency }} {{ number_format(abs((float) $entry->amount), 2) }}
                        </div>
                        @if ($balance !== null)
                            @php
                                $balanceNegative = (float) $balance < 0;
                            @endphp
                            <div class="tl-bal {{ $balanceNegative ? 'negative' : '' }}">
                                Balance: {{ $balanceNegative ? '('.$currency.' '.number_format(abs((float) $balance), 2).')' : $currency.' '.number_format((float) $balance, 2) }}
                            </div>
                        @endif
                        <div class="tl-ago">{{ $entry->created_at->diffForHumans() }}</div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    @if ($entries->count() >= 100)
        <p style="margin-top:1rem; font-size:.75rem; opacity:.5; text-align:center;">Showing the latest 100 transactions.</p>
    @endif

    <div style="margin-top: 2rem; padding-top: 1.5rem; border-top: 2px solid rgba(128,128,128,.2);">
        <div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem;">
            <div>
                <div style="font-size: .75rem; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; opacity: .7;">Outstanding</div>
                <div style="font-size: .8rem; opacity: .6; margin-top: .2rem;">Current outstanding balance</div>
            </div>
            <div style="text-align: right;">
                @php
                    // Calculate from ledger entries instead of cached field
                    $debitTotal = $record->ledgers()->where('ledger_entry_type_id', $debitId)->sum('amount');
                    $creditTotal = $record->ledgers()->where('ledger_entry_type_id', $creditId)->sum('amount');
                    $currentBalance = (float) $debitTotal - (float) $creditTotal;
                    $balanceNegative = $currentBalance < 0;
                    $balanceRgb = $balanceNegative ? '34, 197, 94' : '239, 68, 68';
                @endphp
                <div style="font-size: 1.4rem; font-weight: 700; color: rgb({{ $balanceRgb }}); font-variant-numeric: tabular-nums;">
                    {{ $balanceNegative ? '+' : '-' }} {{ $currency }} {{ number_format(abs($currentBalance), 2) }}
                </div>
                <div style="font-size: .7rem; opacity: .5; margin-top: .1rem;">
                    {{ $balanceNegative ? 'Supplier owes you' : 'You owe supplier' }}
                </div>
            </div>
        </div>
    </div>
@endif
