{{--
    Standalone print page for one till session, opened in its own tab from
    Till History (TillSessionPrintController). Wraps the 80mm Z-report or the
    A4 report in a bare page with the right @page size and opens the print
    dialog on arrival, the same way invoices/print/document does.
--}}
@php
    $isThermal = $paper === 'thermal80';
    $label = ($session->till?->name ?? 'Till').' — '.($session->opened_at?->format('d M Y') ?? '');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Till report — {{ $label }}</title>
    <style>
        @page {
            @if ($isThermal)
                /* Continuous roll: 80mm stock, 72mm printable. */
                size: 80mm auto;
                margin: 0;
            @else
                size: A4 portrait;
                margin: 12mm;
            @endif
        }

        html, body { margin: 0; padding: 0; background: #f3f4f6; }

        @media print {
            html, body { background: #fff; }
            .no-print { display: none !important; }
        }

        .toolbar { position: sticky; top: 0; z-index: 10; display: flex; gap: 8px; align-items: center;
            justify-content: center; flex-wrap: wrap; padding: 10px; background: #1f2937; color: #f9fafb;
            font-family: system-ui, -apple-system, "Segoe UI", sans-serif; font-size: 13px; }
        .toolbar button, .toolbar a { appearance: none; border: 1px solid #4b5563; background: #374151;
            color: #f9fafb; padding: 6px 14px; border-radius: 6px; font: inherit; cursor: pointer;
            text-decoration: none; }
        .toolbar button:hover, .toolbar a:hover { background: #4b5563; }
        .toolbar .spacer { flex: 1 1 auto; max-width: 24px; }

        .sheet { width: fit-content; margin: 16px auto; background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,.2); }
        .sheet.a4 { width: 210mm; max-width: 100%; padding: 12mm; box-sizing: border-box; }
        @media print { .sheet, .sheet.a4 { width: auto; margin: 0; padding: 0; box-shadow: none; } }
    </style>
</head>
<body>
    <div class="toolbar no-print">
        <span>{{ $isThermal ? '80mm till report' : 'A4 till report' }} — {{ $label }}</span>
        <span class="spacer"></span>
        <button type="button" onclick="window.print()">Print</button>
        <a href="{{ route('till-sessions.print', ['session' => $session->getKey(), 'paper' => $isThermal ? 'a4' : 'thermal80']) }}">
            Switch to {{ $isThermal ? 'A4' : '80mm' }}
        </a>
        <a href="{{ route('till-sessions.pdf', ['session' => $session->getKey()]) }}">Download PDF</a>
    </div>

    <div class="sheet {{ $isThermal ? '' : 'a4' }}">
        @if ($isThermal)
            @include('pos.print.session-close-80')
        @else
            @include('pos.print.till-session-a4')
        @endif
    </div>

    <script>
        // Open the dialog on arrival; the toolbar button covers a cancel.
        window.addEventListener('load', () => window.setTimeout(() => window.print(), 250));
    </script>
</body>
</html>
