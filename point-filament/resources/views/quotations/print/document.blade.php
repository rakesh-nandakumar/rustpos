<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quotation {{ $quote->quotation_number }}</title>
    <style>
        @page { size: {{ $paper === 'thermal80' ? '80mm 297mm' : 'A5' }}; margin: {{ $paper === 'thermal80' ? '3mm' : '10mm' }}; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #111; font: 12px/1.45 Arial, sans-serif; background: #eee; }
        .document { max-width: 128mm; margin: 20px auto; padding: 8mm; background: #fff; }
        header { border-bottom: 2px solid #111; padding-bottom: 12px; margin-bottom: 16px; }
        h1 { font-size: 24px; margin: 0 0 4px; }
        h2 { font-size: 18px; margin: 12px 0 4px; letter-spacing: 2px; }
        p { margin: 3px 0; }
        .meta { display: flex; justify-content: space-between; gap: 24px; margin-bottom: 16px; }
        .muted { color: #555; } .warning { font-weight: bold; border: 1px solid #111; padding: 6px; margin-bottom: 12px; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; border-bottom: 1px solid #111; padding: 7px 4px; }
        td { vertical-align: top; padding: 8px 4px; border-bottom: 1px solid #ddd; overflow-wrap: anywhere; }
        .number { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .totals { width: 55%; margin: 12px 0 12px auto; }
        .totals td { padding: 4px; border: none; }
        .grand td { font-weight: bold; font-size: 15px; border-top: 2px solid #111; }
        .terms { white-space: pre-wrap; overflow-wrap: anywhere; margin: 16px 0; }
        .barcode { text-align: center; margin: 18px auto 4px; break-inside: avoid; }
        .barcode img { display: block; width: 58mm; max-width: 100%; height: 14mm; margin: 0 auto 4px; }
        .footer { margin-top: 16px; border-top: 1px solid #aaa; padding-top: 8px; text-align: center; }
        .toolbar { text-align: center; margin: 16px; }
        button { padding: 8px 18px; cursor: pointer; }
        thead { display: table-header-group; } tr { break-inside: avoid; }
        .logo { display: block; max-width: 40mm; max-height: 16mm; object-fit: contain; margin: 0 auto 6px; }
        .business-name { text-align: center; }
        @if ($paper === 'thermal80')
        body { font-size: 11px; }
        .document { width: 74mm; padding: 0; margin: 10px auto; }
        header { text-align: center; margin-bottom: 8px; padding-bottom: 8px; }
        h1 { font-size: 17px; } h2 { font-size: 15px; }
        .meta { display: block; margin-bottom: 8px; }
        .meta > div { margin-bottom: 6px; }
        th, td { padding: 5px 2px; }
        .totals { width: 100%; }
        .grand td { font-size: 13px; }
        .product-row td { border-bottom: 0; padding-bottom: 0; }
        @endif
        @media print {
            body { background: #fff; }
            .document { padding: 0; margin: 0; max-width: none; }
            .toolbar { display: none; }
        }
    </style>
</head>
<body>
<div class="toolbar"><button type="button" onclick="window.print()">Print {{ $paper === 'thermal80' ? '80 mm' : 'A5' }}</button></div>
<main class="document">
    <header>
        @if ($business->logo)<img class="logo" src="{{ $business->logo }}" alt="">@endif
        <h1 class="business-name">{{ $business->displayName($businessName) }}</h1>
        @if ($business->address)<p>{{ $business->address }}</p>@endif
        @if ($business->phone || $business->email)<p>{{ $business->phone }} {{ $business->email }}</p>@endif
        @if ($business->registrationNo)<p>Registration: {{ $business->registrationNo }}</p>@endif
        <h2>QUOTATION</h2>
        <p><strong>{{ $quote->quotation_number }}</strong> · {{ ucfirst($quote->status) }}</p>
    </header>
    @if ($quote->isExpired())<div class="warning">EXPIRED — this quotation must be renewed and confirmed before it can be sold.</div>@endif
    <div class="meta">
        <div>
            <p><strong>Prepared for</strong></p>
            <p>{{ $quote->customer?->business_name ?? 'Walk-in customer' }}</p>
            @if ($quote->customer?->phone)<p>{{ $quote->customer->phone }}</p>@endif
            <p>Branch: {{ $quote->branch?->name }}</p>
        </div>
        <div>
            <p>Issued: {{ $quote->created_at->format('d M Y, H:i') }}</p>
            <p><strong>Valid until: {{ $quote->expires_at?->format('d M Y, H:i') ?? 'No expiry' }}</strong></p>
            <p>Currency: {{ $currency }} · Prices exclude VAT</p>
            @if ($quote->confirmed_at)<p>Confirmed: {{ $quote->confirmer?->name }} · {{ $quote->confirmed_at->format('d M Y') }}</p>@endif
        </div>
    </div>
    <table>
        <thead><tr>
            @if ($paper === 'a5')<th>Product</th>@endif
            <th class="number">Qty</th><th class="number">Unit price</th><th class="number">Amount</th>
        </tr></thead>
        <tbody>
        @foreach ($quote->items as $item)
            @if ($paper === 'thermal80')<tr class="product-row"><td colspan="3"><strong>{{ $loop->iteration }}. {{ $item->product_name }}</strong>@if ($item->product_sku)<div class="muted">{{ $item->product_sku }}</div>@endif</td></tr>@endif
            <tr>
                @if ($paper === 'a5')<td><strong>{{ $item->product_name }}</strong>@if ($item->product_sku)<div class="muted">{{ $item->product_sku }}</div>@endif</td>@endif
                <td class="number">{{ rtrim(rtrim(number_format((float) $item->quantity, 4, '.', ''), '0'), '.') }}</td>
                <td class="number">{{ number_format((float) $item->unit_price, 2) }}</td>
                <td class="number">{{ number_format((float) $item->line_total, 2) }}@if ((float) $item->vat_amount > 0)<div class="muted">VAT {{ number_format((float) $item->vat_rate, 2) }}%</div>@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <table class="totals">
        <tr><td>Subtotal</td><td class="number">{{ number_format((float) $quote->subtotal, 2) }}</td></tr>
        <tr><td>VAT</td><td class="number">{{ number_format((float) $quote->vat_total, 2) }}</td></tr>
        <tr class="grand"><td>Total {{ $currency }}</td><td class="number">{{ number_format((float) $quote->net_total, 2) }}</td></tr>
    </table>
    @if ($quote->note)<div class="terms"><strong>Notes / terms</strong><br>{{ $quote->note }}</div>@endif
    <p class="muted">This is a quotation. It is not a tax invoice or proof of payment.</p>
    <div class="barcode"><img src="data:image/svg+xml;base64,{{ base64_encode($barcode) }}" alt="Barcode {{ $quote->quotation_number }}"><div>{{ $quote->quotation_number }}</div><small>Scan in Quotations search to retrieve this quotation.</small></div>
    <div class="footer">Thank you for your business.</div>
</main>
@if ($paper === 'thermal80')
<script>
    // Keep the roll width fixed and size its page to this quotation's content.
    function sizeQuotationRoll() {
        const millimetres = Math.max(50, Math.ceil(document.querySelector('.document').getBoundingClientRect().height * 25.4 / 96) + 8);
        let sheet = document.getElementById('quotation-roll-size');
        if (!sheet) {
            sheet = document.createElement('style');
            sheet.id = 'quotation-roll-size';
            document.head.appendChild(sheet);
        }
        sheet.textContent = `@page { size: 80mm ${millimetres}mm; margin: 3mm; }`;
    }
    window.addEventListener('load', sizeQuotationRoll);
    window.addEventListener('beforeprint', sizeQuotationRoll);
</script>
@endif
</body>
</html>
