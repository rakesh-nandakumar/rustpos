<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <style>
        html, body { margin: 0; padding: 0; background: #e2e8f0; }
        .toolbar { display: flex; gap: 12px; align-items: center; justify-content: center; padding: 10px; background: #1f2937;
            color: #f9fafb; font: 13px system-ui, -apple-system, "Segoe UI", sans-serif; }
        .toolbar button { border: 1px solid #4b5563; background: #374151; color: #f9fafb; padding: 6px 14px; border-radius: 6px; font: inherit; cursor: pointer; }
        #sheet { width: fit-content; margin: 16px auto; background: #fff; box-shadow: 0 1px 4px rgba(0, 0, 0, .3); }
        @media print {
            html, body { background: #fff; }
            .toolbar { display: none; }
            #sheet { margin: 0; box-shadow: none; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <span>{{ $title }} — print at 100% (Actual size), with no margins</span>
        <button type="button" onclick="window.print()">Print</button>
    </div>
    <div id="sheet"></div>

    <script>{!! file_get_contents(resource_path('js/cheque-writer.js')) !!}</script>
    <script>
        (() => {
            const { page, markup } = window.VellixCheque.printSvg(@json($sheet));
            const size = document.createElement('style');
            size.textContent = `@page { size: ${page.width}mm ${page.height}mm; margin: 0; }
                @media print { #sheet { width: ${page.width}mm; height: ${page.height - 0.5}mm; overflow: hidden; } }`;
            document.head.append(size);
            document.getElementById('sheet').innerHTML = markup;
            window.addEventListener('load', () => window.setTimeout(() => window.print(), 250));
        })();
    </script>
</body>
</html>
