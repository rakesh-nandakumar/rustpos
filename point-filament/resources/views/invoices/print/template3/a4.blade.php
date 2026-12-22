@php
    $sym = $doc->currencySymbol;
    $fmt = fn($v) => $sym . ' ' . number_format((float) $v, 2);
    $date = $doc->issuedAt;
    $b = $doc->business;
    $label = 'font-size:9px;text-transform:uppercase;letter-spacing:1.5px;color:#6366f1;font-weight:bold;margin-bottom:1.5mm;';
    $voucherDiscounts = collect($doc->discountBreakdown)->filter(fn ($discount) => str_starts_with($discount['label'] ?? '', 'Voucher '));
    $voucherDiscountTotal = round((float) $voucherDiscounts->sum('amount'), 2);
    $otherInvoiceDiscount = max(0, round($doc->invoiceDiscountTotal - $voucherDiscountTotal, 2));
@endphp
<div style="width:210mm;min-height:297mm;background:#f8fafc;font-family:'Segoe UI',Helvetica,Arial,sans-serif;color:#0f172a;box-sizing:border-box;position:relative;overflow:hidden;">

    {{-- Top band --}}
    <div style="background:linear-gradient(120deg,#4338ca,#7c3aed);color:#fff;padding:12mm 14mm 16mm;display:flex;justify-content:space-between;align-items:flex-start;">
        <div style="max-width:105mm;">
            @if($b->logo)
                <img src="{{ $b->logo }}" alt="logo" style="max-height:18mm;max-width:50mm;margin-bottom:3mm;background:#fff;border-radius:2mm;padding:1.5mm;">
            @endif
            <div style="font-size:22px;font-weight:700;line-height:1.2;">{{ $b->name }}</div>
            @if($b->description)<div style="font-size:11px;opacity:.85;margin-top:1mm;">{{ $b->description }}</div>@endif
            <div style="font-size:11px;opacity:.9;margin-top:3mm;line-height:1.6;">
                {{ $b->address }}<br>
                {{ $b->phone }} &nbsp;•&nbsp; {{ $b->email }}
                @if($b->website)<br>{{ $b->website }}@endif
            </div>
        </div>
        <div style="text-align:right;">
            <div style="font-size:11px;letter-spacing:4px;text-transform:uppercase;opacity:.8;">Invoice</div>
            <div style="font-size:28px;font-weight:300;font-family:Consolas,'Courier New',monospace;margin-top:1mm;">#{{ $doc->number }}</div>
            @if($doc->physicalReference)<div style="font-size:11px;opacity:.85;">Ref {{ $doc->physicalReference }}</div>@endif
            <div style="margin-top:3mm;">
                <span style="display:inline-block;background:#fff;color:#4338ca;padding:1mm 4mm;border-radius:20px;font-size:10px;font-weight:700;letter-spacing:1px;text-transform:uppercase;">{{ $doc->paymentStatus }}</span>
                @if($doc->orderStatus)
                    <span style="display:inline-block;border:1px solid #fff;color:#fff;padding:1mm 4mm;border-radius:20px;font-size:10px;letter-spacing:1px;text-transform:uppercase;">{{ $doc->orderStatus }}</span>
                @endif
            </div>
        </div>
    </div>

    @if($doc->isSample)
        <div style="position:absolute;top:55%;left:50%;transform:translate(-50%,-50%) rotate(-25deg);font-size:90px;font-weight:800;color:rgba(99,102,241,.07);letter-spacing:10px;pointer-events:none;">SAMPLE</div>
    @endif

    <div style="padding:0 14mm;margin-top:-8mm;">

        {{-- Info cards --}}
        <div style="display:flex;gap:4mm;">
            @if(!empty($doc->customer['isRegistered']))
                <div style="flex:1.3;background:#fff;border-radius:3mm;box-shadow:0 2px 8px rgba(15,23,42,.08);padding:4mm 5mm;font-size:11px;line-height:1.6;">
                    <div style="{{ $label }}">Billed To</div>
                    <div style="font-size:14px;font-weight:700;">{{ $doc->customer['name'] }}</div>
                    @if(!empty($doc->customer['address']))<div>{{ $doc->customer['address'] }}</div>@endif
                    @if(!empty($doc->customer['phone']))<div>{{ $doc->customer['phone'] }}</div>@endif
                    @if(!empty($doc->customer['email']))<div>{{ $doc->customer['email'] }}</div>@endif
                    @if(!empty($doc->customer['nic']))<div>NIC: {{ $doc->customer['nic'] }}</div>@endif
                    @if(!empty($doc->customer['deliveryAddress']))<div style="margin-top:1mm;color:#475569;"><em>Deliver to:</em> {{ $doc->customer['deliveryAddress'] }}</div>@endif
                </div>
            @endif
            <div style="flex:{{ !empty($doc->customer['isRegistered']) ? '1' : '1.3' }};background:#fff;border-radius:3mm;box-shadow:0 2px 8px rgba(15,23,42,.08);padding:4mm 5mm;font-size:11px;line-height:1.7;">
                <div style="{{ $label }}">Details</div>
                <div style="display:flex;justify-content:space-between;"><span style="color:#64748b;">Issued</span><strong>{{ $date }}</strong></div>
                @if(!empty($doc->meta['branch']))<div style="display:flex;justify-content:space-between;"><span style="color:#64748b;">Branch</span><strong>{{ $doc->meta['branch'] }}</strong></div>@endif
                @if(!empty($doc->meta['rep']))<div style="display:flex;justify-content:space-between;"><span style="color:#64748b;">Sales Rep</span><strong>{{ $doc->meta['rep'] }}</strong></div>@endif
                @if(!empty($doc->meta['offlineReference']))<div style="display:flex;justify-content:space-between;"><span style="color:#64748b;">Offline Ref</span><strong>{{ $doc->meta['offlineReference'] }}</strong></div>@endif
                @if(!empty($doc->meta['offlineSoldAt']))<div style="display:flex;justify-content:space-between;"><span style="color:#64748b;">Offline Sold</span><strong>{{ $doc->meta['offlineSoldAt'] }}</strong></div>@endif
                @if($doc->amendedFrom)<div style="display:flex;justify-content:space-between;"><span style="color:#64748b;">Amended From</span><strong>{{ $doc->amendedFrom }}</strong></div>@endif
            </div>
        </div>

        {{-- Items as cards --}}
        <div style="margin-top:7mm;">
            <div style="display:flex;padding:0 5mm 2mm;font-size:9px;text-transform:uppercase;letter-spacing:1.5px;color:#64748b;">
                <div style="flex:1;">Description</div>
                <div style="width:16mm;text-align:center;">Qty</div>
                <div style="width:30mm;text-align:right;">Unit Price</div>
                <div style="width:26mm;text-align:right;">Discount</div>
                <div style="width:32mm;text-align:right;">Amount</div>
            </div>
            @foreach($doc->lines as $line)
                <div style="display:flex;align-items:center;background:#fff;border-radius:2.5mm;box-shadow:0 1px 4px rgba(15,23,42,.06);padding:3.5mm 5mm;margin-bottom:2mm;font-size:11px;">
                    <div style="flex:1;">
                        <div style="font-weight:600;">{{ $line->name }}</div>
                        @if($line->sku)<div style="font-size:9px;color:#94a3b8;font-family:Consolas,'Courier New',monospace;">{{ $line->sku }}</div>@endif
                    </div>
                    <div style="width:16mm;text-align:center;">{{ $line->quantity }}{{ $line->unit ? ' '.$line->unit : '' }}</div>
                    <div style="width:30mm;text-align:right;font-family:Consolas,'Courier New',monospace;">{{ $fmt($line->unitPrice) }}</div>
                    <div style="width:26mm;text-align:right;font-family:Consolas,'Courier New',monospace;color:#64748b;">{{ $line->discountAmount > 0 ? '-'.$fmt($line->discountAmount) : '—' }}</div>
                    <div style="width:32mm;text-align:right;font-weight:700;font-family:Consolas,'Courier New',monospace;">{{ $fmt($line->lineTotal) }}</div>
                </div>
            @endforeach
        </div>

        {{-- Payments / note + totals --}}
        <div style="display:flex;gap:6mm;margin-top:6mm;">
            <div style="flex:1;font-size:11px;">
                @if(!empty($doc->payments))
                    <div style="{{ $label }}">Payments Received</div>
                    <div style="display:flex;flex-wrap:wrap;gap:2mm;">
                        @foreach($doc->payments as $p)
                            <span style="background:#eef2ff;color:#3730a3;border-radius:20px;padding:1.5mm 4mm;font-size:10px;">
                                {{ data_get($p, 'method', data_get($p, 'name', 'Payment')) }}
                                &nbsp;<strong>{{ $fmt(data_get($p, 'amount', 0)) }}</strong>
                            </span>
                        @endforeach
                    </div>
                @endif
                @if($doc->note)
                    <div style="margin-top:5mm;">
                        <div style="{{ $label }}">Note</div>
                        <div style="background:#fff;border-radius:2.5mm;padding:3mm 4mm;color:#475569;">{{ $doc->note }}</div>
                    </div>
                @endif
                @if($doc->loyalty)
                    <div style="margin-top:4mm;font-size:10px;color:#64748b;">Loyalty: {{ is_array($doc->loyalty) ? json_encode($doc->loyalty) : $doc->loyalty }}</div>
                @endif
            </div>

            <div style="width:78mm;font-size:11px;">
                <div style="padding:0 2mm;">
                    <div style="display:flex;justify-content:space-between;padding:1.2mm 0;"><span style="color:#64748b;">Subtotal</span><span>{{ $fmt($doc->grossSubtotal) }}</span></div>
                    @if($doc->lineDiscountTotal > 0)<div style="display:flex;justify-content:space-between;padding:1.2mm 0;"><span style="color:#64748b;">Line Discounts</span><span>-{{ $fmt($doc->lineDiscountTotal) }}</span></div>@endif
                    @if($doc->invoiceDiscountTotal > 0)
                        @foreach($voucherDiscounts as $voucherDiscount)
                            @php($voucherCode = trim(substr($voucherDiscount['label'], strlen('Voucher '))))
                            <div style="display:flex;justify-content:space-between;padding:1.2mm 0;"><span style="color:#64748b;">Voucher discount{{ $voucherCode !== '' ? ' ('.$voucherCode.')' : '' }}</span><span>-{{ $fmt($voucherDiscount['amount']) }}</span></div>
                        @endforeach
                        @if($otherInvoiceDiscount > 0)
                            <div style="display:flex;justify-content:space-between;padding:1.2mm 0;"><span style="color:#64748b;">{{ $voucherDiscounts->isNotEmpty() ? 'Other invoice discount' : 'Invoice Discount' }}</span><span>-{{ $fmt($otherInvoiceDiscount) }}</span></div>
                        @endif
                    @endif
                    @if($b->vatEnabled || $doc->vatTotal > 0)<div style="display:flex;justify-content:space-between;padding:1.2mm 0;"><span style="color:#64748b;">VAT</span><span>{{ $fmt($doc->vatTotal) }}</span></div>@endif
                    <div style="display:flex;justify-content:space-between;padding:1.2mm 0;font-weight:700;"><span>Total</span><span>{{ $fmt($doc->netTotal) }}</span></div>
                    <div style="display:flex;justify-content:space-between;padding:1.2mm 0;"><span style="color:#64748b;">Paid</span><span>{{ $fmt($doc->paidAmount) }}</span></div>
                    @if($doc->tenderedAmount > 0)<div style="display:flex;justify-content:space-between;padding:1.2mm 0;color:#94a3b8;"><span>Tendered</span><span>{{ $fmt($doc->tenderedAmount) }}</span></div>@endif
                    @if($doc->changeAmount > 0)<div style="display:flex;justify-content:space-between;padding:1.2mm 0;color:#94a3b8;"><span>Change</span><span>{{ $fmt($doc->changeAmount) }}</span></div>@endif
                    @include('invoices.print.partials.exchange', ['doc' => $doc])
                </div>
                <div style="margin-top:2mm;background:linear-gradient(120deg,#4338ca,#7c3aed);color:#fff;border-radius:3mm;padding:4mm 5mm;">
                    <div style="font-size:9px;letter-spacing:2px;text-transform:uppercase;opacity:.85;">Amount Due</div>
                    <div style="font-size:22px;font-weight:700;font-family:Consolas,'Courier New',monospace;">{{ $fmt($doc->balance) }}</div>
                </div>
            </div>
        </div>

        {{-- Registration + footer --}}
        <div style="margin-top:10mm;padding-top:4mm;border-top:1px solid #e2e8f0;font-size:10px;color:#64748b;display:flex;justify-content:space-between;gap:6mm;">
            <div style="line-height:1.6;">
                @if($b->registrationNo)<div>Reg No: <strong>{{ $b->registrationNo }}</strong></div>@endif
                @if($b->tin)<div>TIN: <strong>{{ $b->tin }}</strong></div>@endif
                @if($b->vatEnabled && $b->taxRegistrationNo)<div>VAT No: <strong>{{ $b->taxRegistrationNo }}</strong></div>@endif
            </div>
            @if(!empty($b->branches))
                <div style="line-height:1.6;text-align:right;">
                    @foreach($b->branches as $br)
                        <div><strong>{{ $br['label'] ?? '' }}</strong> — {{ $br['address'] ?? '' }}{{ !empty($br['phone']) ? ' — '.$br['phone'] : '' }}</div>
                    @endforeach
                </div>
            @endif
        </div>
        <div style="text-align:center;margin:6mm 0 10mm;font-size:12px;color:#4338ca;font-weight:600;">
            {{ $b->footerNote ?? 'Thank you — we appreciate your business.' }}
        </div>
    </div>
</div>
