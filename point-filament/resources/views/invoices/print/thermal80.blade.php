{{--
    80mm thermal receipt — the same InvoiceDocument the A4 layout renders, laid
    out for a 72mm printable width. Monochrome and monospace by design: thermal
    heads print no colour and receipt fonts are fixed-pitch, so alignment has to
    come from character cells rather than from table widths.

    Like A4: `preview => true` renders the letterhead fields unconditionally
    behind data-* markers so the Master Control bridge can repaint them as the
    landlord types; the print keeps its server-side @if guards, and amounts are
    wrapped in data-inv-amount spans in both modes. Only the TOTAL carries the
    currency symbol — the column is too narrow to repeat it per row.
--}}
@php
    $isPreview = $preview ?? false;
    $contacts = $doc->business->contactLines();
    $reg = $doc->business->registrationLines();
    $showBalance = $doc->netTotal - $doc->paidAmount > 0.005;
    $branchAddress = $doc->printedBranches()[0]['address'] ?? null;
    $barcode = $doc->barcodeSvg();
@endphp

@include('invoices.print.partials.thermal80-style')

<div class="inv-80">
    @if ($doc->business->logo !== null)
        <img class="logo" src="{{ $doc->business->logo }}" alt="" />
    @endif

    <p class="c shop" data-inv-bind="business_name">{{ $doc->business->displayName() }}</p>

    @if ($isPreview || $doc->business->description !== null)
        <p class="c tagline" data-inv-bind="business_description">{{ $doc->business->description }}</p>
    @endif

    @if ($isPreview || $doc->business->address !== null)
        <p class="c small" data-inv-bind="business_address">{{ $doc->business->address }}</p>
    @endif

    @if (! empty($branchAddress))
        <p class="c small">{{ $branchAddress }}</p>
    @endif

    @if ($isPreview)
        <p class="c small" data-inv-bind="business_phone" data-inv-prefix="Tel: ">Tel: {{ $doc->business->phone }}</p>
        <p class="c small" data-inv-bind="business_email" data-inv-prefix="Email: ">Email: {{ $doc->business->email }}</p>
        <p class="c small" data-inv-bind="business_website" data-inv-prefix="Web: ">Web: {{ $doc->business->website }}</p>
    @else
        @foreach ($contacts as $contact)
            <p class="c small">{{ $contact['label'] }}: {{ $contact['value'] }}</p>
        @endforeach
    @endif

    @if ($isPreview)
        <p class="c small" data-inv-bind="business_registration_no" data-inv-prefix="Reg. No: ">Reg. No: {{ $doc->business->registrationNo }}</p>
        <p class="c small" data-inv-bind="tin" data-inv-prefix="TIN: ">TIN: {{ $doc->business->tin }}</p>
        <p class="c small" data-inv-bind="tax_registration_no" data-inv-prefix="VAT No: ">VAT No: {{ $doc->business->taxRegistrationNo }}</p>
    @else
        @foreach ($reg as $line)
            <p class="c small">{{ $line['label'] }}: {{ $line['value'] }}</p>
        @endforeach
    @endif

    <div class="rule-solid"></div>

    <p class="c b" data-inv-title="upper">{{ strtoupper($doc->title()) }}</p>

    <div class="rule"></div>

    <div class="kv small"><span>No</span><span class="b">{{ $doc->number }}</span></div>
    @if (! empty($doc->meta['till']))
        <div class="kv small"><span>Till</span><span>{{ $doc->meta['till'] }}</span></div>
    @endif
    @if ($doc->employees !== null && count($doc->employees) > 0)
        <div class="kv small"><span>Employee(s)</span><span>{{ implode(', ', array_column($doc->employees, 'name')) }}</span></div>
    @endif
    <div class="kv small"><span>Date</span><span>{{ $doc->issuedAt }}</span></div>
    @if (! empty($doc->meta['offlineReference']))
        <div class="kv small"><span>Receipt No</span><span>{{ $doc->meta['offlineReference'] }}</span></div>
        @if (! empty($doc->meta['offlineSoldAt']))
            <div class="kv small"><span>Sold</span><span>{{ $doc->meta['offlineSoldAt'] }}</span></div>
        @endif
    @endif
    @if ($doc->physicalReference !== null)
        <div class="kv small"><span>Book ref</span><span>{{ $doc->physicalReference }}</span></div>
    @endif
    @if (! empty($doc->meta['rep']))
        <div class="kv small"><span>Served by</span><span>{{ $doc->meta['rep'] }}</span></div>
    @endif
    @if (! empty($doc->customer['isRegistered']))
        <div class="kv small"><span>Customer</span><span>{{ $doc->customer['name'] }}</span></div>
        @if (! empty($doc->customer['phone']))
            <div class="kv small"><span>{{ $doc->customer['phone'] }}</span></div>
        @endif
    @endif

    <div class="rule-solid"></div>

    @foreach ($doc->lines as $line)
        <div class="item">
            <p class="item-name">{{ $line->name }}</p>

            <div class="kv">
                <span>{{ $line->quantityLabel() }} × <span data-inv-amount="{{ $line->unitPrice }}">{{ number_format($line->unitPrice, 2) }}</span></span>
                <span data-inv-amount="{{ $line->grossTotal }}">{{ number_format($line->grossTotal, 2) }}</span>
            </div>

            @if ($line->hasDiscount())
                <div class="kv item-sub">
                    <span>Discount {{ $line->discountLabel() }}</span>
                    <span data-inv-amount="-{{ $line->discountAmount }}">-{{ number_format($line->discountAmount, 2) }}</span>
                </div>
                <div class="kv">
                    <span></span>
                    <span class="b" data-inv-amount="{{ $line->lineTotal }}">{{ number_format($line->lineTotal, 2) }}</span>
                </div>
            @endif

            @foreach ($line->traceLines() as $trace)
                <p class="item-sub">{{ $trace }}</p>
            @endforeach
        </div>
    @endforeach

    @if ($showDiscountDetails ?? false && ($doc->lineDiscountTotal > 0 || count($doc->discountBreakdown) > 0))
        <div class="rule-solid"></div>
        <div style="background:#fff;border:2px solid #000;padding:2mm;margin:2mm 0;">
            <p class="c b" style="font-size:8px;">YOUR TOTAL DISCOUNT FOR THE BILL IS</p>
            <div class="c b" style="font-size:11px;"><span data-inv-amount="-{{ $doc->lineDiscountTotal + collect($doc->discountBreakdown)->sum('amount') }}">-{{ number_format($doc->lineDiscountTotal + collect($doc->discountBreakdown)->sum('amount'), 2) }}</span></div>
        </div>
    @endif

    <div class="rule-solid"></div>

    <div class="kv"><span>Subtotal</span><span data-inv-amount="{{ $doc->grossSubtotal }}">{{ number_format($doc->grossSubtotal, 2) }}</span></div>

    @if ($doc->lineDiscountTotal > 0 && !($showDiscountDetails ?? false))
        <div class="kv"><span>Line discounts</span><span data-inv-amount="-{{ $doc->lineDiscountTotal }}">-{{ number_format($doc->lineDiscountTotal, 2) }}</span></div>
    @endif

    @foreach ($doc->discountBreakdown as $discount)
        <div class="kv small"><span>{{ $discount['label'] }}</span><span data-inv-amount="-{{ $discount['amount'] }}">-{{ number_format($discount['amount'], 2) }}</span></div>
    @endforeach

    @if ($doc->hasVatBreakdown())
        @foreach ($doc->vatBreakdown as $vat)
            <div class="kv small">
                <span>VAT {{ rtrim(rtrim(number_format($vat['rate'], 2, '.', ''), '0'), '.') }}% on {{ number_format($vat['base'], 2) }}</span>
                <span data-inv-amount="{{ $vat['vat'] }}">{{ number_format($vat['vat'], 2) }}</span>
            </div>
        @endforeach
    @elseif ($doc->business->vatEnabled && $doc->vatTotal > 0)
        <div class="kv"><span>VAT</span><span data-inv-amount="{{ $doc->vatTotal }}">{{ number_format($doc->vatTotal, 2) }}</span></div>
    @endif

    <div class="rule-solid"></div>

    <div class="kv grand">
        <span>TOTAL</span>
        <span data-inv-amount="{{ $doc->netTotal }}" data-inv-symbol="1">{{ $doc->currencySymbol }} {{ number_format($doc->netTotal, 2) }}</span>
    </div>

    @include('invoices.print.partials.exchange', ['doc' => $doc])

    <div class="rule"></div>

    @foreach ($doc->payments as $payment)
        <div class="kv">
            <span>{{ $payment['method'] }}{{ $payment['pending'] ? ' (pending)' : '' }}</span>
            <span data-inv-amount="{{ $payment['amount'] }}">{{ number_format($payment['amount'], 2) }}</span>
        </div>
        @if ($payment['reference'] !== null)
            <p class="item-sub">{{ $payment['reference'] }}</p>
        @endif
    @endforeach

    @if ($doc->hasChangeReturned())
        <div class="kv b"><span>Tendered</span><span data-inv-amount="{{ $doc->tenderedAmount }}">{{ number_format($doc->tenderedAmount, 2) }}</span></div>
        <div class="kv b"><span>Change given</span><span data-inv-amount="{{ $doc->changeAmount }}">{{ number_format($doc->changeAmount, 2) }}</span></div>
    @endif

    <div class="kv b"><span>Paid</span><span data-inv-amount="{{ $doc->paidAmount }}">{{ number_format($doc->paidAmount, 2) }}</span></div>

    @if ($showBalance)
        <div class="kv b"><span>BALANCE DUE</span><span data-inv-amount="{{ $doc->balance }}">{{ number_format($doc->balance, 2) }}</span></div>
    @endif

    @if ($doc->hasPendingTender())
        <p class="note">* Pending tenders are not settled until cleared.</p>
    @endif

    {{-- Loyalty information for members --}}
    @if ($doc->loyalty !== null)
        <div class="rule"></div>
        <div class="kv b"><span>Points earned</span><span>{{ number_format($doc->loyalty['earned'], 2) }}</span></div>
        @if ($doc->loyalty['balance'] !== null)
            <div class="kv b"><span>Points balance</span><span>{{ number_format($doc->loyalty['balance'], 2) }}</span></div>
        @endif
        @if ($doc->loyalty['tier'] !== null)
            <div class="kv b"><span>Member tier</span><span>{{ $doc->loyalty['tier'] }}</span></div>
        @endif
        @if ($doc->loyalty['expires_at'] !== null)
            <div class="kv b"><span>Points expire</span><span>{{ $doc->loyalty['expires_at'] }}</span></div>
        @endif
    @endif

    <div class="rule"></div>

    @if ($barcode !== '')
        <div class="barcode" style="margin: 1.5mm 0; padding: 0;">{!! $barcode !!}</div>
    @endif

    {{-- Invoice footer --}}
    @if ($doc->business->footerNote !== null)
        <div style="margin-top: 0;">
            <p class="note c" style="font-weight: 600;">{{ $doc->business->footerNote }}</p>
        </div>
    @endif

    <div class="rule" style="margin-top: 0;"></div>

    <p class="c small" style="margin-top:2mm">Thank you for your business</p>
    <p class="c small" style="margin-top:1mm">Come again!</p>
    <p class="c small b" style="margin-top:1mm">Software by Vellix Global | +94 77 320 8478</p>

    @if ($doc->isSample)
        <div class="sample">SAMPLE PREVIEW — nothing was sold</div>
    @endif
</div>
