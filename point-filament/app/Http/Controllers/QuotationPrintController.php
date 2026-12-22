<?php

namespace App\Http\Controllers;

use App\Models\Sales\Quotation;
use App\Services\CurrentContext;
use App\Services\QuotationService;
use App\Support\Invoice\InvoiceBusiness;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Picqer\Barcode\BarcodeGeneratorSVG;

class QuotationPrintController extends Controller
{
    public function __invoke(Request $request): View
    {
        $service = app(QuotationService::class);
        $service->authorize('print');
        $service->authorize('view');
        $quote = Quotation::with(['items', 'customer', 'branch', 'creator', 'confirmer'])->findOrFail((int) $request->route('quotation'));
        $service->accessibleBranch($quote->branch_id);
        $paper = (string) ($request->route('paper') ?? 'a5');
        abort_unless(in_array($paper, ['a5', 'thermal80'], true), 404);
        $context = app(CurrentContext::class);
        $generator = new BarcodeGeneratorSVG;

        return view('quotations.print.document', [
            'quote' => $quote, 'paper' => $paper,
            'business' => InvoiceBusiness::forTenant($context->tenant()),
            'businessName' => $context->tenant()?->name,
            'currency' => $context->currencySymbol(),
            'barcode' => $generator->getBarcode($quote->quotation_number, $generator::TYPE_CODE_128, 2, 42),
        ]);
    }
}
