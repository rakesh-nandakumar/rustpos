{{--
    The exchange section of an invoice paid partly with goods returned at the
    till (InvoiceDocument::$exchange, App\Services\Returns\PosExchange).

    Compact on purpose: it prints on 80 mm thermal paper under the totals, so
    one line per fact and per item, small type, no boxes. Inline styles only,
    so every layout (default, template 2 and 3, custom, A4) can include it
    without carrying its CSS.

    Pass `doc` (an InvoiceDocument); renders nothing unless it is an exchange.
    `wide` (A4) only caps the width so it reads as a block beside the totals.
--}}
@php
    $exchange = $doc->exchange ?? null;
    $wide = $wide ?? false;
    $showReplacementItems = $showReplacementItems ?? true;
    $deductionFirst = $deductionFirst ?? false;
@endphp
@if ($exchange)
    @php
        $row = 'display:flex;justify-content:space-between;gap:2mm;';
        $qty = fn (float $q): string => \App\Support\Invoice\InvoiceDocument::quantityText($q);
    @endphp
    <div data-inv-exchange style="margin:1.5mm 0;padding-top:1mm;border-top:1px dashed #555;font-size:10px;line-height:1.3;{{ $wide ? 'max-width:95mm;margin-left:auto;' : '' }}">
        <div style="font-weight:700;letter-spacing:0.5px;">EXCHANGE</div>
        @if ($exchange['originalInvoice'])
            <div style="{{ $row }}"><span>Original invoice</span><span>{{ $exchange['originalInvoice'] }}</span></div>
        @endif
        <div style="margin-top:0.5mm;">Returned ({{ $exchange['returnNumber'] }}):</div>
        @foreach ($exchange['returned'] as $item)
            <div style="padding-left:2mm;">{{ $qty($item['quantity']) }} × {{ $item['name'] }}</div>
        @endforeach
        @if ($showReplacementItems)
            <div style="margin-top:0.5mm;">Replacement:</div>
            @foreach ($exchange['replacement'] as $item)
                <div style="padding-left:2mm;">{{ $qty($item['quantity']) }} × {{ $item['name'] }}</div>
            @endforeach
        @endif
        @if ($deductionFirst)
            <div style="{{ $row }}margin-top:0.5mm;"><span>Return amount deducted</span><span>-{{ number_format($exchange['amount'], 2) }}</span></div>
            <div style="{{ $row }}"><span>Replacement total</span><span>{{ number_format($exchange['replacementTotal'], 2) }}</span></div>
        @else
            <div style="{{ $row }}margin-top:0.5mm;"><span>Replacement total</span><span>{{ number_format($exchange['replacementTotal'], 2) }}</span></div>
            <div style="{{ $row }}"><span>Return amount deducted</span><span>-{{ number_format($exchange['amount'], 2) }}</span></div>
        @endif
        <div style="{{ $row }}font-weight:700;"><span>PAYABLE</span><span>{{ $doc->currencySymbol }} {{ number_format($exchange['payable'], 2) }}</span></div>
        @if (($exchange['cashBack'] ?? 0) > 0)
            <div style="{{ $row }}font-weight:700;"><span>CASH GIVEN BACK</span><span>{{ $doc->currencySymbol }} {{ number_format($exchange['cashBack'], 2) }}</span></div>
        @endif
    </div>
@endif
