@php
    $sym = $doc->currencySymbol;
    $fmt = fn($v) => $sym . ' ' . number_format((float) $v, 2);
    $date = $doc->issuedAt;
    $b = $doc->business;

    // Get template configuration from session or use defaults
    $template = $template ?? [
        'header_background' => '#111',
        'header_text_color' => '#fff',
        'font_family' => 'Courier New',
        'font_size' => 11,
        'show_divider_lines' => true,
        'divider_style' => '=',
        'sections' => \App\Models\Central\CustomInvoiceTemplate::defaultSections(),
        'item_columns' => \App\Models\Central\CustomInvoiceTemplate::defaultItemColumns(),
        'header_fields' => \App\Models\Central\CustomInvoiceTemplate::defaultHeaderFields(),
        'footer_fields' => \App\Models\Central\CustomInvoiceTemplate::defaultFooterFields(),
    ];

    $rule = fn($c = null) => $template['show_divider_lines']
        ? '<div style="overflow:hidden;white-space:nowrap;letter-spacing:0;color:#333;">' . str_repeat($c ?: $template['divider_style'], 60) . '</div>'
        : '';

    $sectionOrder = collect($template['sections'])->sortBy('order')->pluck('id')->toArray();
    $visibleSections = collect($template['sections'])->where('visible', true)->pluck('id')->toArray();
    $visibleItemColumns = collect($template['item_columns'])->where('visible', true)->keys()->toArray();
    $visibleHeaderFields = collect($template['header_fields'])->where('visible', true)->keys()->toArray();
    $visibleFooterFields = collect($template['footer_fields'])->where('visible', true)->keys()->toArray();
