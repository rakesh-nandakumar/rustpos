@php
    $sym = $doc->currencySymbol;
    $fmt = fn($v) => $sym . ' ' . number_format((float) $v, 2);
    $date = $doc->issuedAt;
    $b = $doc->business;
@endphp
<div style="width:80mm;margin:0 auto;background:#fff;color:#111;font-family:Helvetica,Arial,sans-serif;font-size:11px;line-height:1.45;box-sizing:border-box;">

    {{-- Header block --}}
    <div style="background:#111;color:#fff;text-align:center;padding:5mm 3mm;">
        @if($b->logo)<img src="{{ $b->logo }}" alt="logo" style="max-width:40mm;max-height:15mm;margin-bottom:2mm;"><br>@endif
        <div style="font-size:16px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;">{{ $b->name }}</div>
        <div style="font-size:10px;opacity:.85;">{{ $b->address }}</div>
        <div style="font-size:10px;opacity:.85;">{{ $b->phone }} · {{ $b->email }}</div>
        @if($b->website)<div style="font-size:10px;opacity:.85;">{{ $b->website }}</div>@endif
    </div>

    <div style="padding:3mm;">
        @if(!empty($b->branches))
            @foreach($b->branches as $br)
                <div style="text-align:center;font-size:10px;color:#555;">{{ $br['label'] ?? '' }} — {{ $br['address'] ?? '' }}{{ !empty($br['phone']) ? ' — '.$br['phone'] : '' }}</div>
            @endforeach
        @endif
        <div style="text-align:center;font-size:9px;color:#555;margin-top:1mm;">
            @if($b->registrationNo)Reg {{ $b->registrationNo }}@endif
            @if($b->tin) · TIN {{ $b->tin }}@endif
            @if($b->vatEnabled && $b->taxRegistrationNo) · VAT {{ $b->taxRegistrationNo }}@endif
        </div>

        @if($doc->isSample)
            <div style="text-align:center;margin:2mm 0;font-weight:bold;letter-spacing:3px;color:#999;">*** SAMPLE ***</div>
        @endif

        {{-- Meta box --}}
        <div style="border:1.5px solid #111;border-radius:2mm;padding:2mm;margin:3mm 0;">
            <div style="display:flex;justify-content:space-between;"><span>Invoice</span><strong>{{ $doc->number }}</strong></div>
            @if($doc->physicalReference)<div style="display:flex;justify-content:space-between;"><span>Ref</span><strong>{{ $doc->physicalReference }}</strong></div>@endif
            <div style="display:flex;justify-content:space-between;"><span>Date</span><strong>{{ $date }}</strong></div>
            @if(!empty($doc->meta['branch']))<div style="display:flex;justify-content:space-between;"><span>Branch</span><strong>{{ $doc->meta['branch'] }}</strong></div>@endif
            @if(!empty($doc->meta['rep']))<div style="display:flex;justify-content:space-between;"><span>Rep</span><strong>{{ $doc->meta['rep'] }}</strong></div>@endif
            @if($doc->employees && count($doc->employees) > 0)<div style="display:flex;justify-content:space-between;"><span>Employee(s)</span><strong>{{ implode(', ', array_column($doc->employees, 'name')) }}</strong></div>@endif
            @if(!empty($doc->meta['offlineReference']))<div style="display:flex;justify-content:space-between;"><span>Offline Ref</span><strong>{{ $doc->meta['offlineReference'] }}</strong></div>@endif
            @if(!empty($doc->meta['offlineSoldAt']))<div style="display:flex;justify-content:space-between;"><span>Offline Sold</span><strong>{{ $doc->meta['offlineSoldAt'] }}</strong></div>@endif
            @if($doc->amendedFrom)<div style="display:flex;justify-content:space-between;"><span>Amended From</span><strong>{{ $doc->amendedFrom }}</strong></div>@endif
            <div style="display:flex;justify-content:space-between;"><span>Status</span><strong>{{ $doc->paymentStatus }}{{ $doc->orderStatus ? ' / '.$doc->orderStatus : '' }}</strong></div>
        </div>

        {{-- Customer --}}
        <div style="font-size:10px;text-transform:uppercase;letter-spacing:2px;color:#777;">Customer</div>
        <div style="font-weight:bold;">{{ $doc->customer['name'] }}</div>
        @if(!empty($doc->customer['address']))<div>{{ $doc->customer['address'] }}</div>@endif
        @if(!empty($doc->customer['phone']))<div>{{ $doc->customer['phone'] }}</div>@endif
        @if(!empty($doc->customer['email']))<div>{{ $doc->customer['email'] }}</div>@endif
        @if(!empty($doc->customer['nic']))<div>NIC: {{ $doc->customer['nic'] }}</div>@endif
        @if(!empty($doc->customer['deliveryAddress']))<div><em>Deliver to:</em> {{ $doc->customer['deliveryAddress'] }}</div>@endif

        {{-- Items --}}
        <div style="margin-top:3mm;border-top:2px solid #111;border-bottom:1px solid #111;padding:1mm 0;font-size:9px;text-transform:uppercase;letter-spacing:1.5px;display:flex;justify-content:space-between;">
            <span>Item</span><span>Amount</span>
        </div>
        @foreach($doc->lines as $line)
            <div style="padding:1.5mm 0;border-bottom:1px dashed #bbb;">
                <div style="display:flex;justify-content:space-between;">
                    <strong style="max-width:48mm;">{{ $line->name }}</strong>
                    <strong>{{ $fmt($line->lineTotal) }}</strong>
                </div>
                <div style="font-size:9px;color:#666;">
                    {{ $line->quantity }}{{ $line->unit ? ' '.$line->unit : '' }} × {{ $fmt($line->unitPrice) }}
                    @if($line->sku) · {{ $line->sku }}@endif
                    @if($line->discountAmount > 0) · Disc -{{ $fmt($line->discountAmount) }}@endif
                </div>
            </div>
        @endforeach

        @if($showDiscountDetails ?? false && ($doc->lineDiscountTotal > 0 || $doc->invoiceDiscountTotal > 0))
            <div style="margin-top:2mm;border:2px solid #000;padding:2mm;background:#fff;">
                <div style="text-align:center;font-weight:bold;font-size:9px;">YOUR TOTAL DISCOUNT FOR THE BILL IS</div>
                <div style="text-align:center;font-weight:bold;font-size:12px;">-{{ $fmt($doc->lineDiscountTotal + $doc->invoiceDiscountTotal) }}</div>
            </div>
        @endif

        {{-- Totals --}}
        <div style="margin-top:2mm;">
            <div style="display:flex;justify-content:space-between;"><span>Subtotal</span><span>{{ $fmt($doc->grossSubtotal) }}</span></div>
            @if($doc->lineDiscountTotal > 0 && !($showDiscountDetails ?? false))<div style="display:flex;justify-content:space-between;"><span>Line Discounts</span><span>-{{ $fmt($doc->lineDiscountTotal) }}</span></div>@endif
            @if($doc->invoiceDiscountTotal > 0)<div style="display:flex;justify-content:space-between;"><span>Invoice Discount</span><span>-{{ $fmt($doc->invoiceDiscountTotal) }}</span></div>@endif
            @if($b->vatEnabled || $doc->vatTotal > 0)<div style="display:flex;justify-content:space-between;"><span>VAT</span><span>{{ $fmt($doc->vatTotal) }}</span></div>@endif
        </div>
        <div style="background:#111;color:#fff;display:flex;justify-content:space-between;padding:2mm;margin:2mm 0;font-size:14px;font-weight:bold;">
            <span>TOTAL</span><span>{{ $fmt($doc->netTotal) }}</span>
        </div>
        @include('invoices.print.partials.exchange', ['doc' => $doc])

        {{-- Payments --}}
        @if(!empty($doc->payments))
            @foreach($doc->payments as $p)
                <div style="display:flex;justify-content:space-between;"><span>{{ data_get($p, 'method', data_get($p, 'name', 'Payment')) }}</span><span>{{ $fmt(data_get($p, 'amount', 0)) }}</span></div>
            @endforeach
        @endif
        <div style="display:flex;justify-content:space-between;"><span>Paid</span><strong>{{ $fmt($doc->paidAmount) }}</strong></div>
        @if($doc->tenderedAmount > 0)<div style="display:flex;justify-content:space-between;color:#666;"><span>Tendered</span><span>{{ $fmt($doc->tenderedAmount) }}</span></div>@endif
        @if($doc->changeAmount > 0)<div style="display:flex;justify-content:space-between;color:#666;"><span>Change</span><span>{{ $fmt($doc->changeAmount) }}</span></div>@endif
        <div style="display:flex;justify-content:space-between;font-weight:bold;"><span>Balance</span><span>{{ $fmt($doc->balance) }}</span></div>

        @if($doc->note)
            <div style="margin-top:3mm;padding:2mm;border:1px dashed #111;font-style:italic;">{{ $doc->note }}</div>
        @endif

        @if($doc->loyalty)
            <div style="margin-top:2mm;font-size:9px;color:#666;">Loyalty: {{ is_array($doc->loyalty) ? json_encode($doc->loyalty) : $doc->loyalty }}</div>
        @endif

        <div style="margin-top:4mm;text-align:center;font-size:10px;color:#555;border-top:2px solid #111;padding-top:2mm;">
            {{ $b->footerNote ?? 'Thank you for your business!' }}
        </div>
    </div>
</div>
