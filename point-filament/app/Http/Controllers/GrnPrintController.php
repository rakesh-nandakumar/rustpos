<?php

namespace App\Http\Controllers;

use App\Filament\Resources\GrnResource;
use App\Models\Inventory\Grn;
use App\Services\CurrentContext;
use App\Services\GrnPaymentService;
use App\Services\GrnPrnCreditService;
use App\Support\Invoice\InvoiceBusiness;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class GrnPrintController extends Controller
{
    public const PAPERS = ['a4', 'thermal80'];

    public function __invoke(Request $request): View
    {
        $paper = (string) ($request->route('paper') ?? 'a4');
        abort_unless(in_array($paper, self::PAPERS, true), 404);
        abort_unless(GrnResource::canViewAny(), 403);

        /** @var Grn $grn */
        $grn = GrnResource::getEloquentQuery()
            ->with(['items.product', 'items.unit', 'branch', 'supplier', 'grnStatus'])
            ->findOrFail((int) $request->route('grn'));

        abort_unless(GrnResource::canView($grn), 403);
        GrnResource::assertBranchAccessible((int) $grn->branch_id);

        $context = app(CurrentContext::class);
        $business = InvoiceBusiness::forTenant($context->tenant());

        return view('filament.grns.print', [
            'grn' => $grn,
            'paper' => $paper,
            'payments' => app(GrnPaymentService::class)->displayDetails($grn),
            'prnCredits' => app(GrnPrnCreditService::class)->displayDetails($grn),
            'currency' => $context->currencySymbol(),
            'businessLogo' => $business->logo,
            'businessName' => $business->displayName($context->tenant()?->name),
        ]);
    }
}
