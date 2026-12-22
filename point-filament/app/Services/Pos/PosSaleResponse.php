<?php

namespace App\Services\Pos;

use App\Filament\Resources\InvoiceResource;
use App\Http\Controllers\InvoicePrintController;
use App\Models\Central\CustomInvoiceTemplate;
use App\Models\Central\TenantSetting;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\Loyalty\LoyaltyPointTransaction;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Services\CurrentContext;
use App\Services\LoyaltyService;
use App\Services\PosSettings;
use App\Support\Invoice\InvoiceBusiness;
use App\Support\Invoice\InvoiceDocument;
use App\Support\TillCash;

/**
 * What the terminal is told the instant a sale lands: the invoice number, the
 * receipt already rendered, the loyalty summary and the drawer figure.
 *
 * One builder for both ways a sale reaches the server — the page answering a
 * cashier who is waiting (Pos::completeCheckout) and the sale-sync endpoint
 * answering an instant sale's background post — so the two can never tell the
 * terminal different stories about the same invoice.
 */
final class PosSaleResponse
{
    /**
     * The success payload. Everything the terminal needs after a sale,
     * answered in the request that made it.
     *
     * The cashier used to wait out three round-trips back to back: the sale,
     * then sessionReconciliation() for the drawer badge, then
     * receiptDocument() for the receipt the modal opens on. Each is a full
     * Livewire request — session, auth, tenant and branch resolution,
     * component hydration — for work the sale request has already done and
     * can answer from what is in front of it.
     *
     * @return array<string, mixed>
     */
    public static function for(Invoice $invoice, ?PosSession $session): array
    {
        // receiptHtml() enforces the same rule again server-side — this
        // only decides whether the POS receipt modal has anything to show
        // the instant the sale lands.
        $canPrint = InvoiceResource::canPrintAtTill($invoice);

        return [
            'ok' => true,
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'message' => 'Sale '.$invoice->invoice_number.' completed.',
            'receipt' => [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'is_ta_invoice' => (bool) $invoice->is_ta_invoice,
                'can_print' => $canPrint,
                'paper' => 'thermal80',
                'html' => $canPrint ? self::receiptHtml((int) $invoice->id, 'thermal80') : '',
            ],
            // What the customer-facing display says as the sale closes —
            // "You earned 124 points, balance 1,364". Read off the ledger
            // this sale just wrote rather than recomputed on the client,
            // so a tier multiplier or an earn threshold can never make the
            // shopper's screen disagree with their actual account. Null
            // whenever there is nothing to say (walk-in sale, loyalty off).
            'loyalty' => self::loyaltySummary($invoice),
            // fresh(): this request just wrote the sale's cash movement,
            // so the session instance in hand has a stale movement list.
            // Only for someone allowed to see the drawer (TillCash) — for anyone
            // else nothing is worked out at all, which also keeps it off the sale.
            'reconciliation' => $session
                ? (function () use ($session): ?array {
                    if (! TillCash::visibleTo() && ! TillCash::normalOnly()) {
                        return null;
                    }

                    $freshSession = $session->fresh();

                    return TillCash::reconciliationFor($freshSession);
                })()
                : null,
        ];
    }

    /**
     * One sale, rendered on one paper stock.
     *
     * The print permission is re-checked here, not at the call sites, so none
     * of them can render a receipt the acting user is not allowed to print.
     */
    public static function receiptHtml(int $invoiceId, string $paper): string
    {
        $invoice = Invoice::with(InvoicePrintController::RELATIONS)->findOrFail($invoiceId);

        abort_unless(InvoiceResource::canPrintAtTill($invoice), 403);

        $context = app(CurrentContext::class);
        $tenant = $context->tenant();

        // Query settings directly to bypass any caching
        $settings = TenantSetting::where('tenant_id', $tenant->id)->first();

        $business = InvoiceBusiness::forTenant($tenant);
        $doc = InvoiceDocument::fromInvoice($invoice, $business, $context->currencySymbol());

        // Load employees for the invoice if employee commission is enabled
        $employeeCommissionEnabled = app(PosSettings::class)->employeeCommissionEnabled();
        if ($employeeCommissionEnabled) {
            $invoice->load('employees');
        }

        // Get the tenant's selected invoice template
        $template = $settings?->invoice_template ?? 'default';
        $customTemplate = null;

        // If it's a custom template ID, load the template configuration
        if (is_numeric($template)) {
            $customTemplate = CustomInvoiceTemplate::find($template);
        }

        // Determine the layout based on template and paper
        if ($template === 'default') {
            $layout = $paper === 'thermal80' ? 'invoices.print.thermal80' : 'invoices.print.a4';
        } elseif ($template === 'template2') {
            $layout = $paper === 'thermal80' ? 'invoices.print.template2.thermal80' : 'invoices.print.template2.a4';
        } elseif ($template === 'template3') {
            $layout = $paper === 'thermal80' ? 'invoices.print.template3.thermal80' : 'invoices.print.template3.a4';
        } elseif (is_numeric($template) && $customTemplate) {
            // Custom templates are 80mm thermal only
            $layout = $paper === 'thermal80' ? 'invoices.print.custom.thermal80' : 'invoices.print.thermal80';
        } else {
            // Fallback to default
            $layout = $paper === 'thermal80' ? 'invoices.print.thermal80' : 'invoices.print.a4';
        }

        return view($layout, [
            'doc' => $doc,
            'template' => $template,
            'customTemplate' => $customTemplate,
            'showDiscountDetails' => $settings?->pos_show_discount_details ?? false,
        ])->render();
    }

    /**
     * The points this sale moved, for the customer-facing display's closing
     * screen. Earn rows are positive and redemptions negative in the loyalty
     * ledger (see LoyaltyService), so the positive side of THIS invoice's
     * ledger is exactly what the shopper earned on it.
     *
     * @return array{earned: float, balance: float}|null
     */
    public static function loyaltySummary(Invoice $invoice): ?array
    {
        if (! $invoice->customer_id || ! app(PosSettings::class)->loyaltyEnabled()) {
            return null;
        }

        $program = app(LoyaltyService::class)->activeProgram();

        if (! $program) {
            return null;
        }

        return [
            'earned' => round((float) LoyaltyPointTransaction::where('invoice_id', $invoice->id)
                ->where('points', '>', 0)
                ->sum('points'), 2),
            'balance' => round((float) (CustomerLoyaltyBalance::where('customer_id', $invoice->customer_id)
                ->where('program_id', $program->id)
                ->first()?->points_balance ?? 0), 2),
        ];
    }
}
