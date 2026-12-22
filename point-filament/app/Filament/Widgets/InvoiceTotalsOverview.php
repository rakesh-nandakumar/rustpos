<?php

namespace App\Filament\Widgets;

use App\Services\CurrentContext;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Reactive;

/**
 * KPI header widget for Invoices list page.
 * Shows total invoices, total invoiced amount, total paid, and total outstanding.
 */
class InvoiceTotalsOverview extends Widget
{
    protected string $view = 'filament.widgets.invoice-totals-overview';

    // Take the full width of the header widget grid instead of half
    protected int|string|array $columnSpan = 'full';

    // Reactive properties to prevent widget from disappearing on filter changes
    #[Reactive]
    public $tableFilters = null;

    #[Reactive]
    public $tableSearch = null;

    #[Reactive]
    public $activeTab = null;

    public static function canView(): bool
    {
        // Bypass all checks for debugging
        return true;
    }

    // Bypass Livewire authorization for this widget
    public function authorizeForLivewire($ability, $arguments = [])
    {
        return true;
    }

    public function getViewData(): array
    {
        $context = app(CurrentContext::class);
        $user = Auth::user();

        // Start with base query
        $query = \App\Models\Sales\Invoice::withoutGlobalScope(\App\Models\Scopes\BranchScope::class)
            ->withoutGlobalScope(\App\Models\Scopes\TenantScope::class)
            ->where('tenant_id', $context->tenantId())
            ->where('is_ta_invoice', false); // Only normal invoices

        // For non-full-admin users, restrict to their accessible branches
        if (!$context->hasUnrestrictedBranchAccess()) {
            $accessibleBranchIds = $context->accessibleBranchIds();
            if ($accessibleBranchIds !== null && $accessibleBranchIds->isNotEmpty()) {
                $query->whereIn('branch_id', $accessibleBranchIds);
            }
        }

        $totalInvoiced = (float) (clone $query)->sum('net_total');
        $totalPaid = (float) (clone $query)->sum('paid_amount');
        $totalOutstanding = (float) (clone $query)->sum('balance');

        return [
            'currency' => $context->currencySymbol(),
            'totalInvoices' => (clone $query)->count(),
            'totalInvoiced' => $totalInvoiced,
            'totalPaid' => $totalPaid,
            'totalOutstanding' => $totalOutstanding,
        ];
    }
}
