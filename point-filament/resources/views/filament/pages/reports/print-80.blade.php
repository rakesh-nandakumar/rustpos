<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <style>
        @page { size: 80mm auto; margin: 0; }
        html, body { margin: 0; padding: 0; width: 80mm; background: #fff; }
        .inv-80 .report-title { font-size: 10pt; margin: 1.5mm 0; text-transform: uppercase; }
        .inv-80 .report-meta { font-size: 7pt; }
        .inv-80 .report-summary { margin: 2mm 0; }
        .inv-80 .report-line {
            align-items: flex-start;
            border-bottom: 1px dashed #999;
            gap: 2mm;
            padding: 1.2mm 0;
        }
        .inv-80 .report-line .thermal-label { flex: 1; overflow-wrap: anywhere; }
        .inv-80 .report-line .thermal-value {
            flex: 0 1 45%;
            overflow-wrap: anywhere;
            white-space: normal;
        }
    </style>
    @include('invoices.print.partials.thermal80-style')
</head>
<body>
    <div class="inv-80" id="report-80">
        @if ($business->logo !== null)
            <img class="logo" src="{{ $business->logo }}" alt="">
        @endif

        <p class="c shop">{{ $business->displayName() }}</p>
        @if ($business->address !== null)
            <p class="c small">{{ $business->address }}</p>
        @endif
        @foreach ($business->contactLines() as $contact)
            <p class="c small">{{ $contact['label'] }}: {{ $contact['value'] }}</p>
        @endforeach

        <div class="rule-solid"></div>
        <p class="c b report-title">{{ $title }}</p>
        <p class="c report-meta">{{ $meta }}</p>
        <div class="rule-solid"></div>

        @if ($summary !== [])
            <div class="report-summary">
                @foreach ($summary as $label => $value)
                    <div class="kv small"><span>{{ $label }}</span><span class="b">{{ $value }}</span></div>
                @endforeach
            </div>
        @endif

        <div class="rule"></div>
        <p class="small b" style="margin-top: 1.5mm;">Records: {{ $recordCount }}</p>

        @forelse ($rows as $row)
            <div class="kv small report-line">
                <span class="thermal-label">{{ $row['label'] }}</span>
                <span class="thermal-value b">{{ $row['value'] }}</span>
            </div>
        @empty
            <p class="c small" style="margin-top: 2mm;">No records for these filters.</p>
        @endforelse

        @if ($totals !== [])
            <div class="rule"></div>
            @foreach ($totals as $total)
                <div class="kv small report-line">
                    <span class="thermal-label b">{{ $total['label'] }}</span>
                    <span class="thermal-value b">{{ $total['value'] }}</span>
                </div>
            @endforeach
        @endif

        @if ($omittedCount > 0)
            <p class="c small" style="margin-top: 2mm;">
                Showing {{ count($rows) }} of {{ $recordCount }} records. See the PDF for the full report.
            </p>
        @endif

        <div class="rule-solid"></div>
        <p class="c small">{{ $footer }}</p>
        @if ($business->footerNote !== null)
            <p class="c small" style="margin-top: 1mm;">{{ $business->footerNote }}</p>
        @endif
    </div>
</body>
</html>