@endphp
<div style="width:72mm;margin:0 auto;background:#fff;color:#000;font-family:{{ $template['font_family'] }},monospace;font-size:{{ $template['font_size'] }}px;line-height:1.4;box-sizing:border-box;padding:2mm 1mm;">

    {{-- Render sections in order --}}
    @foreach($sectionOrder as $sectionId)
        @if(!in_array($sectionId, $visibleSections))
            @continue
        @endif

        {{-- Header Section --}}
        @if($sectionId === 'header')
            <div style="text-align:center;">
                @if(in_array('logo', $visibleHeaderFields) && $b->logo)
                    <img src="{{ $b->logo }}" alt="logo" style="max-width:36mm;max-height:14mm;margin-bottom:1mm;"><br>
                @endif
                @if(in_array('business_name', $visibleHeaderFields))
                    <div style="font-size:{{ $template['font_size'] + 4 }}px;font-weight:bold;">[ {{ strtoupper($b->name) }} ]</div>
                @endif
                @if(in_array('description', $visibleHeaderFields) && $b->description)
                    <div>{{ $b->description }}</div>
                @endif
                @if(in_array('address', $visibleHeaderFields))
                    <div>{{ $b->address }}</div>
                @endif
                @if(in_array('phone', $visibleHeaderFields))
                    <div>Tel: {{ $b->phone }}</div>
                @endif
                @if(in_array('email', $visibleHeaderFields))
                    <div>{{ $b->email }}</div>
                @endif
                @if(in_array('website', $visibleHeaderFields) && $b->website)
                    <div>{{ $b->website }}</div>
                @endif
                @if(in_array('branches', $visibleHeaderFields) && !empty($b->branches))
                    @foreach($b->branches as $br)
                        <div>@ {{ $br['label'] ?? '' }}: {{ $br['address'] ?? '' }}{{ !empty($br['phone']) ? ' / '.$br['phone'] : '' }}</div>
                    @endforeach
                @endif
                @if(in_array('registration', $visibleHeaderFields))
                    <div style="font-size:{{ $template['font_size'] - 2 }}px;">
                        @if($b->registrationNo)REG:{{ $b->registrationNo }} @endif
                        @if($b->tin)TIN:{{ $b->tin }} @endif
                        @if($b->vatEnabled && $b->taxRegistrationNo)VAT:{{ $b->taxRegistrationNo }}@endif
                    </div>
                @endif
            </div>
            {!! $rule('=') !!}
        @endif

        {{-- Meta Section --}}
        @if($sectionId === 'meta')
            <div style="text-align:center;font-weight:bold;letter-spacing:3px;">INVOICE</div>
            @if($doc->isSample)<div style="text-align:center;letter-spacing:2px;">~ SAMPLE ~</div>@endif
            {!! $rule('=') !!}
            <div>No      : {{ $doc->number }}</div>
            @if($doc->physicalReference)<div>Ref     : {{ $doc->physicalReference }}</div>@endif
            <div>Date    : {{ $date }}</div>
            @if(!empty($doc->meta['branch']))<div>Branch  : {{ $doc->meta['branch'] }}</div>@endif
            @if(!empty($doc->meta['rep']))<div>Rep     : {{ $doc->meta['rep'] }}</div>@endif
            @if(!empty($doc->meta['offlineReference']))<div>Off Ref : {{ $doc->meta['offlineReference'] }}</div>@endif
            @if(!empty($doc->meta['offlineSoldAt']))<div>Off Sold: {{ $doc->meta['offlineSoldAt'] }}</div>@endif
            @if($doc->amendedFrom)<div>Amended : {{ $doc->amendedFrom }}</div>@endif
            {!! $rule('-') !!}
        @endif

        {{-- Customer Section --}}
        @if($sectionId === 'customer')
            <div>CUSTOMER: {{ $doc->customer['name'] }}</div>
            @if(!empty($doc->customer['address']))<div>{{ $doc->customer['address'] }}</div>@endif
            @if(!empty($doc->customer['phone']))<div>Tel: {{ $doc->customer['phone'] }}</div>@endif
            @if(!empty($doc->customer['email']))<div>{{ $doc->customer['email'] }}</div>@endif
            @if(!empty($doc->customer['nic']))<div>NIC: {{ $doc->customer['nic'] }}</div>@endif
            @if(!empty($doc->customer['deliveryAddress']))<div>DELIVER TO: {{ $doc->customer['deliveryAddress'] }}</div>@endif
            {!! $rule('=') !!}
        @endif

        {{-- Items Section --}}
        @if($sectionId === 'items')
            @foreach($doc->lines as $i => $line)
                <div style="font-weight:bold;">{{ $i + 1 }}. {{ $line->name }}</div>
                @if(in_array('sku', $visibleItemColumns) && $line->sku)
                    <div style="padding-left:4mm;font-size:{{ $template['font_size'] - 2 }}px;">SKU {{ $line->sku }}</div>
                @endif
                <div style="display:flex;justify-content:space-between;padding-left:4mm;">
                    @if(in_array('quantity', $visibleItemColumns))
                        <span>{{ $line->quantity }}{{ $line->unit ? ' '.$line->unit : '' }} @if(in_array('unit_price', $visibleItemColumns))x {{ number_format((float) $line->unitPrice, 2) }@endif</span>
                    @endif
                    @if(in_array('total', $visibleItemColumns))
                        <span>{{ $fmt($line->grossTotal) }}</span>
                    @endif
                </div>
                @if(in_array('discount', $visibleItemColumns) && $line->discountAmount > 0)
                    <div style="display:flex;justify-content:space-between;padding-left:4mm;">
                        <span>Discount</span><span>-{{ $fmt($line->discountAmount) }}</span>
                    </div>
                @endif
                <div style="height:1.5mm;"></div>
            @endforeach
            {!! $rule('-') !!}
        @endif

        {{-- Totals Section --}}
        @if($sectionId === 'totals')
            <div style="display:flex;justify-content:space-between;"><span>SUBTOTAL</span><span>{{ $fmt($doc->grossSubtotal) }}</span></div>
            @if($doc->lineDiscountTotal > 0)<div style="display:flex;justify-content:space-between;"><span>LINE DISC</span><span>-{{ $fmt($doc->lineDiscountTotal) }}</span></div>@endif
            @if($doc->invoiceDiscountTotal > 0)<div style="display:flex;justify-content:space-between;"><span>INV DISC</span><span>-{{ $fmt($doc->invoiceDiscountTotal) }}</span></div>@endif
            @if($b->vatEnabled || $doc->vatTotal > 0)<div style="display:flex;justify-content:space-between;"><span>VAT</span><span>{{ $fmt($doc->vatTotal) }}</span></div>@endif
            {!! $rule('=') !!}
            <div style="display:flex;justify-content:space-between;font-size:{{ $template['font_size'] + 3 }}px;font-weight:bold;"><span>TOTAL</span><span>{{ $fmt($doc->netTotal) }}</span></div>
            {!! $rule('=') !!}
            @include('invoices.print.partials.exchange', ['doc' => $doc])
        @endif

        {{-- Payments Section --}}
        @if($sectionId === 'payments')
            @if(!empty($doc->payments))
                <div>PAYMENTS</div>
                @foreach($doc->payments as $p)
                    <div style="display:flex;justify-content:space-between;padding-left:4mm;"><span>{{ data_get($p, 'method', data_get($p, 'name', 'Payment')) }}</span><span>{{ $fmt(data_get($p, 'amount', 0)) }}</span></div>
                @endforeach
            @endif
            <div style="display:flex;justify-content:space-between;"><span>PAID</span><span>{{ $fmt($doc->paidAmount) }}</span></div>
            @if($doc->tenderedAmount > 0)<div style="display:flex;justify-content:space-between;"><span>TENDERED</span><span>{{ $fmt($doc->tenderedAmount) }}</span></div>@endif
            @if($doc->changeAmount > 0)<div style="display:flex;justify-content:space-between;"><span>CHANGE</span><span>{{ $fmt($doc->changeAmount) }}</span></div>@endif
            <div style="display:flex;justify-content:space-between;font-weight:bold;"><span>BALANCE</span><span>{{ $fmt($doc->balance) }}</span></div>
        @endif

        {{-- Status Section --}}
        @if($sectionId === 'status')
            <div style="text-align:center;margin:3mm 0;">
                <span style="display:inline-block;border:2px solid #000;padding:1mm 5mm;font-weight:bold;letter-spacing:3px;transform:rotate(-3deg);">
                    {{ strtoupper($doc->paymentStatus) }}{{ $doc->orderStatus ? ' / '.strtoupper($doc->orderStatus) : '' }}
                </span>
            </div>
            {!! $rule('-') !!}
        @endif

        {{-- Footer Section --}}
        @if($sectionId === 'footer')
            @if(in_array('note', $visibleFooterFields) && $doc->note)
                <div>NOTE: {{ $doc->note }}</div>
            @endif
            @if(in_array('loyalty', $visibleFooterFields) && $doc->loyalty)
                <div style="font-size:{{ $template['font_size'] - 2 }}px;">LOYALTY: {{ is_array($doc->loyalty) ? json_encode($doc->loyalty) : $doc->loyalty }}</div>
            @endif
            @if(in_array('footer_note', $visibleFooterFields))
                {!! $rule('=') !!}
                <div style="text-align:center;">*** {{ $b->footerNote ?? 'THANK YOU, COME AGAIN' }} ***</div>
            @endif
        @endif
    @endforeach
</div>
