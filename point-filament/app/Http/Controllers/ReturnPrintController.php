<?php

namespace App\Http\Controllers;

use App\Filament\Resources\ReturnResource;
use App\Models\Central\TenantSetting;
use App\Models\Returns\CreditNote;
use App\Models\Returns\RefundMethod;
use App\Models\Returns\ReturnDoc;
use App\Services\CurrentContext;
use App\Support\Invoice\InvoiceBusiness;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ReturnPrintController extends Controller
{
    public const PAPERS = ['a4', 'thermal80'];

    public function __invoke(Request $request): View
    {
        $paper = (string) ($request->route('paper') ?? 'a4');
        abort_unless(in_array($paper, self::PAPERS, true), 404);

        /** @var ReturnDoc $return */
        $return = ReturnDoc::query()
            ->with(['items.product', 'items.invoiceItem', 'items.invoice', 'items.unit', 'items.reason', 'branch', 'customer', 'refundMethod', 'exchangeInvoice'])
            ->findOrFail((int) $request->route('return'));

        // A cashier who took the return at the till can reprint their own
        // slip even without the Returns module's view grant.
        $user = Auth::user();
        abort_unless($user && (
            ReturnResource::canView($return)
            || ($user->hasPermissionTo('isms_returns.create') && $return->created_by === $user->id)
        ), 403);
        abort_unless(app(CurrentContext::class)->canAccessBranch((int) $return->branch_id), 403);

        $context = app(CurrentContext::class);
        $tenant = $context->tenant();
        $business = InvoiceBusiness::forTenant($tenant);
        $method = $return->refundMethod?->code;

        $viewData = [
            'return' => $return,
            'paper' => $paper,
            'method' => $method,
            'creditNote' => $method === RefundMethod::CREDIT_NOTE
                ? CreditNote::query()->where('return_id', $return->id)->first()
                : null,
            'currency' => $context->currencySymbol(),
            'businessLogo' => $business->logo,
            'businessName' => $business->displayName($tenant?->name),
        ];

        // A cash return for a tenant using Invoice Template 3 follows that
        // receipt's compact 80 mm style, while retaining return-specific data.
        $template = TenantSetting::query()->where('tenant_id', $tenant?->id)->value('invoice_template');
        if ($paper === 'thermal80' && $method === RefundMethod::CASH && $template === 'template3') {
            return view('filament.returns.print-template3', $viewData + ['business' => $business]);
        }

        return view('filament.returns.print', $viewData);
    }
}
