@php
    // ── Settings ──────────────────────────────────────────────
    $softwareCredit = 'Software by Vellix Global | +94 77 320 8478';

    $b = $doc->business;
    $fmtNum = fn($v) => number_format((float) $v, 2);
    $fmtRs = fn($v) => $doc->currencySymbol . ' ' . number_format((float) $v, 2);
    $date = $doc->issuedAt;
    $sold = $doc->meta['offlineSoldAt'] ?? null;

    // Check if this is Visvams tenant
    $isVisvams = str_contains(strtolower($b->name ?? ''), 'visvams');
    $logoStyle = $isVisvams ? 'max-width:30mm;max-height:24mm;margin:0 auto;display:block;' : 'max-width:42mm;max-height:34mm;margin:0 auto;display:block;';

    // The invoice number's barcode, sized for a scanner (InvoiceBarcode).
    $barcode = $doc->barcodeSvg();

    $solid = 'border-top:1px solid #000;';
    $dashed = 'border-top:1px dashed #000;';
    $row = 'display:flex;justify-content:space-between;align-items:baseline;';
    $hasDiscountBox = ($showDiscountDetails ?? false) && ($doc->lineDiscountTotal > 0 || $doc->invoiceDiscountTotal > 0);
    $voucherDiscounts = collect($doc->discountBreakdown)->filter(fn ($discount) => str_starts_with($discount['label'] ?? '', 'Voucher '));
    $voucherDiscountTotal = round((float) $voucherDiscounts->sum('amount'), 2);
    $otherInvoiceDiscount = max(0, round($doc->invoiceDiscountTotal - $voucherDiscountTotal, 2));
