<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\Concerns\HasKpiHeader;
use App\Filament\Resources\Concerns\HasStatusTabs;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Widgets\InvoiceTotalsOverview;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\TransactionClaim;
use App\Services\CurrentContext;
use App\Services\TAAutoMarkingService;
use App\Support\Invoice\InvoiceBusiness;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Renderless;

class ListInvoices extends ListRecords
{
    use HasKpiHeader;
    use HasStatusTabs;

    protected static string $resource = InvoiceResource::class;

    protected static string $tabStatusContext = Status::CTX_INVOICE_PAYMENT;

    protected static function tabStatusColumn(): string
    {
        return 'payment_status_id';
    }

    protected static string $kpiWidget = InvoiceTotalsOverview::class;

    public function content(Schema $schema): Schema
    {
        $schema = parent::content($schema);

        return $schema->components([
            ...$schema->getComponents(),
            View::make('filament.pages.invoice-list-poller'),
        ]);
    }

    public function updatedTableFilters(): void
    {
        Notification::make()
            ->title('Filters applied successfully')
            ->success()
            ->duration(2000)
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            // The source exposes legacy entry as its own screen
            // (invoices/legacy/create), gated by the same isms_invoices.create.
            Action::make('legacy')
                ->label('Add legacy invoice')
                ->color('gray')
                ->visible(fn (): bool => InvoiceResource::canCreate())
                ->url(fn (): string => InvoiceResource::getUrl('legacy')),

            Action::make('printDailyNormalReport')
                ->label('Print full report')
                ->color('success')
                ->icon('heroicon-o-printer')
                ->visible(fn (): bool => app(CurrentContext::class)->isTaEnabled() && auth()->user()?->is_ta_user)
                ->action(function () {
                    $this->printDailyNormalReport();
                }),

            Action::make('markRandomAsTa')
                ->label('Mark random as TA')
                ->color('warning')
                ->icon('heroicon-o-arrows-right-left')
                ->visible(fn (): bool => app(CurrentContext::class)->isTaEnabled() && auth()->user()?->hasPermissionTo('isms_ta.mark_random_as_ta'))
                ->action(function () {
                    $date = Carbon::now();

                    $service = app(TAAutoMarkingService::class);
                    $result = $service->markRandomInvoicesBasedOnCap($date);

                    if ($result['sales_exceed_cap']) {
                        Notification::make()
                            ->title('Random TA marking complete')
                            ->body("Marked {$result['marked_as_ta']} invoices as TA (Rs. ".number_format($result['total_marked'], 2).' total) to bring sales down to cap (Rs. '.number_format($result['cap'], 2).')')
                            ->success()
                            ->send();
                    } else {
                        Notification::make()
                            ->title('Sales do not exceed cap')
                            ->body('Sales (Rs. '.number_format($result['total_sales'], 2).') are not more than the cap value (Rs. '.number_format($result['cap'], 2).') for '.$date->format('l'))
                            ->warning()
                            ->send();
                    }
                }),
        ];
    }

    #[Renderless]
    public function printDailyNormalReport(): void
    {
        $tenant = app(CurrentContext::class)->tenant();
        $date = Carbon::today();

        // Get all sessions for today to calculate opening balance
        $sessions = PosSession::query()
            ->whereDate('opened_at', $date)
            ->where('tenant_id', $tenant->id)
            ->orderBy('opened_at')
            ->get();

        // Calculate opening balance: sum only the first opening balance per till for the day
        $openingBalance = 0;
        $tillFirstOpenings = [];

        foreach ($sessions as $session) {
            $tillId = $session->till_id;
            if (! isset($tillFirstOpenings[$tillId])) {
                $tillFirstOpenings[$tillId] = true;
                $openingBalance += (float) $session->opening_balance;
            }
        }

        // Get all non-TA (normal) invoices for today
        $actualInvoices = Invoice::query()
            ->where('tenant_id', $tenant->id)
            ->where('is_ta_invoice', false)
            ->whereDate('created_at', $date)
            ->with(['items', 'orderStatus'])
            ->get();

        // Calculate actual values
        $totalSales = $actualInvoices->sum('net_total');
        $totalPaid = $actualInvoices->sum('paid_amount');
        $totalBalance = $actualInvoices->sum('balance');

        // Calculate item discount from actual invoice items
        $itemDiscount = $actualInvoices->sum(function ($invoice) {
            return $invoice->items->sum('discount_value');
        });

        // Calculate onhold and cancelled bills from dedicated tables
        $cancelledBills = DB::table('cancelled_carts')
            ->whereDate('created_at', $date)
            ->where('tenant_id', $tenant->id)
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(total_amount), 0) as amount')
            ->first();

        $cancelledBillsCount = (int) ($cancelledBills->count ?? 0);
        $cancelledBillsAmount = (float) ($cancelledBills->amount ?? 0);

        $onholdBills = DB::table('held_sales as hs')
            ->whereDate('hs.created_at', $date)
            ->where('hs.tenant_id', $tenant->id)
            ->where('hs.status', 'held')
            ->selectRaw('COUNT(*) as count, COALESCE(SUM((SELECT COALESCE(SUM(hsi.quantity * hsi.unit_price), 0) FROM held_sale_items hsi WHERE hsi.held_sale_id = hs.id)), 0) as amount')
            ->first();

        $onholdBillsCount = (int) ($onholdBills->count ?? 0);
        $onholdBillsAmount = (float) ($onholdBills->amount ?? 0);

        // Get transaction claims for actual invoices
        $invoiceIds = $actualInvoices->pluck('id');
        $transactionClaims = TransactionClaim::query()
            ->whereIn('invoice_id', $invoiceIds)
            ->with('transaction.paymentMethod', 'transaction.cardMachine')
            ->get();

        // Calculate cash sales
        $cashPaymentMethod = PaymentMethod::where('code', 'cash')->first();
        $cashPaymentMethodId = $cashPaymentMethod ? $cashPaymentMethod->id : null;

        $cashSales = $transactionClaims->sum(function ($claim) use ($cashPaymentMethodId) {
            return $claim->transaction && $claim->transaction->payment_method_id === $cashPaymentMethodId ? $claim->transaction->amount : 0;
        });

        // Calculate card sales (non-cash)
        $cardSales = $transactionClaims->sum(function ($claim) use ($cashPaymentMethodId) {
            return $claim->transaction && $claim->transaction->payment_method_id !== $cashPaymentMethodId ? $claim->transaction->amount : 0;
        });

        // Get payment method breakdown
        $paymentMethods = $transactionClaims->filter(fn ($c) => $c->transaction !== null)
            ->groupBy('transaction.payment_method_id')
            ->map(function ($group) {
                $first = $group->first();
                $method = $first->transaction->paymentMethod;

                return [
                    'id' => $method->id,
                    'name' => $method->name ?? $method->code ?? 'Unknown',
                    'amount' => $group->sum(fn ($c) => $c->transaction->amount),
                ];
            })->values()->all();

        // Get card machine breakdown
        $cardMachines = $transactionClaims->filter(fn ($c) => $c->transaction !== null && $c->transaction->card_machine_id !== null)
            ->groupBy('transaction.card_machine_id')
            ->map(function ($group) {
                $first = $group->first();
                $machine = $first->transaction->cardMachine;

                return [
                    'name' => $machine?->name ?? 'Unknown',
                    'net' => $group->sum(fn ($c) => $c->transaction->amount),
                ];
            })->values()->all();

        // Build reconciliation array with actual (non-TA) values
        $actualReconciliation = [
            'total_sales' => $totalSales,
            'sales_cash' => $cashSales,
            'sales_card' => $cardSales,
            'total_paid' => $totalPaid,
            'total_balance' => $totalBalance,
            'payment_methods' => $paymentMethods,
            'opening_balance' => $openingBalance,
            'expected_balance' => 0,
            'refunds' => 0,
            'cash_in' => 0,
            'cash_in_lines' => [],
            'cash_out' => 0,
            'cash_out_lines' => [],
            'voucher_payouts' => 0,
            'vouchers_applied' => [],
            'voucher_encashments' => [],
            'card_machines' => $cardMachines,
            'employee_sales' => [],
            'cash_hidden' => false,
            'counted_balance' => null,
            'variance' => null,
            'gross_sales' => $totalSales,
            'item_discount' => $itemDiscount,
            'overall_discount' => 0,
            'loyalty_points' => 0,
            'advance_sales' => 0,
            'returned_bills_count' => 0,
            'returned_bills_amount' => 0,
            'cancelled_bills_count' => $cancelledBillsCount,
            'cancelled_bills_amount' => $cancelledBillsAmount,
            'onhold_bills_count' => $onholdBillsCount,
            'onhold_bills_amount' => $onholdBillsAmount,
            'cash_bill_count' => $actualInvoices->count(),
        ];

        // Create a mock session for the report
        $mockSession = new PosSession;
        $mockSession->id = 0;
        $mockSession->opened_at = $date->startOfDay();
        $mockSession->closed_at = null;
        $mockSession->opening_balance = $openingBalance;
        $mockSession->till = null;
        $mockSession->openedBy = null;

        $html = view('pos.print.session-close-80', [
            'session' => $mockSession,
            'business' => InvoiceBusiness::forTenant($tenant),
            'reconciliation' => $actualReconciliation,
            'currencySymbol' => app(CurrentContext::class)->currencySymbol(),
            'showExtendedCloseReport' => (bool) ($tenant?->settingsRow?->pos_show_extended_close_report ?? false),
            'isOpen' => true,
            'reportTitle' => 'DAILY ACTUAL REPORT',
            'showTillInfo' => false,
            'reportDate' => $date->format('d M Y'),
        ])->render();

        $this->js('
            const frame = document.createElement("iframe");
            frame.style.cssText = "position:fixed;left:-10000px;width:80mm;height:100mm";
            document.body.appendChild(frame);
            frame.contentDocument.open();
            frame.contentDocument.write('.json_encode($html, JSON_HEX_TAG | JSON_HEX_AMP).');
            frame.contentDocument.close();
            frame.contentWindow.focus();
            frame.contentWindow.print();
            setTimeout(() => frame.remove(), 1000);
        ');
    }
}
