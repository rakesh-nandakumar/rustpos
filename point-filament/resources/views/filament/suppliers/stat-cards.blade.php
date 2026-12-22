@php
    use App\Models\Inventory\GrnItem;
    use App\Models\Lookups\LedgerEntryType;
    use App\Services\CurrentContext;
    use Illuminate\Support\Str;

    $record = $getRecord();
    $currency = app(CurrentContext::class)->currencyCode();
    $money = fn ($v) => $currency.' '.number_format(abs((float) $v), 2);

    // Calculate from ledger entries to match timeline
    $debitTotal = $record->ledgers()->where('ledger_entry_type_id', LedgerEntryType::idOf(LedgerEntryType::DEBIT))->sum('amount');
    $creditTotal = $record->ledgers()->where('ledger_entry_type_id', LedgerEntryType::idOf(LedgerEntryType::CREDIT))->sum('amount');
    $balance = (float) $debitTotal - (float) $creditTotal;
    $negative = $balance < 0;

    $paymentsQuery = $record->ledgers()->reorder()
        ->where('ledger_entry_type_id', LedgerEntryType::idOf(LedgerEntryType::CREDIT))
        ->where(function ($q) {
            $q->whereNull('reference_type')
              ->orWhere('reference_type', 'not like', '%ReturnGrn%');
        });
    $paymentsTotal = (float) (clone $paymentsQuery)->sum('amount');
    $paymentsCount = (clone $paymentsQuery)->count();
    $recentPayments = (clone $paymentsQuery)->latest('created_at')->take(10)->get()
        ->map(fn ($p) => $p->created_at->format('Y-m-d').': '.$money($p->amount).($p->note ? " ({$p->note})" : ''))
        ->implode("\n");

    $grnCount = $record->grns()->count();
    $productCount = GrnItem::query()
        ->whereIn('grn_id', $record->grns()->select('id'))
        ->distinct()->count('product_id');

    $cards = [
        ['label' => 'Net Amount', 'value' => $negative ? '+'.$money($balance) : '-'.$money($balance),
         'caption' => $negative ? 'Credit balance' : 'Outstanding balance',
         'icon' => $negative ? 'heroicon-o-arrow-trending-up' : 'heroicon-o-arrow-trending-down',
         'rgb' => $negative ? '34, 197, 94' : '239, 68, 68', 'tint' => true, 'title' => null],
        ['label' => 'Total Payments', 'value' => $money($paymentsTotal),
         'caption' => $paymentsCount.' '.Str::plural('payment', $paymentsCount),
         'icon' => 'heroicon-o-banknotes', 'rgb' => '245, 158, 11', 'tint' => false,
         'title' => $recentPayments ?: null],
        ['label' => 'Total GRNs', 'value' => number_format($grnCount),
         'caption' => 'Goods received notes',
         'icon' => 'heroicon-o-clipboard-document-check', 'rgb' => '59, 130, 246', 'tint' => false, 'title' => null],
        ['label' => 'Total Products', 'value' => number_format($productCount),
         'caption' => 'Distinct products received',
         'icon' => 'heroicon-o-cube', 'rgb' => '139, 92, 246', 'tint' => false, 'title' => null],
    ];
@endphp

<style>
.sp-wrap { display: flex; flex-direction: column; gap: 1.75rem; }

.sp-heading {
    position: relative; overflow: hidden;
    display: flex; align-items: center; gap: .95rem;
    padding: .9rem 1.2rem;
    border-radius: .9rem;
    border: 1px solid rgba(128,128,128,.2);
    background: linear-gradient(90deg, rgba(128,128,128,.12), rgba(128,128,128,.03) 70%);
}
.sp-heading::before {          /* soft accent line along the left edge */
    content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 3px;
    background: linear-gradient(180deg, rgb(var(--primary-500, 59, 130, 246)), rgba(var(--primary-500, 59, 130, 246), .25));
}
.sp-avatar {
    width: 2.6rem; height: 2.6rem; border-radius: .7rem; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    font-size: .95rem; font-weight: 700; letter-spacing: .03em;
    background: rgba(128,128,128,.16);
    border: 1px solid rgba(128,128,128,.25);
}
.sp-eyebrow {
    font-size: .65rem; font-weight: 600; letter-spacing: .12em; text-transform: uppercase; opacity: .5;
}
.sp-name {
    font-size: 1.45rem; font-weight: 700; letter-spacing: -.015em; line-height: 1.2; margin-top: .1rem;
}

