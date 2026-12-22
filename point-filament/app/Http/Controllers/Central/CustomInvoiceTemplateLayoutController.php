<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Models\Central\CustomInvoiceTemplate;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Services\CurrentContext;
use App\Support\Invoice\InvoiceBusiness;
use App\Support\Invoice\InvoiceDocument;
use App\Support\Invoice\SampleInvoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class CustomInvoiceTemplateLayoutController extends Controller
{
    public function __construct(private readonly CurrentContext $context) {}

    /**
     * Save the drag-and-drop layout for a custom invoice template.
     */
    public function update(Request $request, CustomInvoiceTemplate $template): JsonResponse
    {
        $request->validate([
            'layout' => 'required|array',
            'paper_size' => 'required|in:thermal80,a4',
        ]);

        $template->update([
            'layout' => $request->input('layout'),
            'paper_size' => $request->input('paper_size'),
        ]);

        return response()->json(['ok' => true, 'message' => 'Design saved.']);
    }

    /**
     * Preview a layout-based custom invoice template using a sample invoice.
     */
    public function preview(CustomInvoiceTemplate $template): View
    {
        $tenant = $this->context->tenant();
        $settings = $tenant?->settingsRow?->toNestedArray() ?? [];
        $business = InvoiceBusiness::fromSettings($settings);
        $symbol = $settings['locale']['currency_symbol'] ?? 'Rs.';
        // Fall back to a derived symbol if not stored yet
        if (! $symbol || $symbol === 'Rs.') {
            $symbol = $this->context->currencySymbol();
        }

        $doc = SampleInvoice::build($business, $symbol);

        return view('invoices.print.custom.layout', [
            'doc' => $doc,
            'template' => $template,
            'preview' => true,
        ]);
    }
}
