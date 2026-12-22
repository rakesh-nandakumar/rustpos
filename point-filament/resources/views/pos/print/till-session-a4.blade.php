{{--
    A4 till activity report for a single session. Printed from Till History
    (TillSessionPrintController, in the browser) and downloaded as a PDF
    (DomPDF, through the same controller). Same figures as the 80mm Z-report
    in session-close-80, laid out for a manager's file.

    Expects $business, $session, $detail (TillHistoryService::detail()),
    $currencySymbol and $forPdf.
--}}
@include('pos.print.partials.till-a4-styles')

<div class="till-a4">
    @include('pos.print.partials.till-a4-letterhead', [
        'title' => $detail['is_open'] ? 'Till Status Report' : 'Till Closing Report',
        'subtitle' => [
            ($session->till?->name ?? 'Till').' · '.($session->opened_at?->format('d M Y') ?? ''),
            'Session #'.$session->id,
        ],
    ])

    <div class="section">
        @include('pos.print.partials.till-a4-session')
    </div>

    <p class="footer">Printed {{ now()->format('d M Y, H:i') }}</p>
</div>
