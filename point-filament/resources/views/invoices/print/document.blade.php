{{--
    Standalone print document. Wraps whichever paper layout was asked for in a
    bare HTML page with the right @page size, then triggers the browser print
    dialog. The layouts themselves are shared with the Master Control live
    preview, so what a landlord approves is what comes out of the printer.
--}}
@php
    $isThermal = $paper === 'thermal80';
    $template = $template ?? 'default';

    // Determine the layout based on template and paper
    if ($template === 'default') {
        $layout = $isThermal ? 'invoices.print.thermal80' : 'invoices.print.a4';
    } elseif ($template === 'template2') {
        $layout = $isThermal ? 'invoices.print.template2.thermal80' : 'invoices.print.template2.a4';
    } elseif ($template === 'template3') {
        $layout = $isThermal ? 'invoices.print.template3.thermal80' : 'invoices.print.template3.a4';
    } elseif (is_numeric($template) && $customTemplate) {
        // Custom templates with a drag-and-drop layout use the layout renderer;
        // otherwise fall back to the section-based thermal80 template.
        if (! empty($customTemplate->layout)) {
            $layout = 'invoices.print.custom.layout';
        } elseif ($isThermal) {
            $layout = 'invoices.print.custom.thermal80';
        } else {
            $layout = 'invoices.print.thermal80';
        }
    } else {
        // Fallback to default
        $layout = $isThermal ? 'invoices.print.thermal80' : 'invoices.print.a4';
    }
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>{{ $doc->number }}</title>
    <style>
        @page {
            @if ($isThermal)
                /* Continuous roll: 80mm stock, 72mm printable. A fixed height
                   would clip a long bill, so the page grows with content. */
                size: 80mm auto;
                margin: 0;
            @else
                size: A4 portrait;
                margin: 0;
            @endif
        }

        html, body { margin: 0; padding: 0; background: #f3f4f6; }

        @media print {
            html, body { background: #fff; }
            .no-print { display: none !important; }
        }

        .toolbar { position: sticky; top: 0; z-index: 10; display: flex; gap: 8px; align-items: center;
            justify-content: center; padding: 10px; background: #1f2937; color: #f9fafb;
            font-family: system-ui, -apple-system, "Segoe UI", sans-serif; font-size: 13px; }
        .toolbar button, .toolbar a { appearance: none; border: 1px solid #4b5563; background: #374151;
            color: #f9fafb; padding: 6px 14px; border-radius: 6px; font: inherit; cursor: pointer;
            text-decoration: none; }
        .toolbar button:hover, .toolbar a:hover { background: #4b5563; }
        .toolbar .spacer { flex: 1 1 auto; max-width: 24px; }

        /* fit-content, so the drop shadow hugs the paper rather than the window:
           each layout declares its own stock width (210mm / 72mm) and centres
           itself inside this. */
        .sheet { width: fit-content; margin: 16px auto; background: #fff;
            box-shadow: 0 1px 3px rgba(0,0,0,.2); }
        @media print { .sheet { width: auto; margin: 0; box-shadow: none; } }
    </style>
</head>
<body>
    <div class="toolbar no-print">
        <span>{{ $isThermal ? '80mm receipt' : 'A4 invoice' }} — {{ $doc->number }}</span>
        <span class="spacer"></span>
        <button type="button" id="printBtn">Print</button>
        <a href="{{ route('invoices.print', ['invoice' => $invoiceKey, 'paper' => $isThermal ? 'a4' : 'thermal80', 'preview' => ($embed ?? false) ? 1 : null]) }}">
            Switch to {{ $isThermal ? 'A4' : '80mm' }}
        </a>
    </div>

    <div class="sheet" id="sheet">
        {{-- Real print: `preview` (the letterhead placeholder flag) is
             deliberately left unset here, distinct from `$embed` above. --}}
        @include($layout, ['doc' => $doc, 'template' => $customTemplate, 'showDiscountDetails' => $showDiscountDetails ?? false])
    </div>

    @unless(($embed ?? false))
    <script>
        const printBtn = document.getElementById('printBtn');
        const sheet = document.getElementById('sheet');

        printBtn.addEventListener('click', function() {
            window.print();
        });

        // Auto-open the dialog on arrival
        window.addEventListener('load', function() {
            setTimeout(function() {
                window.print();
            }, 250);
        });
    </script>
    @endunless
</body>
</html>