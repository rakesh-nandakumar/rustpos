@php
    $sym = $doc->currencySymbol;
    $fmt = fn($v) => $sym . ' ' . number_format((float) $v, 2);
    $date = $doc->issuedAt;
    $b = $doc->business;
@endphp
<div style="width:210mm;min-height:297mm;background:#fff;display:flex;font-family:Georgia,'Times New Roman',serif;color:#1f2937;box-sizing:border-box;">

    {{-- Sidebar --}}
    <aside style="width:68mm;background:#0f2a24;color:#d1fae5;padding:14mm 8mm;box-sizing:border-box;font-family:Helvetica,Arial,sans-serif;font-size:11px;line-height:1.6;">
        @if($b->logo)
            <img src="{{ $b->logo }}" alt="logo" style="max-width:100%;max-height:22mm;margin-bottom:6mm;">
        @endif
        <div style="font-family:Georgia,serif;font-size:20px;font-weight:bold;color:#fff;line-height:1.2;margin-bottom:3mm;">{{ $b->name }}</div>
        @if($b->description)<div style="margin-bottom:4mm;opacity:.8;">{{ $b->description }}</div>@endif

        <div style="margin-top:6mm;text-transform:uppercase;letter-spacing:2px;font-size:9px;color:#34d399;">Contact</div>
        <div style="margin-top:1mm;">{{ $b->address }}</div>
        <div>{{ $b->phone }}</div>
        <div>{{ $b->email }}</div>
        @if($b->website)<div>{{ $b->website }}</div>@endif

        @if(!empty($b->branches))
            <div style="margin-top:6mm;text-transform:uppercase;letter-spacing:2px;font-size:9px;color:#34d399;">Branches</div>
            @foreach($b->branches as $br)
                <div style="margin-top:1mm;">
                    <strong style="color:#fff;">{{ $br['label'] ?? '' }}</strong><br>
                    {{ $br['address'] ?? '' }}
                    @if(!empty($br['phone']))<br>{{ $br['phone'] }}@endif
                </div>
            @endforeach
        @endif

        <div style="margin-top:6mm;text-transform:uppercase;letter-spacing:2px;font-size:9px;color:#34d399;">Registration</div>
        @if($b->registrationNo)<div>Reg No: {{ $b->registrationNo }}</div>@endif
        @if($b->tin)<div>TIN: {{ $b->tin }}</div>@endif
        @if($b->vatEnabled && $b->taxRegistrationNo)<div>VAT No: {{ $b->taxRegistrationNo }}</div>@endif

        <div style="margin-top:6mm;text-transform:uppercase;letter-spacing:2px;font-size:9px;color:#34d399;">Billed To</div>
        <div style="margin-top:1mm;color:#fff;font-weight:bold;">{{ $doc->customer['name'] }}</div>
        @if(!empty($doc->customer['address']))<div>{{ $doc->customer['address'] }}</div>@endif
        @if(!empty($doc->customer['phone']))<div>{{ $doc->customer['phone'] }}</div>@endif
        @if(!empty($doc->customer['email']))<div>{{ $doc->customer['email'] }}</div>@endif
        @if(!empty($doc->customer['nic']))<div>NIC: {{ $doc->customer['nic'] }}</div>@endif
        @if(!empty($doc->customer['deliveryAddress']))
            <div style="margin-top:2mm;"><em>Deliver to:</em> {{ $doc->customer['deliveryAddress'] }}</div>
        @endif
    </aside>

    {{-- Main --}}
    <main style="flex:1;padding:14mm 12mm;box-sizing:border-box;position:relative;">
        @if($doc->isSample)
            <div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%) rotate(-30deg);font-size:80px;color:rgba(16,185,129,.08);font-weight:bold;letter-spacing:8px;pointer-events:none;">SAMPLE</div>
        @endif

        <div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:3px solid #10b981;padding-bottom:5mm;">
            <div>
                <div style="font-size:34px;letter-spacing:6px;font-weight:bold;color:#0f2a24;">INVOICE</div>
                <div style="font-family:Helvetica,Arial,sans-serif;font-size:12px;color:#6b7280;margin-top:1mm;">No. {{ $doc->number }}</div>
                @if($doc->physicalReference)
                    <div style="font-family:Helvetica,Arial,sans-serif;font-size:11px;color:#6b7280;">Ref: {{ $doc->physicalReference }}</div>
                @endif
            </div>
            <div style="text-align:right;font-family:Helvetica,Arial,sans-serif;font-size:11px;line-height:1.7;">
                <div><span style="color:#6b7280;">Date</span> &nbsp;<strong>{{ $date }}</strong></div>
                @if(!empty($doc->meta['branch']))<div><span style="color:#6b7280;">Branch</span> &nbsp;<strong>{{ $doc->meta['branch'] }}</strong></div>@endif
                @if(!empty($doc->meta['rep']))<div><span style="color:#6b7280;">Sales Rep</span> &nbsp;<strong>{{ $doc->meta['rep'] }}</strong></div>@endif
                @if(!empty($doc->meta['offlineReference']))<div><span style="color:#6b7280;">Offline Ref</span> &nbsp;<strong>{{ $doc->meta['offlineReference'] }}</strong></div>@endif
                @if(!empty($doc->meta['offlineSoldAt']))<div><span style="color:#6b7280;">Offline Sold</span> &nbsp;<strong>{{ $doc->meta['offlineSoldAt'] }}</strong></div>@endif
                @if($doc->amendedFrom)<div><span style="color:#6b7280;">Amended From</span> &nbsp;<strong>{{ $doc->amendedFrom }}</strong></div>@endif
                <div style="margin-top:2mm;">
                    <span style="display:inline-block;background:#10b981;color:#fff;padding:1mm 4mm;border-radius:20px;font-size:10px;letter-spacing:1px;text-transform:uppercase;">{{ $doc->paymentStatus }}</span>
                    @if($doc->orderStatus)
                        <span style="display:inline-block;border:1px solid #10b981;color:#047857;padding:1mm 4mm;border-radius:20px;font-size:10px;letter-spacing:1px;text-transform:uppercase;">{{ $doc->orderStatus }}</span>
                    @endif
                </div>
            </div>
        </div>

        {{-- Items --}}
        <table style="width:100%;border-collapse:collapse;margin-top:8mm;font-family:Helvetica,Arial,sans-serif;font-size:11px;">
            <thead>
                <tr style="background:#ecfdf5;color:#065f46;text-transform:uppercase;font-size:9px;letter-spacing:1.5px;">
                    <th style="text-align:left;padding:3mm 2mm;">Item</th>
                    <th style="text-align:center;padding:3mm 2mm;">Qty</th>
                    <th style="text-align:right;padding:3mm 2mm;">Unit Price</th>
                    <th style="text-align:right;padding:3mm 2mm;">Discount</th>
                    <th style="text-align:right;padding:3mm 2mm;">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach($doc->lines as $i => $line)
                    <tr style="background:{{ $i % 2 ? '#f9fafb' : '#fff' }};border-bottom:1px solid #e5e7eb;">
                        <td style="padding:3mm 2mm;">
                            <strong>{{ $line->name }}</strong>
                            @if($line->sku)<div style="color:#9ca3af;font-size:9px;">SKU: {{ $line->sku }}</div>@endif
                        </td>
                        <td style="padding:3mm 2mm;text-align:center;">{{ $line->quantity }}{{ $line->unit ? ' '.$line->unit : '' }}</td>
                        <td style="padding:3mm 2mm;text-align:right;">{{ $fmt($line->unitPrice) }}</td>
                        <td style="padding:3mm 2mm;text-align:right;">{{ $line->discountAmount > 0 ? '-'.$fmt($line->discountAmount) : '—' }}</td>
                        <td style="padding:3mm 2mm;text-align:right;font-weight:bold;">{{ $fmt($line->lineTotal) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        {{-- Payments + Totals --}}
        <div style="display:flex;gap:8mm;margin-top:8mm;font-family:Helvetica,Arial,sans-serif;font-size:11px;">
            <div style="flex:1;">
                @if(!empty($doc->payments))
                    <div style="text-transform:uppercase;letter-spacing:2px;font-size:9px;color:#059669;margin-bottom:2mm;">Payments</div>
                    @foreach($doc->payments as $p)
                        <div style="display:flex;justify-content:space-between;border-bottom:1px dotted #d1d5db;padding:1.5mm 0;">
                            <span>{{ data_get($p, 'method', data_get($p, 'name', 'Payment')) }}</span>
                            <strong>{{ $fmt(data_get($p, 'amount', 0)) }}</strong>
                        </div>
                    @endforeach
                @endif
                @if($doc->note)
                    <div style="margin-top:5mm;padding:3mm;border-left:3px solid #10b981;background:#f0fdf4;font-style:italic;">{{ $doc->note }}</div>
                @endif
            </div>

            <div style="width:75mm;border:1px solid #10b981;border-radius:3mm;padding:4mm;">
                <div style="display:flex;justify-content:space-between;padding:1mm 0;"><span>Subtotal</span><span>{{ $fmt($doc->grossSubtotal) }}</span></div>
                @if($doc->lineDiscountTotal > 0)<div style="display:flex;justify-content:space-between;padding:1mm 0;"><span>Line Discounts</span><span>-{{ $fmt($doc->lineDiscountTotal) }}</span></div>@endif
                @if($doc->invoiceDiscountTotal > 0)<div style="display:flex;justify-content:space-between;padding:1mm 0;"><span>Invoice Discount</span><span>-{{ $fmt($doc->invoiceDiscountTotal) }}</span></div>@endif
                @if($b->vatEnabled || $doc->vatTotal > 0)<div style="display:flex;justify-content:space-between;padding:1mm 0;"><span>VAT</span><span>{{ $fmt($doc->vatTotal) }}</span></div>@endif
                <div style="display:flex;justify-content:space-between;padding:3mm 2mm;margin:2mm -2mm;background:#0f2a24;color:#fff;border-radius:2mm;font-size:14px;font-weight:bold;"><span>Total</span><span>{{ $fmt($doc->netTotal) }}</span></div>
                <div style="display:flex;justify-content:space-between;padding:1mm 0;"><span>Paid</span><span>{{ $fmt($doc->paidAmount) }}</span></div>
                @if($doc->tenderedAmount > 0)<div style="display:flex;justify-content:space-between;padding:1mm 0;color:#6b7280;"><span>Tendered</span><span>{{ $fmt($doc->tenderedAmount) }}</span></div>@endif
                @if($doc->changeAmount > 0)<div style="display:flex;justify-content:space-between;padding:1mm 0;color:#6b7280;"><span>Change</span><span>{{ $fmt($doc->changeAmount) }}</span></div>@endif
                <div style="display:flex;justify-content:space-between;padding:1mm 0;font-weight:bold;color:#047857;"><span>Balance Due</span><span>{{ $fmt($doc->balance) }}</span></div>
                @include('invoices.print.partials.exchange', ['doc' => $doc])
            </div>
        </div>

        @if($doc->loyalty)
            <div style="margin-top:6mm;font-family:Helvetica,Arial,sans-serif;font-size:10px;color:#6b7280;">Loyalty: {{ is_array($doc->loyalty) ? json_encode($doc->loyalty) : $doc->loyalty }}</div>
        @endif

        <div style="position:absolute;left:12mm;right:12mm;bottom:10mm;text-align:center;font-family:Helvetica,Arial,sans-serif;font-size:10px;color:#9ca3af;border-top:1px solid #e5e7eb;padding-top:3mm;">
            {{ $b->footerNote ?? 'Thank you for your business.' }}
        </div>
    </main>
</div>