@endphp
<div style="width:72mm;margin:0 auto;background:#fff;color:#000;font-family:'DejaVu Sans Mono','Noto Sans Mono',Consolas,'Courier New',monospace;font-size:11px;line-height:1.45;box-sizing:border-box;padding:3mm 1mm;">

    {{-- Header --}}
    <div style="text-align:center;">
        {{-- Shop logo (kalash + VT) comes from the logo field --}}
        @if($b->logo)
            <img src="{{ $b->logo }}" alt="logo" style="{{ $logoStyle }}">
        @endif
        <div style="font-family:'Open Sans','Segoe UI',Arial,sans-serif;font-size:21px;font-weight:800;line-height:1.15;text-transform:uppercase;margin-top:1mm;">{{ $b->name }}</div>
        <div style="margin-top:1mm;font-size:12px;">{{ $b->address }}</div>
        <div style="font-size:12px;">Tel: {{ $b->phone }}</div>
        @if($b->email)<div>{{ $b->email }}</div>@endif
        @if($b->website)<div>{{ $b->website }}</div>@endif
        @foreach(($b->branches ?? []) as $br)
            <div style="font-size:10px;">{{ $br['label'] ?? '' }}: {{ $br['address'] ?? '' }}{{ !empty($br['phone']) ? ' / '.$br['phone'] : '' }}</div>
        @endforeach
        <div style="font-size:9px;">
            @if($b->registrationNo)Reg: {{ $b->registrationNo }} @endif
            @if($b->tin)TIN: {{ $b->tin }} @endif
            @if($b->vatEnabled && $b->taxRegistrationNo)VAT: {{ $b->taxRegistrationNo }}@endif
        </div>
    </div>

    <div style="{{ $solid }}margin-top:2mm;"></div>

    {{-- Meta --}}
    <style>
        .template3-meta > div > :last-child { font-weight:600; }
    </style>
    <div class="template3-meta" style="font-size:8px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));column-gap:3mm;row-gap:0.5mm;position:relative;">
        <span aria-hidden="true" style="position:absolute;top:0;bottom:0;left:50%;border-left:0.3mm solid #000;pointer-events:none;"></span>
        <div style="{{ $row }}"><span>No</span><strong>{{ $doc->number }}</strong></div>
        @if(!empty($doc->meta['till']))<div style="{{ $row }}"><span>Till</span><span>{{ $doc->meta['till'] }}</span></div>@endif
        @if(!empty($doc->meta['branch']))<div style="{{ $row }}"><span>Branch</span><span>{{ $doc->meta['branch'] }}</span></div>@endif
        @if(!empty($doc->meta['rep']))<div style="{{ $row }}"><span>Employee(s)</span><span>{{ $doc->meta['rep'] }}</span></div>@endif
        <div style="{{ $row }}"><span>Date</span><span>{{ $date }}</span></div>
        @if($doc->physicalReference)<div style="{{ $row }}"><span>Receipt No</span><span>{{ $doc->physicalReference }}</span></div>@endif
        @if($sold)<div style="{{ $row }}"><span>Sold</span><span>{{ $sold }}</span></div>@endif
        @if(!empty($doc->meta['offlineReference']))<div style="{{ $row }}"><span>Offline Ref</span><span>{{ $doc->meta['offlineReference'] }}</span></div>@endif
        @if($doc->amendedFrom)<div style="{{ $row }}"><span>Amended From</span><span>{{ $doc->amendedFrom }}</span></div>@endif
        @if($doc->orderStatus)<div style="{{ $row }}"><span>Order</span><span>{{ $doc->orderStatus }}</span></div>@endif
        <div style="{{ $row }}"><span>Status</span><span>{{ $doc->paymentStatus }}</span></div>
        @if(!empty($doc->customer['isRegistered']))
            <div style="grid-column:1 / -1;display:flex;justify-content:space-between;gap:2mm;font-size:9px;">
                <strong>{{ $doc->customer['name'] }}</strong>
                @if(!empty($doc->customer['phone']))<span>Tel: {{ $doc->customer['phone'] }}</span>@endif
            </div>
            @if(!empty($doc->customer['address']))<div style="grid-column:1 / -1;">{{ $doc->customer['address'] }}</div>@endif
            @if(!empty($doc->customer['email']))<div style="grid-column:1 / -1;">{{ $doc->customer['email'] }}</div>@endif
            @if(!empty($doc->customer['nic']))<div style="grid-column:1 / -1;">NIC: {{ $doc->customer['nic'] }}</div>@endif
            @if(!empty($doc->customer['deliveryAddress']))<div style="grid-column:1 / -1;">Deliver to: {{ $doc->customer['deliveryAddress'] }}</div>@endif
        @endif
    </div>

    @include('invoices.print.partials.exchange', ['doc' => $doc, 'showReplacementItems' => false, 'deductionFirst' => true])

    {{-- Items --}}
    <div style="{{ $solid }}margin-top:1.5mm;"></div>
    @foreach($doc->lines as $line)
        @php
            $numberWidth = (strlen((string) $loop->iteration) + 1) * 1.8;
            $productIndent = $numberWidth + 0.8;
            $discLabel = 'Discount Less';
        @endphp
        <div style="padding:0.8mm 0;{{ !$loop->last ? 'border-bottom:1px dashed #000;' : '' }}">
            <div style="{{ $row }}font-size:11px;line-height:1.2;gap:2mm;">
                <div style="display:flex;flex:1;min-width:0;align-items:baseline;gap:0.8mm;">
                    <span style="flex:none;width:{{ $numberWidth }}mm;">{{ $loop->iteration }})</span>
                    <span style="flex:1;min-width:0;overflow-wrap:anywhere;">{{ $line->name }}</span>
                </div>
                @if($line->batchExpiry)<span style="flex:none;font-size:9px;white-space:nowrap;">{{ $line->batchExpiry }}</span>@endif
            </div>
            <div style="{{ $row }}font-size:11px;line-height:1.2;padding-left:{{ $productIndent }}mm;">
                <span>{{ $line->quantity + 0 }} {{ $line->unit ?: 'EACH' }} × {{ $fmtNum($line->unitPrice) }}</span>
                <span>{{ $fmtNum($line->grossTotal) }}</span>
            </div>
            @if($line->discountAmount > 0)
            <div style="{{ $row }}font-size:9px;line-height:1.15;padding-left:2mm;">
                <span>{{ $discLabel }}</span>
                <span>-{{ $fmtNum($line->discountAmount) }}</span>
            </div>
            @endif
        </div>
    @endforeach

    {{-- Discount Details Section --}}
    @if ($hasDiscountBox)
        <div style="background:#fff;border:2px solid #000;padding:2mm;width:80%;box-sizing:border-box;margin:2mm auto;">
            <div style="text-align:center;font-weight:700;font-size:9px;">YOUR TOTAL DISCOUNT FOR THE BILL IS</div>
            <div style="text-align:center;font-weight:700;font-size:13px;">-{{ $fmtNum($doc->lineDiscountTotal + $doc->invoiceDiscountTotal) }}</div>
        </div>
    @endif

    {{-- Totals --}}
    <div style="{{ $hasDiscountBox ? '' : $dashed }}padding-top:1.5mm;font-size:12px;">
        <div style="{{ $row }}"><span>Subtotal</span><span>{{ $fmtNum($doc->grossSubtotal) }}</span></div>
        @if($doc->lineDiscountTotal > 0 && !($showDiscountDetails ?? false))<div style="{{ $row }}"><span>Line discounts</span><span>-{{ $fmtNum($doc->lineDiscountTotal) }}</span></div>@endif
        @if($doc->invoiceDiscountTotal > 0)
            @foreach($voucherDiscounts as $voucherDiscount)
                @php($voucherCode = trim(substr($voucherDiscount['label'], strlen('Voucher '))))
                <div style="{{ $row }}"><span>Voucher discount{{ $voucherCode !== '' ? ' ('.$voucherCode.')' : '' }}</span><span>-{{ $fmtNum($voucherDiscount['amount']) }}</span></div>
            @endforeach
            @if($otherInvoiceDiscount > 0)
                <div style="{{ $row }}"><span>{{ $voucherDiscounts->isNotEmpty() ? 'Other invoice discount' : 'Invoice discount' }}</span><span>-{{ $fmtNum($otherInvoiceDiscount) }}</span></div>
            @endif
        @endif
        @if($b->vatEnabled || $doc->vatTotal > 0)<div style="{{ $row }}"><span>VAT</span><span>{{ $fmtNum($doc->vatTotal) }}</span></div>@endif
    </div>
    <div style="{{ $solid }}margin-top:1.5mm;"></div>
    <div style="{{ $row }}font-size:18px;font-weight:bold;padding:1.5mm 0;">
        <span>TOTAL</span><span>{{ $fmtRs($doc->netTotal) }}</span>
    </div>
    <div style="{{ $dashed }}"></div>

    {{-- Payments --}}
    <div style="padding:1.5mm 0;font-size:12px;">
        @foreach(($doc->payments ?? []) as $p)
            <div style="{{ $row }}"><span>{{ data_get($p, 'method', data_get($p, 'name', 'Payment')) }}</span><span>{{ $fmtNum(data_get($p, 'amount', 0)) }}</span></div>
            @if(data_get($p, 'reference'))<div style="font-size:10px;padding-left:2mm;">{{ data_get($p, 'reference') }}</div>@endif
        @endforeach
        <div style="{{ $row }}font-weight:bold;font-size:13px;"><span>Paid</span><span>{{ $fmtNum($doc->paidAmount) }}</span></div>
        @if($doc->tenderedAmount > 0 && $doc->changeAmount > 0)
            <div style="{{ $row }}"><span>Tendered</span><span>{{ $fmtNum($doc->tenderedAmount) }}</span></div>
            <div style="{{ $row }}"><span>Change</span><span>{{ $fmtNum($doc->changeAmount) }}</span></div>
        @endif
        @if($doc->balance > 0)<div style="{{ $row }}font-weight:bold;"><span>Balance</span><span>{{ $fmtNum($doc->balance) }}</span></div>@endif
    </div>
    <div style="{{ $dashed }}"></div>

    @if($doc->note)
        <div style="padding:1.5mm 0;font-size:10px;">Note: {{ $doc->note }}</div>
        <div style="{{ $dashed }}"></div>
    @endif

    @if($doc->loyalty)
        <div style="padding:1.5mm 0;font-size:10px;">Loyalty: {{ is_array($doc->loyalty) ? json_encode($doc->loyalty) : $doc->loyalty }}</div>
        <div style="{{ $dashed }}"></div>
    @endif

    {{-- Barcode --}}
    @if ($barcode !== '')
        <div style="text-align:center;margin:1.5mm 0;line-height:0;">{!! $barcode !!}</div>
    @endif

    {{-- Footer note (returns policy etc.) --}}
    @if($b->footerNote)
        <div style="text-align:center;font-size:11px;padding-bottom:1.5mm;">{{ $b->footerNote }}</div>
        <div style="{{ $dashed }}"></div>
    @endif

    <div style="text-align:center;font-size:12px;padding:2mm 0 1mm;">
        <div>Thank you for your business</div>
        <div>Come again!</div>
    </div>
    <div style="text-align:center;font-size:11px;font-weight:bold;">{{ $softwareCredit }}</div>
</div>
