<?php

namespace App\Http\Controllers;

use App\Filament\Resources\TillSessionResource;
use App\Models\Sales\PosSession;
use App\Services\CurrentContext;
use App\Services\TillHistoryService;
use App\Support\Invoice\InvoiceBusiness;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Till History printouts for one session: the 80mm Z-report or the A4
 * activity report as a bare print page in its own tab, and the A4 report as
 * a PDF download.
 *
 * A plain controller, not a Filament page, for the same reason as
 * InvoicePrintController: a print has to arrive as a bare document with its
 * own `@page` size and nothing else on it. The session is looked up through
 * TillSessionResource's own query, so a session the Till History list would
 * not show (another branch, a till the user is not assigned to) is a 404
 * here too.
 */
class TillSessionPrintController extends Controller
{
    /** The two supported stocks. Anything else is a 404, not a silent fallback. */
    public const PAPERS = ['a4', 'thermal80'];

    public function __construct(
        private readonly CurrentContext $context,
        private readonly TillHistoryService $history,
    ) {}

    /**
     * Arguments are untyped and read off the route by name: with path
     * tenancy the {workspace} prefix is the first route parameter and would
     * otherwise be bound positionally (see InvoicePrintController).
     */
    public function print(Request $request): View
    {
        $paper = (string) ($request->route('paper') ?? 'a4');
        abort_unless(in_array($paper, self::PAPERS, true), 404);

        $session = $this->resolve($request);

        return view('pos.print.till-document', $this->viewData($session) + [
            'paper' => $paper,
            'forPdf' => false,
        ]);
    }

    public function pdf(Request $request): Response
    {
        $session = $this->resolve($request);

        $html = view('pos.print.till-pdf', $this->viewData($session) + [
            'content' => 'pos.print.till-session-a4',
            'documentTitle' => 'Till report #'.$session->id,
            'forPdf' => true,
        ])->render();

        $filename = 'till-report-'.Str::slug($session->till?->name ?? 'till')
            .'-'.($session->opened_at?->format('Y-m-d') ?? 'session').'-'.$session->id.'.pdf';

        return Pdf::loadHTML($html)
            ->setPaper('a4', 'portrait')
            // Embed only the glyphs used; the full DejaVu font is ~800 KB.
            ->setOption('isFontSubsettingEnabled', true)
            ->download($filename);
    }

    private function resolve(Request $request): PosSession
    {
        /** @var PosSession $session */
        $session = TillSessionResource::getEloquentQuery()->findOrFail((int) $request->route('session'));

        abort_unless(TillSessionResource::canView($session), 403);

        return $session;
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(PosSession $session): array
    {
        $detail = $this->history->detail($session);
        $tenant = $this->context->tenant();

        return [
            'business' => InvoiceBusiness::forTenant($tenant),
            'session' => $session,
            'detail' => $detail,
            // session-close-80 reads the reconciliation under its own name.
            'reconciliation' => $detail['reconciliation'],
            'currencySymbol' => $this->context->currencySymbol(),
            'showExtendedCloseReport' => (bool) ($tenant?->settingsRow?->pos_show_extended_close_report ?? false),
        ];
    }
}
