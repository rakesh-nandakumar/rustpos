{{--
    80mm slip for a voucher cashed out at the till (Pos::voucherEncashmentSlip()):
    which voucher, its value, the commission kept and the cash handed over,
    with a line for the holder to sign. Kept with the voucher for the claim to
    its issuer.

    Self-contained styling, like session-close-80: printDocument() writes this
    HTML into a document of its own.
--}}
@php
    $voucher = $encashment->voucher;
    $till = $encashment->session?->till;
    $branch = $till?->branch;
    $money = fn ($v): string => $currencySymbol.' '.number_format((float) $v, 2);
@endphp

<style>
    .ve-80 { width: 72mm; margin: 0 auto; background: #fff; color: #000;
        font-family: "Cascadia Mono", "DejaVu Sans Mono", "Liberation Mono", Consolas, monospace;
        font-size: 8.5pt; line-height: 1.35; padding: 3mm 2mm 6mm; }
    .ve-80 * { box-sizing: border-box; }
    .ve-80 p { margin: 0; }
    .ve-80 .c { text-align: center; }
    .ve-80 .b { font-weight: 700; }
    .ve-80 .shop { font-size: 11pt; font-weight: 700; line-height: 1.2; }
    .ve-80 .small { font-size: 7.5pt; }
    .ve-80 .rule { border-top: 1px dashed #000; margin: 2mm 0; }
    .ve-80 .rule-solid { border-top: 1px solid #000; margin: 2mm 0; }
    .ve-80 .kv { display: flex; justify-content: space-between; gap: 4mm; }
    .ve-80 .kv span:last-child { text-align: right; white-space: nowrap; }
    .ve-80 .grand { font-size: 10.5pt; font-weight: 700; }
    .ve-80 .sign { margin-top: 10mm; border-top: 1px solid #000; padding-top: 1mm; text-align: center; font-size: 7.5pt; }
</style>

<div class="ve-80">
    <p class="c shop">{{ $business->displayName() }}</p>
    @if ($branch?->address)
        <p class="c small">{{ $branch->address }}</p>
    @elseif ($business->address !== null)
        <p class="c small">{{ $business->address }}</p>
    @endif

    <div class="rule-solid"></div>
    <p class="c b">VOUCHER CASH-OUT</p>
    <div class="rule"></div>

    <div class="kv small"><span>Date</span><span>{{ $encashment->encashed_at?->format('d/m/y H:i') }}</span></div>
    <div class="kv small"><span>Till</span><span>{{ $till?->name ?? '—' }}</span></div>
    <div class="kv small"><span>Cashier</span><span>{{ $encashment->encashedBy?->name ?? '—' }}</span></div>
    @if ($encashment->approvedBy)
        <div class="kv small"><span>Approved by</span><span>{{ $encashment->approvedBy->name }}</span></div>
    @endif

    <div class="rule"></div>

    <div class="kv"><span>Voucher</span><span class="b">{{ $voucher?->code }}</span></div>
    <div class="kv small"><span>Type</span><span>{{ $voucher?->type?->name ?? '—' }}</span></div>
    @if ($encashment->holder_name)
        <div class="kv small"><span>Holder</span><span>{{ $encashment->holder_name }}</span></div>
    @endif

    <div class="rule"></div>

    <div class="kv"><span>Voucher value</span><span>{{ $money($encashment->face_value) }}</span></div>
    <div class="kv"><span>Commission</span><span>-{{ $money($encashment->commission_amount) }}</span></div>
    <div class="rule"></div>
    <div class="kv grand"><span>Cash paid</span><span>{{ $money($encashment->payout_amount) }}</span></div>

    @if ($encashment->note)
        <p class="small" style="margin-top:2mm">{{ $encashment->note }}</p>
    @endif

    <p class="sign">Received by (holder's signature)</p>

    <p class="c small" style="margin-top:3mm">Printed {{ now()->format('d M Y, H:i') }}</p>
</div>
