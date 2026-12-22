<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Repair Note {{ $repair->repair_number }}</title>
    <style>
        @page { size: 80mm auto; margin: 0; }
        html, body { margin: 0; padding: 0; background: #f3f4f6; }
        @media print {
            html, body { background: #fff; }
            .no-print { display: none !important; }
            .sheet { width: auto; margin: 0; box-shadow: none; }
        }
        .toolbar { position: sticky; top: 0; z-index: 10; display: flex; gap: 8px; align-items: center;
            justify-content: center; padding: 10px; background: #1f2937; color: #f9fafb;
            font-family: system-ui, -apple-system, "Segoe UI", sans-serif; font-size: 13px; }
        .toolbar button { appearance: none; border: 1px solid #4b5563; background: #374151;
            color: #f9fafb; padding: 6px 14px; border-radius: 6px; font: inherit; cursor: pointer; }
        .sheet { width: fit-content; margin: 16px auto; background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,.2); }
        .inv-80 .repair-title { font-size: 11pt; margin: 1.5mm 0; }
        .inv-80 .repair-label { font-size: 7.5pt; font-weight: 700; margin: 2mm 0 1mm; }
        .inv-80 .repair-issue { border: 1px dashed #000; font-size: 8pt; min-height: 12mm;
            margin-top: 1mm; padding: 2mm; white-space: pre-wrap; overflow-wrap: anywhere; }
        .inv-80 .signature { border-top: 1px dashed #000; margin-top: 9mm; padding-top: 1mm; }
    </style>
    @include('invoices.print.partials.thermal80-style')
</head>
<body>
    <div class="toolbar no-print">
        <span>80mm Repair Note — {{ $repair->repair_number }}</span>
        <button type="button" onclick="window.print()">Print</button>
    </div>

    <div class="sheet">
        <div class="inv-80">
            @if ($business->logo !== null)
                <img class="logo" src="{{ $business->logo }}" alt="">
            @endif

            <p class="c shop">{{ $business->displayName() }}</p>
            @if ($business->description !== null)
                <p class="c tagline">{{ $business->description }}</p>
            @endif
            @if ($business->address !== null)
                <p class="c small">{{ $business->address }}</p>
            @endif
            @if ($repair->branch?->address)
                <p class="c small">{{ $repair->branch->address }}</p>
            @endif
            @foreach ($business->contactLines() as $contact)
                <p class="c small">{{ $contact['label'] }}: {{ $contact['value'] }}</p>
            @endforeach
            @foreach ($business->registrationLines() as $line)
                <p class="c small">{{ $line['label'] }}: {{ $line['value'] }}</p>
            @endforeach

            <div class="rule-solid"></div>
            <p class="c b repair-title">REPAIR NOTE</p>
            <div class="rule"></div>

            <div class="kv small"><span>Repair No</span><span class="b">{{ $repair->repair_number }}</span></div>
            <div class="kv small"><span>Received</span><span>{{ $repair->received_at?->format('d M Y, h:i A') }}</span></div>
            <div class="kv small"><span>Status</span><span class="b">{{ $repair->status?->name ?? 'Pending' }}</span></div>
            <div class="kv small"><span>Invoice</span><span>{{ $repair->invoice_number }}</span></div>
            @if ($repair->branch?->name)
                <div class="kv small"><span>Branch</span><span>{{ $repair->branch->name }}</span></div>
            @endif

            <div class="rule-solid"></div>
            <p class="repair-label">CUSTOMER</p>
            <p class="b">{{ $repair->customer?->business_name ?? 'Walk-in' }}</p>
            @if ($repair->customer?->phone)
                <p class="small">{{ $repair->customer->phone }}</p>
            @endif

            <div class="rule-solid"></div>
            <p class="repair-label">PRODUCT</p>
            <div class="item">
                <p class="item-name">{{ $repair->product_name }}</p>
                @if ($repair->product_sku)
                    <p class="item-sub">SKU: {{ $repair->product_sku }}</p>
                @endif
            </div>

            <div class="rule"></div>
            <p class="repair-label">REPORTED ISSUE / REPAIR DETAILS</p>
            <div class="repair-issue">{{ $repair->repair_note ?: '—' }}</div>

            @if ($repair->completed_at)
                <div class="rule-solid"></div>
                <div class="kv small"><span>Completed</span><span>{{ $repair->completed_at->format('d M Y, h:i A') }}</span></div>
            @endif

            <div class="signature">
                <p class="small">Customer signature: __________________</p>
                <p class="small" style="margin-top: 5mm;">Received by: _______________________</p>
            </div>

            @if ($business->footerNote !== null)
                <div class="rule-solid"></div>
                <p class="c small">{{ $business->footerNote }}</p>
            @endif
            <div class="rule" style="margin-top: 2mm;"></div>
            <p class="c small" style="margin-top: 2mm;">Please keep this note for collection.</p>
        </div>
    </div>

    <script>
        window.addEventListener('load', () => window.setTimeout(() => window.print(), 250));
    </script>
</body>
</html>
