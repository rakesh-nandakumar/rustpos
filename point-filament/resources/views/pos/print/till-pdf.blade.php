{{--
    DomPDF page wrapper for the A4 till reports. $content is the view to
    render inside: till-session-a4 for one session, till-history-a4 for a
    date range. Everything else in scope is passed through.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <title>{{ $documentTitle }}</title>
    <style>
        @page { size: A4 portrait; margin: 12mm 12mm 14mm; }
        html, body { margin: 0; padding: 0; background: #fff; }
    </style>
</head>
<body>
    @include($content)
</body>
</html>
