@php
    $money = fn (float $v) => $currencySymbol.' '.number_format($v, 2);
    $session = $posSession;
    $till = $session->till;
    $branch = $till?->branch;
    $contacts = $business->contactLines();
@endphp

<style>
    .till-80 { width: 72mm; margin: 0 auto; background: #fff; color: #000;
        font-family: "Cascadia Mono", "DejaVu Sans Mono", "Liberation Mono", Consolas, monospace;
        font-size: 8.5pt; line-height: 1.35; padding: 3mm 2mm 6mm; }
    .till-80 * { box-sizing: border-box; }
    .till-80 p { margin: 0; }
    .till-80 .c { text-align: center; }
    .till-80 .b { font-weight: 700; }
    .till-80 .shop { font-size: 11pt; font-weight: 700; line-height: 1.2; }
    .till-80 .small { font-size: 7.5pt; }
    .till-80 .rule { border-top: 1px dashed #000; margin: 2mm 0; }
    .till-80 .rule-solid { border-top: 1px solid #000; margin: 2mm 0; }
    .till-80 .kv { display: flex; justify-content: space-between; gap: 4mm; }
    .till-80 .kv span:last-child { text-align: right; white-space: nowrap; }
    .till-80 .grand { font-size: 10.5pt; font-weight: 700; }
</style>

<div class="till-80">
    @if ($business->logo !== null)
        <img src="{{ $business->logo }}" alt="" style="display:block;margin:0 auto 2mm;max-width:34mm;max-height:16mm;object-fit:contain;filter:grayscale(1) contrast(1.4);" />
    @endif

    <p class="c shop">{{ $business->displayName() }}</p>

    @if ($business->description !== null)
        <p class="c small">{{ $business->description }}</p>
    @endif

    @if ($business->address !== null)
        <p class="c small">{{ $business->address }}</p>
    @endif

    @if ($branch?->address)
        <p class="c small">{{ $branch->address }}</p>
    @endif

    @foreach ($contacts as $contact)
        <p class="c small">{{ $contact['label'] }}: {{ $contact['value'] }}</p>
    @endforeach

    <div class="rule"></div>

    <p class="c b grand">{{ $movement->type === 'in' ? 'CASH IN' : 'CASH OUT' }}</p>

    <div class="kv"><span>Till</span><span>{{ $till->name }}</span></div>
    <div class="kv"><span>Date/Time</span><span>{{ $movement->created_at->format('d M Y, H:i') }}</span></div>
    <div class="kv"><span>Session</span><span>{{ $session->session_number }}</span></div>
    <div class="kv"><span>Cashier</span><span>{{ $session->openedBy?->name ?? 'Unknown' }}</span></div>

    <div class="rule"></div>

    <div class="kv b"><span>Amount</span><span>{{ $money($movement->amount) }}</span></div>

    @if ($movement->reason)
        <div class="kv"><span>Reason</span><span>{{ $movement->reason->name }}</span></div>
    @endif

    @if ($movement->note)
        <p class="small" style="margin-top:2mm"><strong>Note:</strong> {{ $movement->note }}</p>
    @endif

    <div class="rule"></div>

    <div class="kv"><span>Balance After</span><span>{{ $money($balanceAfter) }}</span></div>

    <p class="c small" style="margin-top:2mm">Printed {{ now()->format('d M Y, H:i') }}</p>
</div>
