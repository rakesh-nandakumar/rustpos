@php
    use App\Models\Returns\RefundMethod;
    use App\Support\Quantity;
    $thermal = $paper === 'thermal80';
    $money = fn ($value) => $currency.' '.number_format((float) $value, 2);
    $itemName = fn ($item) => $item->invoiceItem?->product_name ?? $item->product?->name ?? 'Unlisted item';
    $invoiceNumbers = $return->items->pluck('invoice.invoice_number')->filter()->unique()->implode(', ');
    $unpaid = (float) $return->total - (float) $return->refund_amount;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Return {{ $return->return_number }}</title>
    <style>
        @page { size: {{ $thermal ? '80mm 297mm' : 'A4' }}; margin: {{ $thermal ? '2mm' : '12mm' }}; }
        * { box-sizing: border-box; }
        body { margin: 0 auto; max-width: {{ $thermal ? '76mm' : '186mm' }}; color: #000; background: #fff; font: {{ $thermal ? '11px' : '13px' }}/1.4 Arial, sans-serif; overflow-wrap: anywhere; }
        h1, h2, p { margin: 0 0 5px; }
        h1 { font-size: {{ $thermal ? '16px' : '22px' }}; }
        h2 { font-size: {{ $thermal ? '13px' : '16px' }}; margin-top: 14px; }
        header { text-align: center; border-bottom: 1px solid #222; padding-bottom: 8px; }
        .business-logo { display: block; max-width: {{ $thermal ? '38mm' : '48mm' }}; max-height: {{ $thermal ? '14mm' : '22mm' }}; margin: 0 auto 6px; object-fit: contain; }
        .details { margin-top: 10px; }
        .row { display: flex; justify-content: space-between; gap: 8px; }
        .row > :last-child { text-align: right; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { padding: 5px 3px; border-bottom: 1px solid #ccc; vertical-align: top; text-align: left; }
        .number { text-align: right; white-space: nowrap; }
        .item { padding: 6px 0; border-bottom: 1px dashed #aaa; break-inside: avoid; }
        .totals { margin-top: 8px; }
        .total { border-top: 1px solid #222; padding-top: 5px; margin-top: 5px; font-weight: bold; }
        .outcome { border: 1px solid #222; padding: 6px; margin-top: 8px; break-inside: avoid; }
        .print-button { margin: 12px 0; }
        @media print { .print-button { display: none; } }
    </style>
</head>
<body>
    <button class="print-button" type="button" onclick="window.print()">Print</button>
    <main class="document">
    <header>
        @if ($businessLogo)
            <img class="business-logo" src="{{ $businessLogo }}" alt="">
        @endif
        <h1>{{ $businessName }}</h1>
        <strong>Return Receipt</strong>
    </header>
    <section class="details">
        <div class="row"><span>Return No.</span><strong>{{ $return->return_number }}</strong></div>
        <div class="row"><span>Date</span><span>{{ $return->created_at?->format('Y-m-d H:i') }}</span></div>
        <div class="row"><span>Branch</span><span>{{ $return->branch?->name ?? '—' }}</span></div>
        <div class="row"><span>Customer</span><span>{{ $return->customer?->business_name ?? 'Walk-in' }}</span></div>
        @if ($invoiceNumbers !== '')
            <div class="row"><span>Original invoice</span><span>{{ $invoiceNumbers }}</span></div>
        @endif
    </section>
    <h2>Returned items</h2>
    @if ($thermal)
        @foreach ($return->items as $item)
            <div class="item">
                <strong>{{ $itemName($item) }}</strong>
                <div class="row"><span>{{ Quantity::format($item->quantity, $item->unit) }} × {{ $money($item->unit_price) }}</span><span>{{ $money($item->grand_total) }}</span></div>
                @if ($item->reason)<div class="row"><span>Reason</span><span>{{ $item->reason->name }}</span></div>@endif
            </div>
        @endforeach
    @else
        <table>
            <thead><tr><th>Item</th><th>Qty</th><th class="number">Unit price</th><th class="number">Discount</th><th class="number">Value</th><th>Reason</th></tr></thead>
            <tbody>
                @foreach ($return->items as $item)
                    <tr>
                        <td>{{ $itemName($item) }}</td>
                        <td>{{ Quantity::format($item->quantity, $item->unit) }}</td>
                        <td class="number">{{ $money($item->unit_price) }}</td>
                        <td class="number">{{ $money($item->discount_amount) }}</td>
                        <td class="number">{{ $money($item->grand_total) }}</td>
                        <td>{{ $item->reason?->name ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    <section class="totals">
        <div class="row total"><span>Value of returned goods</span><span>{{ $money($return->total) }}</span></div>
    </section>
    <h2>Outcome</h2>
    <section class="outcome">
        @if ($method === RefundMethod::CREDIT_NOTE)
            <div class="row"><strong>Credit note</strong><strong>{{ $creditNote?->cn_number ?? '—' }}</strong></div>
            <div class="row"><span>Credit amount</span><span>{{ $money($creditNote?->amount ?? $return->refund_amount) }}</span></div>
            <p>Keep this slip. The credit can be used on a future bill.</p>
        @elseif ($method === RefundMethod::EXCHANGE)
            <div class="row"><strong>Exchange</strong><strong>{{ $return->exchangeInvoice?->invoice_number ?? '—' }}</strong></div>
            <div class="row"><span>Credited towards the new sale</span><span>{{ $money((float) $return->refund_amount - (float) $return->exchange_cash_back) }}</span></div>
            @if ((float) $return->exchange_cash_back > 0)
                <div class="row"><span>Given back in cash</span><span>{{ $money($return->exchange_cash_back) }}</span></div>
            @endif
        @else
            <div class="row"><strong>Refund</strong><strong>{{ $money($return->refund_amount) }}</strong></div>
            <div class="row"><span>Paid back by</span><span>{{ $return->refundMethod?->name ?? '—' }}</span></div>
        @endif
        @if ($unpaid > 0.004)
            <div class="row"><span>Not paid for on the sale</span><span>{{ $money($unpaid) }}</span></div>
        @endif
    </section>
    @if (filled($return->note))
        <p style="margin-top:8px">Note: {{ $return->note }}</p>
    @endif
    </main>
    <script>
        @if ($thermal)
            function sizeReturnRoll() {
                const millimetres = Math.max(50, Math.ceil(document.querySelector('.document').getBoundingClientRect().height * 25.4 / 96) + 4);
                let sheet = document.getElementById('return-roll-size');
                if (!sheet) {
                    sheet = document.createElement('style');
                    sheet.id = 'return-roll-size';
                    document.head.appendChild(sheet);
                }
                sheet.textContent = `@page { size: 80mm ${millimetres}mm; margin: 2mm; }`;
            }
            window.addEventListener('beforeprint', sizeReturnRoll);
        @endif
        // Opened from the till (retPrint()): the window goes once the print
        // dialog is done, and the till has the keyboard back.
        if (new URLSearchParams(location.search).has('popup')) {
            window.addEventListener('afterprint', () => {
                try { window.opener?.focus(); } catch (e) {}
                window.close();
            });
        }
        window.addEventListener('load', () => {
            @if ($thermal)
                sizeReturnRoll();
            @endif
            window.print();
        });
    </script>
</body>
</html>
