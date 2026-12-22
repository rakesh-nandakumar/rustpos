@php
    use App\Support\Quantity;
    $thermal = $paper === 'thermal80';
    $money = fn ($value) => $value === null ? 'Not recorded' : $currency.' '.number_format((float) $value, 2);
    $activeCredit = collect($prnCredits)->where('status', '!=', 'Released')->sum('amount');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>GRN {{ $grn->reference }}</title>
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
        .payment { padding: 6px 0; border-bottom: 1px dashed #aaa; break-inside: avoid; }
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
        <strong>Goods Received Note</strong>
    </header>
    <section class="details">
        <div class="row"><span>GRN number</span><strong>{{ $grn->reference ?? 'Not recorded' }}</strong></div>
        <div class="row"><span>Document number</span><span>{{ $grn->grn_number }}</span></div>
        <div class="row"><span>Date</span><span>{{ $grn->grn_date?->format('Y-m-d') ?? 'Not recorded' }}</span></div>
        <div class="row"><span>Branch</span><span>{{ $grn->branch?->name ?? 'Not recorded' }}</span></div>
        <div class="row"><span>Supplier</span><span>{{ $grn->supplier?->name ?? 'Not recorded' }}</span></div>
        <div class="row"><span>Status</span><span>{{ $grn->grnStatus?->name ?? 'Unknown' }}</span></div>
    </section>
    <h2>Items</h2>
    @if ($thermal)
        @foreach ($grn->items as $item)
            <div class="item">
                <strong>{{ $item->product?->name ?? 'Product unavailable' }}</strong>
                <div class="row"><span>Quantity</span><span>{{ Quantity::format($item->paidQuantity(), $item->unit) }}</span></div>
                @if ((float) $item->free_quantity > 0)
                    <div class="row"><span>Free quantity</span><span>{{ Quantity::format($item->free_quantity, $item->unit) }}</span></div>
                @endif
                <div class="row"><span>Unit purchase price</span><span>{{ $money($item->unit_cost) }}</span></div>
                <div class="row"><span>Net line total</span><span>{{ $money($item->net_total) }}</span></div>
            </div>
        @endforeach
    @else
        <table>
            <thead><tr><th>Product</th><th>Quantity</th><th>Free</th><th class="number">Unit purchase price</th><th class="number">Net line total</th></tr></thead>
            <tbody>
                @foreach ($grn->items as $item)
                    <tr>
                        <td>{{ $item->product?->name ?? 'Product unavailable' }}</td>
                        <td>{{ Quantity::format($item->paidQuantity(), $item->unit) }}</td>
                        <td>{{ (float) $item->free_quantity > 0 ? Quantity::format($item->free_quantity, $item->unit) : '—' }}</td>
                        <td class="number">{{ $money($item->unit_cost) }}</td>
                        <td class="number">{{ $money($item->net_total) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    <h2>Purchase totals</h2>
    <section class="totals">
        <div class="row"><span>Before discounts</span><span>{{ $money($grn->gross_total) }}</span></div>
        <div class="row"><span>Free goods saving</span><span>{{ $money($grn->free_discount_total) }}</span></div>
        <div class="row"><span>Unit and line discounts</span><span>{{ $money($grn->line_discount_total) }}</span></div>
        <div class="row"><span>Bill discounts</span><span>{{ $money($grn->bill_discount_total) }}</span></div>
        <div class="row total"><span>Net purchase total</span><span>{{ $money($grn->net_total - $grn->expense_total) }}</span></div>
    </section>
    <h2>Payment details</h2>
    @foreach ($prnCredits as $credit)
        <div class="payment">
            <div class="row"><strong>PRN credit: {{ $credit['reference'] }}</strong><strong>{{ $money($credit['amount']) }}</strong></div>
            <div class="row"><span>Status</span><span>{{ $credit['status'] }}</span></div>
            @foreach ($credit['items'] as $item)
                <div class="row"><span>{{ $item['product'] }} × {{ $item['quantity'] }}</span><span>{{ $money($item['amount']) }}</span></div>
            @endforeach
        </div>
    @endforeach
    @if ($activeCredit > 0 && $grn->net_total !== null)
        <div class="row"><strong>Amount after PRN credit</strong><strong>{{ $money(max(0, (float) $grn->net_total - $activeCredit)) }}</strong></div>
    @endif
    @forelse ($payments as $payment)
        <div class="payment">
            <div class="row"><strong>{{ $payment['method'] }}</strong><strong>{{ $money($payment['amount']) }}</strong></div>
            <div class="row"><span>Status</span><span>{{ $payment['status'] }}</span></div>
            @if (filled($payment['reference']))<div class="row"><span>Transaction reference</span><span>{{ $payment['reference'] }}</span></div>@endif
            @if (filled($payment['cheque_number']))<div class="row"><span>Cheque number</span><span>{{ $payment['cheque_number'] }}</span></div>@endif
            @if (filled($payment['cheque_bank']))<div class="row"><span>Bank drawn on</span><span>{{ $payment['cheque_bank'] }}</span></div>@endif
            @if (filled($payment['cheque_date']))<div class="row"><span>Cheque maturity</span><span>{{ $payment['cheque_date'] }}</span></div>@endif
        </div>
    @empty
        <p>No payment details recorded.</p>
    @endforelse
    </main>
    <script>
        @if ($thermal)
            function sizeGrnRoll() {
                const millimetres = Math.max(50, Math.ceil(document.querySelector('.document').getBoundingClientRect().height * 25.4 / 96) + 4);
                let sheet = document.getElementById('grn-roll-size');
                if (!sheet) {
                    sheet = document.createElement('style');
                    sheet.id = 'grn-roll-size';
                    document.head.appendChild(sheet);
                }
                sheet.textContent = `@page { size: 80mm ${millimetres}mm; margin: 2mm; }`;
            }
            window.addEventListener('beforeprint', sizeGrnRoll);
        @endif
        window.addEventListener('load', () => {
            @if ($thermal)
                sizeGrnRoll();
            @endif
            window.print();
        });
    </script>
</body>
</html>
