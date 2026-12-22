@php
    use App\Support\Quantity;

    $b = $business;
    $row = 'display:flex;justify-content:space-between;align-items:baseline;gap:2mm;';
    $money = fn ($value) => number_format((float) $value, 2);
    $unpaid = max(0, round((float) $return->total - (float) $return->refund_amount, 2));
    $invoiceNumbers = $return->items->pluck('invoice.invoice_number')->filter()->unique()->implode(', ');
    $isVisvams = str_contains(strtolower($businessName), 'visvams');
    $logoStyle = $isVisvams
        ? 'max-width:30mm;max-height:24mm;margin:0 auto;display:block;'
        : 'max-width:42mm;max-height:34mm;margin:0 auto;display:block;';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cash return {{ $return->return_number }}</title>
    <style>
        /* Match the exchange invoice's continuous 80 mm roll: let the page
           grow to the receipt instead of leaving the rest of an A4-length
           sheet blank after a short cash return. */
        @page { size: 80mm auto; margin: 0; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: #fff; color: #000; }
        body { font-family: 'DejaVu Sans Mono', 'Noto Sans Mono', Consolas, 'Courier New', monospace; }
        .document { width: 72mm; margin: 0 auto; padding: 3mm 1mm; font-size: 11px; line-height: 1.45; overflow-wrap: anywhere; }
        .business { text-align: center; font-family: 'Open Sans', 'Segoe UI', Arial, sans-serif; }
        .business-name { margin-top: 1mm; font-size: 21px; font-weight: 800; line-height: 1.15; text-transform: uppercase; }
        .business-detail { margin-top: 1mm; font-family: 'DejaVu Sans Mono', 'Noto Sans Mono', Consolas, 'Courier New', monospace; font-size: 10px; }
        .solid { border-top: 1px solid #000; }
        .dashed { border-top: 1px dashed #000; }
        .meta { position: relative; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); column-gap: 3mm; row-gap: .5mm; font-size: 8px; }
        .meta > div > :last-child { font-weight: 600; }
        .items-title { margin-top: 1.5mm; padding: 1mm 0; border-top: 1px solid #000; border-bottom: 1px dashed #000; font-weight: 700; letter-spacing: .4px; }
        .item { padding: .8mm 0; border-bottom: 1px dashed #000; break-inside: avoid; }
        .item-name { font-size: 11px; line-height: 1.2; font-weight: 600; }
        .item-sub { font-size: 9px; line-height: 1.2; }
        .totals { padding-top: 1.5mm; font-size: 12px; }
        .grand { margin-top: 1.5mm; padding: 1.5mm 0; border-top: 1px solid #000; border-bottom: 1px dashed #000; font-size: 17px; font-weight: 700; }
        .note { margin-top: 2mm; padding: 1.5mm; border: 1px dashed #000; }
        .footer { margin-top: 3mm; padding-top: 2mm; border-top: 1px dashed #000; text-align: center; font-size: 9px; }
    </style>
</head>
<body>
<main class="document">
    <header class="business">
        @if ($business->logo)
            <img src="{{ $business->logo }}" alt="logo" style="{{ $logoStyle }}">
        @endif
        <div class="business-name">{{ $businessName }}</div>
        @if ($business->address)<div class="business-detail">{{ $business->address }}</div>@endif
        @if ($business->phone)<div class="business-detail">Tel: {{ $business->phone }}</div>@endif
        @if ($business->email)<div class="business-detail">{{ $business->email }}</div>@endif
        @if ($business->website)<div class="business-detail">{{ $business->website }}</div>@endif
        @foreach ($business->branches as $branch)
            <div class="business-detail">{{ $branch['label'] ?? '' }}: {{ $branch['address'] ?? '' }}{{ ! empty($branch['phone']) ? ' / '.$branch['phone'] : '' }}</div>
        @endforeach
        <div class="business-detail">
            @if ($business->registrationNo)Reg: {{ $business->registrationNo }} @endif
            @if ($business->tin)TIN: {{ $business->tin }} @endif
            @if ($business->vatEnabled && $business->taxRegistrationNo)VAT: {{ $business->taxRegistrationNo }}@endif
        </div>
    </header>

    <div class="solid" style="margin-top:2mm"></div>
    <div class="meta" style="margin-top:1mm">
        <div style="{{ $row }}"><span>Return No</span><strong>{{ $return->return_number }}</strong></div>
        <div style="{{ $row }}"><span>Date</span><span>{{ $return->created_at?->format('d/m/Y H:i') }}</span></div>
        <div style="{{ $row }}"><span>Branch</span><span>{{ $return->branch?->name ?? '—' }}</span></div>
        <div style="{{ $row }}"><span>Customer</span><span>{{ $return->customer?->business_name ?? 'Walk-in' }}</span></div>
        @if ($invoiceNumbers !== '')
            <div style="{{ $row }}grid-column:1 / -1"><span>Original invoice</span><span>{{ $invoiceNumbers }}</span></div>
        @endif
    </div>

    <div class="items-title">CASH REFUND — RETURNED ITEMS</div>
    @foreach ($return->items as $item)
        @php
            $numberWidth = (strlen((string) $loop->iteration) + 1) * 1.8;
            $indent = $numberWidth + .8;
        @endphp
        <div class="item">
            <div style="{{ $row }}">
                <div style="display:flex;flex:1;min-width:0;align-items:baseline;gap:.8mm">
                    <span style="flex:none;width:{{ $numberWidth }}mm">{{ $loop->iteration }})</span>
                    <span style="flex:1;min-width:0">{{ $item->invoiceItem?->product_name ?? $item->product?->name ?? 'Unlisted item' }}</span>
                </div>
                <span>{{ $money($item->grand_total) }}</span>
            </div>
            <div class="item-sub" style="padding-left:{{ $indent }}mm">{{ Quantity::format($item->quantity, $item->unit) }} × {{ $money($item->unit_price) }}</div>
            @if ($item->discount_amount > 0)
                <div class="item-sub" style="{{ $row }}padding-left:2mm"><span>Discount Less</span><span>-{{ $money($item->discount_amount) }}</span></div>
            @endif
            @if ($item->reason)
                <div class="item-sub" style="padding-left:2mm">Reason: {{ $item->reason->name }}</div>
            @endif
        </div>
    @endforeach

    <section class="totals">
        <div style="{{ $row }}"><span>Value of returned goods</span><span>{{ $money($return->total) }}</span></div>
        @if ($unpaid > .004)
            <div style="{{ $row }}"><span>Not paid for on the sale</span><span>-{{ $money($unpaid) }}</span></div>
        @endif
    </section>
    <div class="grand" style="{{ $row }}">
        <span>CASH REFUND</span><span>{{ $currency }} {{ $money($return->refund_amount) }}</span>
    </div>
    <div style="{{ $row }}font-size:10px;padding-top:1mm"><span>Paid back by</span><span>Cash</span></div>

    @if (filled($return->note))
        <div class="note">Note: {{ $return->note }}</div>
    @endif
    <footer class="footer">{{ $business->footerNote ?? 'Thank you for your business.' }}</footer>
</main>
<script>
    window.addEventListener('load', () => {
        setTimeout(() => window.print(), 250);
    });
</script>
</body>
</html>
