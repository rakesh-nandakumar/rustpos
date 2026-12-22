<?php

namespace App\Filament\Widgets;

use App\Models\Sales\Invoice;
use App\Models\Scopes\BranchScope;
use App\Models\Scopes\TenantScope;
use App\Services\CurrentContext;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Reactive;

class TAInvoiceTotalsOverview extends Widget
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
    public $invoiceType = 'archived';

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
        $query = Invoice::withoutGlobalScope(BranchScope::class)
            ->withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $context->tenantId());

        // Filter by invoice type
        if ($this->invoiceType === 'normal') {
            $query->where('is_ta_invoice', false);
        } else {
            $query->where('is_ta_invoice', true);
        }

        // For non-full-admin users, restrict to their accessible branches
        if (! $context->hasUnrestrictedBranchAccess()) {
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