.sp-stats { display: grid; grid-template-columns: repeat(4, minmax(0,1fr)); gap: 1rem; }
@media (max-width: 1100px) { .sp-stats { grid-template-columns: repeat(2, minmax(0,1fr)); } }
@media (max-width: 560px)  { .sp-stats { grid-template-columns: minmax(0,1fr); } }

.sp-card {
    position: relative; overflow: hidden; cursor: default;
    padding: 1.05rem 1.15rem 1rem;
    border-radius: .9rem;
    background: linear-gradient(150deg, rgba(var(--c), .11), rgba(var(--c), .025) 75%);
    border: 1px solid rgba(var(--c), .24);
    transition: transform .22s ease, box-shadow .22s ease, border-color .22s ease, background .22s ease;
}
.sp-card::before {            /* accent bar */
    content: ''; position: absolute; inset: 0 0 auto 0; height: 2px;
    background: linear-gradient(90deg, rgb(var(--c)), rgba(var(--c), .2));
}
.sp-card::after {             /* sheen that sweeps across on hover */
    content: ''; position: absolute; top: 0; bottom: 0; left: -60%; width: 40%;
    background: linear-gradient(100deg, transparent, rgba(255,255,255,.07), transparent);
    transform: skewX(-18deg); transition: left .6s ease; pointer-events: none;
}
.sp-card:hover {
    transform: translateY(-3px);
    border-color: rgba(var(--c), .5);
    background: linear-gradient(150deg, rgba(var(--c), .17), rgba(var(--c), .04) 75%);
    box-shadow: 0 10px 22px -12px rgba(var(--c), .55);
}
.sp-card:hover::after { left: 130%; }

.sp-top { display: flex; align-items: center; justify-content: space-between; gap: .75rem; }
.sp-label { font-size: .68rem; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: rgb(var(--c)); }
.sp-icon {
    width: 2.2rem; height: 2.2rem; border-radius: .65rem; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: rgba(var(--c), .14); color: rgb(var(--c));
    transition: transform .25s ease, background .25s ease, color .25s ease;
}
.sp-icon svg { width: 1.15rem; height: 1.15rem; }
.sp-card:hover .sp-icon { transform: scale(1.1) rotate(-6deg); background: rgb(var(--c)); color: #fff; }

.sp-value {
    margin-top: .7rem; font-size: 1.55rem; font-weight: 700; line-height: 1.15;
    letter-spacing: -.02em; font-variant-numeric: tabular-nums; white-space: nowrap;
    transition: transform .22s ease;
}
.sp-value.is-tinted { color: rgb(var(--c)); }
.sp-card:hover .sp-value { transform: translateX(2px); }

.sp-caption { margin-top: .35rem; font-size: .75rem; opacity: .6; }
</style>

<div class="sp-wrap">
    <div class="sp-heading">
        <div class="sp-avatar">
            {{ \Illuminate\Support\Str::of($record->name)->explode(' ')->filter()->take(2)->map(fn ($w) => \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($w, 0, 1)))->implode('') }}
        </div>
        <div>
            <div class="sp-eyebrow">Supplier{{ collect([$record->code, $record->category, $record->city])->filter()->map(fn ($part) => ' · '.$part)->implode('') }}</div>
            <div class="sp-name">{{ $record->name }}</div>
        </div>
    </div>

    <div class="sp-stats">
        @foreach ($cards as $card)
            <div class="sp-card" style="--c: {{ $card['rgb'] }};" @if ($card['title']) title="{{ $card['title'] }}" @endif>
                <div class="sp-top">
                    <span class="sp-label">{{ $card['label'] }}</span>
                    <span class="sp-icon"><x-filament::icon :icon="$card['icon']" /></span>
                </div>
                <div class="sp-value {{ $card['tint'] ? 'is-tinted' : '' }}">{{ $card['value'] }}</div>
                <div class="sp-caption">{{ $card['caption'] }}</div>
            </div>
        @endforeach
    </div>
</div>
