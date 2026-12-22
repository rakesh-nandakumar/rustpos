<?php

namespace App\Filament\Resources\TAInvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\TAInvoiceResource;
use App\Filament\Support\TaQuarantineActions;
use App\Models\Central\Tenant;
use App\Models\Lookups\PaymentMethod;
use App\Models\Lookups\Status;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\QueuedSale;
use App\Models\Sales\Till;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionClaim;
use App\Services\ApprovalPasswords;
use App\Services\AuditLog;
use App\Services\CashMovementService;
use App\Services\CurrentContext;
use App\Services\Pos\QueuedSaleAutoResolver;
use App\Services\Pos\QueuedSaleProcessor;
use App\Services\PosSessionService;
use App\Support\TillCash;
use App\Support\Invoice\InvoiceBusiness;
use App\Support\ReasonOptions;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use RuntimeException;

class TillDetails extends Page
{
    protected static string $resource = TAInvoiceResource::class;

    protected static ?string $title = 'Archived Invoices Dashboard';

    protected string $view = 'filament.pages.till-details';

    #[Locked]
    public ?string $closeReceiptHtml = null;

    #[Locked]
    public ?string $actualReportHtml = null;

    #[Locked]
    public ?string $taReportHtml = null;

    #[Locked]
    public array $archiveDifferences = [];

    public ?string $selectedDate = null;

    public ?string $dateFilterType = null;

    public function dismissCloseReceipt(): void
    {
        $this->closeReceiptHtml = null;
    }

    public function dismissActualReport(): void
    {
        $this->actualReportHtml = null;
    }

    public function dismissTaReport(): void
    {
        $this->taReportHtml = null;
    }

    public function selectDate(?string $date): void
    {
        $this->selectedDate = $date;
        $this->calculateArchiveDifferences();
    }

    public function resetToToday(): void
    {
        $this->selectedDate = null;
        $this->dateFilterType = null;
        $this->calculateArchiveDifferences();
    }

    public function refreshDashboard(): void
    {
        $this->calculateArchiveDifferences();
    }

    public function updatedDateFilterType(): void
    {
        if ($this->dateFilterType === 'yesterday') {
            $this->selectedDate = Carbon::yesterday()->toDateString();
        } elseif ($this->dateFilterType === 'custom') {
            // Keep current selected date or set to null to let user pick
            if (! $this->selectedDate) {
                $this->selectedDate = Carbon::today()->toDateString();
            }
        } else {
            $this->selectedDate = null;
        }
        $this->calculateArchiveDifferences();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('switch_to_open')
                ->label('Open View')
                ->icon(Heroicon::OutlinedCalculator)
                ->color('primary')
                ->visible(fn (): bool => static::canViewTillDetails())
                ->url(fn (): string => TAInvoiceResource::getUrl('index')),
            Action::make('show_archived')
                ->label('Archived View')
                ->color('gray')
                ->visible(fn (): bool => TAInvoiceResource::canViewAny())
                ->url(fn (): string => TAInvoiceResource::getUrl('hidden', ['invoiceType' => 'archived'])),
            Action::make('show_normal')
                ->label('Normal View')
                ->color('gray')
                ->visible(fn (): bool => TAInvoiceResource::canViewAny() && InvoiceResource::canViewAny())
                ->url(fn (): string => TAInvoiceResource::getUrl('hidden', ['invoiceType' => 'normal'])),
            TaQuarantineActions::forTenant(),
        ];
    }

    /** Archived invoices are hidden while the tenant is quarantined. */
    public function isQuarantined(): bool
    {
        return app(CurrentContext::class)->isTaQuarantined();
    }

    public static function canAccess(array $parameters = []): bool
    {
        return static::canViewTillDetails();
    }

    public static function canViewTillDetails(): bool
    {
        $user = Auth::user();

        return $user !== null
            && $user->hasPermissionTo('pos_till_details.access')
            && $user->cachedPermissionNames()->contains('pos_till_details.access');
    }

    /** @return array<int, array<string, mixed>> */
    public function tills(): array
    {
        $sessions = $this->visibleOpenSessions();
        $day = $this->selectedDate ?? Carbon::today()->toDateString();
        $invoiceSummaries = $sessions->isEmpty()
            ? collect()
            : Invoice::query()
                ->whereIn('pos_session_id', $sessions->pluck('id'))
                ->whereDate('created_at', $day)
                ->selectRaw('pos_session_id, is_ta_invoice, COUNT(*) as invoice_count, COALESCE(SUM(net_total), 0) as invoiced_total, COALESCE(SUM(balance), 0) as outstanding_total')
                ->groupBy('pos_session_id', 'is_ta_invoice')
                ->get()
                ->groupBy('pos_session_id');

        // Get payment method breakdown for each session using transaction claims
        $paymentBreakdowns = $sessions->isEmpty()
            ? collect()
            : DB::table('invoices as i')
                ->join('transaction_claims as tc', 'tc.invoice_id', '=', 'i.id')
                ->join('transactions as t', 't.id', '=', 'tc.transaction_id')
                ->join('payment_methods as pm', 'pm.id', '=', 't.payment_method_id')
                ->leftJoin('card_machines as cm', 'cm.id', '=', 't.card_machine_id')
                ->whereIn('i.pos_session_id', $sessions->pluck('id'))
                ->whereDate('i.created_at', $day)
                ->whereNull('i.deleted_at')
                ->selectRaw('i.pos_session_id, i.is_ta_invoice, pm.code, COALESCE(cm.name, "No Machine") as card_machine, COALESCE(SUM(t.amount), 0) as amount')
                ->groupBy('i.pos_session_id', 'i.is_ta_invoice', 'pm.code', 'cm.name')
                ->get()
                ->groupBy('pos_session_id');

        $dailyCash = $sessions->isEmpty()
            ? collect()
            : DB::table('cash_movements')
                ->whereIn('pos_session_id', $sessions->pluck('id'))
                ->whereDate('created_at', $day)
                ->selectRaw("pos_session_id,
                    COALESCE(SUM(CASE WHEN source = 'sale' AND type = 'in' THEN amount ELSE 0 END), 0) as sales_cash,
                    COALESCE(SUM(CASE WHEN source = 'manual' AND type = 'in' THEN amount ELSE 0 END), 0) as cash_in,
                    COALESCE(SUM(CASE WHEN (source = 'manual' AND type = 'out') OR source = 'voucher' THEN amount ELSE 0 END), 0) as cash_out,
                    COALESCE(SUM(CASE WHEN type = 'cash_refund' OR source = 'refund' THEN amount ELSE 0 END), 0) as refunds")
                ->groupBy('pos_session_id')->get()->keyBy('pos_session_id');

        $sessionRows = $sessions->map(function (PosSession $session) use ($day, $invoiceSummaries, $paymentBreakdowns, $dailyCash): array {
            $cash = $dailyCash->get($session->id);
            $invoiceTotals = ['normal' => ['count' => 0, 'invoiced' => 0.0, 'outstanding' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'card_machines' => []], 'ta' => ['count' => 0, 'invoiced' => 0.0, 'outstanding' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'card_machines' => []]];

            foreach ($invoiceSummaries->get($session->id, collect()) as $row) {
                $type = (bool) $row->is_ta_invoice ? 'ta' : 'normal';
                $invoiceTotals[$type] = [
                    'count' => (int) $row->invoice_count,
                    'invoiced' => (float) $row->invoiced_total,
                    'outstanding' => (float) $row->outstanding_total,
                    'cash' => 0.0,
                    'card' => 0.0,
                    'card_machines' => [],
                ];
            }

            // Get payment breakdown for this session
            foreach ($paymentBreakdowns->get($session->id, collect()) as $row) {
                $type = (bool) $row->is_ta_invoice ? 'ta' : 'normal';
                if ($row->code === 'cash') {
                    $invoiceTotals[$type]['cash'] = (float) $row->amount;
                } elseif ($row->code === 'card') {
                    $invoiceTotals[$type]['card'] = (float) $row->amount;
                    // Track card machine breakdown
                    $invoiceTotals[$type]['card_machines'][] = [
                        'name' => $row->card_machine,
                        'amount' => (float) $row->amount,
                    ];
                }
            }

            $invoiceTotals['all'] = [
                'count' => $invoiceTotals['normal']['count'] + $invoiceTotals['ta']['count'],
                'invoiced' => $invoiceTotals['normal']['invoiced'] + $invoiceTotals['ta']['invoiced'],
                'outstanding' => $invoiceTotals['normal']['outstanding'] + $invoiceTotals['ta']['outstanding'],
                'cash' => $invoiceTotals['normal']['cash'] + $invoiceTotals['ta']['cash'],
                'card' => $invoiceTotals['normal']['card'] + $invoiceTotals['ta']['card'],
            ];

            return [
                'id' => $session->id,
                'till_id' => $session->till_id,
                'till' => $session->till->name,
                'branch' => $session->branch && ! $session->branch->trashed()
                    ? $session->branch->name
                    : null,
                'opened_by' => $session->openedBy?->name,
                'opened_at' => $session->opened_at?->format('d M Y H:i'),
                'opened_at_sort' => $session->opened_at?->toDateTimeString(),
                'opening_day' => $session->opened_at?->toDateString() === $day,
                'cashier_closed_at' => $session->cashier_closed_at?->format('d M Y H:i'),
                'closed_at' => $session->closed_at?->format('d M Y H:i'),
                'opening_balance' => ($session->opened_at?->toDateString() === $day || $session->inStatus(Status::SESSION_OPEN))
                    ? (float) $session->opening_balance
                    : 0.0,
                'sales_cash' => (float) ($cash->sales_cash ?? 0),
                'cash_in' => (float) ($cash->cash_in ?? 0),
                'cash_out' => (float) ($cash->cash_out ?? 0),
                'refunds' => (float) ($cash->refunds ?? 0),
                'expected' => round((float) ($cash->sales_cash ?? 0) + (float) ($cash->cash_in ?? 0) - (float) ($cash->cash_out ?? 0) - (float) ($cash->refunds ?? 0), 2),
                'invoice_totals' => $invoiceTotals,
            ];
        });

        // The dashboard represents physical tills. A till may have multiple
        // sessions in the selected day, but it must still render as one card.
        $cards = $sessionRows->groupBy('till_id')->map(function (Collection $rows): array {
            $latest = $rows->sortByDesc('opened_at_sort')->first();
            $first = $rows->sortBy('opened_at_sort')->first();
            $firstOpening = $rows->filter(fn (array $row): bool => $row['opening_day'] || ($row['closed_at'] === null && $row['cashier_closed_at'] === null))
                ->sortBy('opened_at_sort')->first();
            foreach (['sales_cash', 'cash_in', 'cash_out', 'refunds', 'expected'] as $field) {
                $latest[$field] = 0.0;
            }
            $totals = ['normal' => ['count' => 0, 'invoiced' => 0.0, 'outstanding' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'card_machines' => []], 'ta' => ['count' => 0, 'invoiced' => 0.0, 'outstanding' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'card_machines' => []]];

            foreach ($rows as $row) {
                foreach (['sales_cash', 'cash_in', 'cash_out', 'refunds', 'expected'] as $field) {
                    $latest[$field] = (float) ($latest[$field] ?? 0) + (float) ($row[$field] ?? 0);
                }
                foreach (['normal', 'ta'] as $kind) {
                    foreach (['count', 'invoiced', 'outstanding', 'cash', 'card'] as $field) {
                        $totals[$kind][$field] += $row['invoice_totals'][$kind][$field] ?? 0;
                    }
                    foreach ($row['invoice_totals'][$kind]['card_machines'] as $machine) {
                        $key = $machine['name'];
                        $totals[$kind]['card_machines'][$key] = ($totals[$kind]['card_machines'][$key] ?? 0) + $machine['amount'];
                    }
                }
            }

            foreach (['normal', 'ta'] as $kind) {
                $totals[$kind]['card_machines'] = collect($totals[$kind]['card_machines'])
                    ->map(fn (float $amount, string $name): array => ['name' => $name, 'amount' => $amount])
                    ->values()->all();
            }
            $totals['all'] = [
                'count' => $totals['normal']['count'] + $totals['ta']['count'],
                'invoiced' => $totals['normal']['invoiced'] + $totals['ta']['invoiced'],
                'outstanding' => $totals['normal']['outstanding'] + $totals['ta']['outstanding'],
                'cash' => $totals['normal']['cash'] + $totals['ta']['cash'],
                'card' => $totals['normal']['card'] + $totals['ta']['card'],
            ];

            $latest['print_session_id'] = $latest['id'];
            $latest['id'] = $latest['till_id'];
            $latest['opening_balance'] = (float) ($firstOpening['opening_balance'] ?? 0);
            $latest['expected'] = round(
                $latest['opening_balance'] + $latest['sales_cash'] + $latest['cash_in'] - $latest['cash_out'] - $latest['refunds'],
                2,
            );
            $latest['opened_at'] = $first['opened_at'];
            $latest['opened_by'] = $first['opened_by'];
            unset($latest['opened_at_sort']);
            unset($latest['opening_day']);
            $latest['invoice_totals'] = $totals;

            return $latest;
        })->keyBy('till_id');

        $tillQuery = Till::query()->where('is_active', true)->orderBy('name');
        app(CurrentContext::class)->restrictToAccessibleTills($tillQuery, 'tills.id');

        return $tillQuery->get()->map(function (Till $till) use ($cards): array {
            return $cards->get($till->id) ?? [
                'id' => $till->id,
                'till_id' => $till->id,
                'till' => $till->name,
                'branch' => $till->branch?->name,
                'opened_by' => null,
                'opened_at' => null,
                'cashier_closed_at' => null,
                'closed_at' => null,
                'opening_balance' => 0.0,
                'sales_cash' => 0.0,
                'cash_in' => 0.0,
                'cash_out' => 0.0,
                'refunds' => 0.0,
                'expected' => 0.0,
                'print_session_id' => null,
                'invoice_totals' => [
                    'normal' => ['count' => 0, 'invoiced' => 0.0, 'outstanding' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'card_machines' => []],
                    'ta' => ['count' => 0, 'invoiced' => 0.0, 'outstanding' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'card_machines' => []],
                    'all' => ['count' => 0, 'invoiced' => 0.0, 'outstanding' => 0.0, 'cash' => 0.0, 'card' => 0.0],
                ],
            ];
        })->values()->all();
    }

    public function invoiceSummary(): array
    {
        $empty = ['count' => 0, 'invoiced' => 0.0, 'outstanding' => 0.0];

        // Page totals include only invoices created during the selected day,
        // regardless of when the till session began.
        $sessionIds = $this->visibleOpenSessions()->pluck('id');
        if ($sessionIds->isEmpty()) {
            return ['all' => $empty, 'normal' => $empty, 'ta' => $empty];
        }

        $query = Invoice::query()
            ->whereIn('pos_session_id', $sessionIds)
            ->whereDate('created_at', $this->selectedDate ?? Carbon::today()->toDateString());

        $tenantId = app(CurrentContext::class)->tenantId();
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $summarize = static function ($invoices): array {
            // Get invoice IDs first before aggregation
            $invoiceIds = $invoices->pluck('id');

            $summary = $invoices
                ->selectRaw('COUNT(*) as invoice_count, COALESCE(SUM(net_total), 0) as invoiced_total, COALESCE(SUM(balance), 0) as outstanding_total')
                ->first();

            // Get transaction claims for cash/card breakdown
            $transactionClaims = TransactionClaim::query()
                ->whereIn('invoice_id', $invoiceIds)
                ->with('transaction.paymentMethod', 'transaction.cardMachine')
                ->get();

            $cashPaymentMethod = PaymentMethod::where('code', 'cash')->first();
            $cashPaymentMethodId = $cashPaymentMethod ? $cashPaymentMethod->id : null;

            $cash = $transactionClaims->sum(function ($claim) use ($cashPaymentMethodId) {
                return $claim->transaction && $claim->transaction->payment_method_id === $cashPaymentMethodId ? $claim->transaction->amount : 0;
            });

            $card = $transactionClaims->sum(function ($claim) use ($cashPaymentMethodId) {
                return $claim->transaction && $claim->transaction->payment_method_id !== $cashPaymentMethodId ? $claim->transaction->amount : 0;
            });

            // Get card machine breakdown
            $cardMachines = $transactionClaims->filter(fn ($c) => $c->transaction !== null && $c->transaction->card_machine_id !== null)
                ->groupBy('transaction.card_machine_id')
                ->map(function ($group) {
                    $first = $group->first();
                    $machine = $first->transaction->cardMachine;

                    return [
                        'name' => $machine?->name ?? 'Unknown',
                        'amount' => $group->sum(fn ($c) => $c->transaction->amount),
                    ];
                })->values()->all();

            return [
                'count' => (int) $summary->invoice_count,
                'invoiced' => (float) $summary->invoiced_total,
                'outstanding' => (float) $summary->outstanding_total,
                'cash' => $cash,
                'card' => $card,
                'card_machines' => $cardMachines,
                'cash_by_till' => [],
            ];
        };

        return [
            'all' => $summarize(clone $query),
            'normal' => $summarize((clone $query)->where('is_ta_invoice', false)),
            'ta' => $summarize((clone $query)->where('is_ta_invoice', true)),
        ];
    }

    /** @return Collection<int, PosSession> */
    protected function visibleOpenSessions(): Collection
    {
        $query = PosSession::query()
            ->with(['till:id,name,deleted_at', 'branch:id,name,deleted_at', 'openedBy:id,name'])
            ->orderBy('till_id');

        // Include the session that owns today's activity, even when it opened
        // before midnight. The card aggregates activity by date below.
        $day = $this->selectedDate ?? Carbon::today()->toDateString();
        $query->where(function ($visible) use ($day): void {
            $visible->where(function ($activity) use ($day): void {
                $activity->whereDate('opened_at', $day)
                    ->orWhereHas('invoices', fn ($invoices) => $invoices->whereDate('created_at', $day))
                    ->orWhereHas('cashMovements', fn ($movements) => $movements->whereDate('created_at', $day));
            });

            if ($this->selectedDate === null) {
                $visible->orWhere(fn ($open) => $open->inStatus(Status::SESSION_OPEN));
            }
        });

        app(CurrentContext::class)->restrictToAccessibleTills($query, 'pos_sessions.till_id');

        return $query->get()
            ->filter(fn (PosSession $session): bool => $session->till !== null && ! $session->till->trashed())
            ->values();
    }

    protected function canClose(): bool
    {
        return Auth::user()?->hasPermissionTo('pos_till_details.close') ?? false;
    }

    #[Renderless]
    public function printActualReport(int $sessionId): array
    {
        $session = PosSession::query()->whereKey($sessionId);
        app(CurrentContext::class)->restrictToAccessibleTills($session, 'pos_sessions.till_id');
        $session = $session->first();

        if (! $session) {
            return ['ok' => false, 'errors' => ['Till not found.']];
        }

        $session->loadMissing(['till.branch', 'openedBy', 'closedBy']);
        $tenant = app(CurrentContext::class)->tenant();
        $reportDate = $this->selectedDate ? Carbon::parse($this->selectedDate)->format('d M Y') : $session->opened_at?->format('d M Y');
        $this->actualReportHtml = view('pos.print.session-close-80', [
            'session' => $session,
            'business' => InvoiceBusiness::forTenant($tenant),
            'reconciliation' => app(PosSessionService::class)->reconciliation($session),
            'currencySymbol' => app(CurrentContext::class)->currencySymbol(),
            'showExtendedCloseReport' => (bool) ($tenant?->settingsRow?->pos_show_extended_close_report ?? false),
            'reportDate' => $reportDate,
        ])->render();

        return ['ok' => true];
    }

    #[Renderless]
    public function doPrintActual(): void
    {
        $this->js('
            const frame = document.createElement("iframe");
            frame.style.cssText = "position:fixed;left:-10000px;width:80mm;height:100mm";
            document.body.appendChild(frame);
            frame.contentDocument.open();
            frame.contentDocument.write('.json_encode($this->actualReportHtml, JSON_HEX_TAG | JSON_HEX_AMP).');
            frame.contentDocument.close();
            frame.contentWindow.focus();
            frame.contentWindow.print();
            setTimeout(() => frame.remove(), 1000);
        ');
    }

    #[Renderless]
    public function printTaReport(int $sessionId): array
    {
        $session = PosSession::query()->whereKey($sessionId);
        app(CurrentContext::class)->restrictToAccessibleTills($session, 'pos_sessions.till_id');
        $session = $session->first();

        if (! $session) {
            return ['ok' => false, 'errors' => ['Till not found.']];
        }

        $session->loadMissing(['till.branch', 'openedBy', 'closedBy']);

        // Get the full reconciliation from PosSessionService (same as actual report)
        $reconciliation = app(PosSessionService::class)->reconciliation($session);

        // Filter reconciliation to only include actual (non-TA) invoice values
        $query = Invoice::query()
            ->where('pos_session_id', $session->id)
            ->where('is_ta_invoice', false)
            ->with(['items']);

        $actualInvoices = $query->latest('id')->get();

        // Get transaction claims for actual invoices
        $invoiceIds = $actualInvoices->pluck('id');
        $transactionClaims = TransactionClaim::query()
            ->whereIn('invoice_id', $invoiceIds)
            ->with('transaction.paymentMethod', 'transaction.cardMachine')
            ->get();

        // Calculate actual-specific values
        $totalSales = $actualInvoices->sum('net_total');
        $totalPaid = $actualInvoices->sum('paid_amount');
        $totalBalance = $actualInvoices->sum('balance');

        // Calculate item discount from actual invoice items
        $itemDiscount = $actualInvoices->sum(function ($invoice) {
            return $invoice->items->sum('discount_value');
        });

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

        // Filter payment methods to only actual-related
        $actualPaymentMethodIds = $transactionClaims->pluck('transaction.payment_method_id')->unique()->toArray();
        $paymentMethods = collect($reconciliation['payment_methods'] ?? [])
            ->filter(fn ($m) => in_array($m['id'] ?? null, $actualPaymentMethodIds))
            ->values()
            ->all();

        // Update reconciliation with actual-specific values
        $reconciliation['total_sales'] = $totalSales;
        $reconciliation['sales_cash'] = $cashSales;
        $reconciliation['sales_card'] = $cardSales;
        $reconciliation['total_paid'] = $totalPaid;
        $reconciliation['total_balance'] = $totalBalance;
        $reconciliation['payment_methods'] = $paymentMethods;
        $reconciliation['gross_sales'] = $totalSales;
        $reconciliation['item_discount'] = $itemDiscount;
        $reconciliation['cash_bill_count'] = $actualInvoices->count();
        $reconciliation['card_machines'] = [];

        $tenant = app(CurrentContext::class)->tenant();
        $reportDate = $this->selectedDate ? Carbon::parse($this->selectedDate)->format('d M Y') : $session->opened_at?->format('d M Y');
        $this->taReportHtml = view('pos.print.session-close-80', [
            'session' => $session,
            'business' => InvoiceBusiness::forTenant($tenant),
            'reconciliation' => $reconciliation,
            'currencySymbol' => app(CurrentContext::class)->currencySymbol(),
            'showExtendedCloseReport' => true,
            'isOpen' => true,
            'reportTitle' => 'DAILY ACTUAL REPORT',
            'reportDate' => $reportDate,
        ])->render();

        return ['ok' => true];
    }

    #[Renderless]
    public function doPrintTa(): void
    {
        $this->js('
            const frame = document.createElement("iframe");
            frame.style.cssText = "position:fixed;left:-10000px;width:80mm;height:100mm";
            document.body.appendChild(frame);
            frame.contentDocument.open();
            frame.contentDocument.write('.json_encode($this->taReportHtml, JSON_HEX_TAG | JSON_HEX_AMP).');
            frame.contentDocument.close();
            frame.contentWindow.focus();
            frame.contentWindow.print();
            setTimeout(() => frame.remove(), 1000);
        ');
    }

    #[Renderless]
    public function printDailyActualReport(): void
    {
        $tenant = app(CurrentContext::class)->tenant();
        $date = $this->selectedDate ? Carbon::parse($this->selectedDate) : Carbon::today();

        $sessions = $this->visibleOpenSessions();
        $openingBalance = $this->openingBalanceForDay($sessions, $date);

        // Match the till cards: invoices posted on this calendar date.
        $invoices = Invoice::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('pos_session_id', $sessions->pluck('id'))
            ->whereDate('created_at', $date)
            ->with(['items', 'orderStatus'])
            ->get();

        // Calculate daily reconciliation from invoices directly
        $totalSales = $invoices->sum('net_total');
        $totalPaid = $invoices->sum('paid_amount');
        $totalBalance = $invoices->sum('balance');

        // Calculate item discount from invoice items
        $itemDiscount = $invoices->sum(function ($invoice) {
            return $invoice->items->sum('discount_value');
        });

        // Get transaction claims for invoices
        $invoiceIds = $invoices->pluck('id');
        $transactionClaims = TransactionClaim::query()
            ->whereIn('invoice_id', $invoiceIds)
            ->with('transaction.paymentMethod')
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

        // Build reconciliation array
        $dailyReconciliation = [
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
            'cash_bill_count' => $invoices->count(),
        ];

        $cashTotals = $this->dailyCashTotals($sessions, $date);
        foreach (['cash_in', 'cash_out', 'voucher_payouts', 'refunds', 'expected_balance'] as $field) {
            $dailyReconciliation[$field] = $field === 'expected_balance'
                ? round($openingBalance + $cashTotals[$field], 2)
                : $cashTotals[$field];
        }

        // Create a mock session for the report
        $mockSession = new PosSession;
        $mockSession->id = 0;
        $mockSession->opened_at = $date->startOfDay();
        $mockSession->closed_at = null;
        $mockSession->opening_balance = $openingBalance;
        $mockSession->till = null;
        $mockSession->openedBy = null;

        $this->actualReportHtml = view('pos.print.session-close-80', [
            'session' => $mockSession,
            'business' => InvoiceBusiness::forTenant($tenant),
            'reconciliation' => $dailyReconciliation,
            'currencySymbol' => app(CurrentContext::class)->currencySymbol(),
            'showExtendedCloseReport' => (bool) ($tenant?->settingsRow?->pos_show_extended_close_report ?? false),
            'reportTitle' => 'DAILY ACTUAL REPORT',
            'showTillInfo' => false,
            'reportDate' => $date->format('d M Y'),
        ])->render();
    }

    #[Renderless]
    public function printDailyTaReport(): void
    {
        $tenant = app(CurrentContext::class)->tenant();
        $date = $this->selectedDate ? Carbon::parse($this->selectedDate) : Carbon::today();

        $sessions = $this->visibleOpenSessions();
        $openingBalance = $this->openingBalanceForDay($sessions, $date);

        // Get all non-TA (actual) invoices for the selected date
        $actualInvoices = Invoice::query()
            ->where('tenant_id', $tenant->id)
            ->where('is_ta_invoice', false)
            ->whereIn('pos_session_id', $sessions->pluck('id'))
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

        // Get payment method breakdown - build from transaction claims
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
            'card_machines' => $cardMachines,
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
            'card_machines' => [],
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

        $cashTotals = $this->dailyCashTotals($sessions, $date);
        foreach (['cash_in', 'cash_out', 'voucher_payouts', 'refunds', 'expected_balance'] as $field) {
            $actualReconciliation[$field] = $field === 'expected_balance'
                ? round($openingBalance + $cashTotals[$field], 2)
                : $cashTotals[$field];
        }

        // Create a mock session for the report
        $mockSession = new PosSession;
        $mockSession->id = 0;
        $mockSession->opened_at = $date->startOfDay();
        $mockSession->closed_at = null;
        $mockSession->opening_balance = $openingBalance;
        $mockSession->till = null;
        $mockSession->openedBy = null;

        $this->taReportHtml = view('pos.print.session-close-80', [
            'session' => $mockSession,
            'business' => InvoiceBusiness::forTenant($tenant),
            'reconciliation' => $actualReconciliation,
            'currencySymbol' => app(CurrentContext::class)->currencySymbol(),
            'showExtendedCloseReport' => true,
            'isOpen' => true,
            'reportTitle' => 'DAILY ACTUAL REPORT',
            'showTillInfo' => false,
            'reportDate' => $date->format('d M Y'),
        ])->render();
    }

    public function calculateArchiveDifferences(): void
    {
        $tenant = app(CurrentContext::class)->tenant();
        $date = $this->selectedDate ? Carbon::parse($this->selectedDate) : Carbon::today();

        // Get all invoices for the selected date, grouped by till
        $sessionIds = $this->visibleOpenSessions()->pluck('id');

        $invoices = Invoice::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('pos_session_id', $sessionIds)
            ->whereDate('created_at', $date)
            ->whereNull('deleted_at')
            ->with('posSession.till')
            ->get();

        $tillData = [];
        $overallNormalCash = 0;
        $overallTaCash = 0;

        foreach ($invoices as $invoice) {
            $tillId = $invoice->posSession?->till_id;
            $tillName = $invoice->posSession?->till?->name ?? 'Unknown';

            if (! isset($tillData[$tillId])) {
                $tillData[$tillId] = [
                    'till_name' => $tillName,
                    'till_id' => $tillId,
                    'normal_cash' => 0,
                    'ta_cash' => 0,
                ];
            }

            if ($invoice->is_ta_invoice) {
                $tillData[$tillId]['ta_cash'] += $invoice->paid_amount;
                $overallTaCash += $invoice->paid_amount;
            } else {
                $tillData[$tillId]['normal_cash'] += $invoice->paid_amount;
                $overallNormalCash += $invoice->paid_amount;
            }
        }

        // Calculate differences for each till
        $differences = [];
        foreach ($tillData as $tillId => $data) {
            $differences[] = [
                'till_name' => $data['till_name'],
                'till_id' => $data['till_id'],
                'normal_cash' => $data['normal_cash'],
                'ta_cash' => $data['ta_cash'],
                'difference' => $data['normal_cash'] - $data['ta_cash'],
            ];
        }

        $this->archiveDifferences = [
            'tills' => $differences,
            'overall_normal_cash' => $overallNormalCash,
            'overall_ta_cash' => $overallTaCash,
            'overall_difference' => $overallNormalCash - $overallTaCash,
        ];
    }

    /** Day-reset drawer movement totals across all sessions for each till. */
    protected function openingBalanceForDay(Collection $sessions, Carbon $date): float
    {
        return (float) $sessions
            ->filter(fn (PosSession $session): bool => $session->opened_at?->toDateString() === $date->toDateString())
            ->sortBy('opened_at')
            ->unique('till_id')
            ->sum(fn (PosSession $session): float => (float) $session->opening_balance);
    }

    protected function dailyCashTotals(Collection $sessions, Carbon $date): array
    {
        $row = DB::table('cash_movements')
            ->whereIn('pos_session_id', $sessions->pluck('id'))
            ->whereDate('created_at', $date)
            ->selectRaw("COALESCE(SUM(CASE WHEN source = 'sale' AND type = 'in' THEN amount ELSE 0 END), 0) as sales_cash,
                COALESCE(SUM(CASE WHEN source = 'manual' AND type = 'in' THEN amount ELSE 0 END), 0) as cash_in,
                COALESCE(SUM(CASE WHEN (source = 'manual' AND type = 'out') OR source = 'voucher' THEN amount ELSE 0 END), 0) as cash_out,
                COALESCE(SUM(CASE WHEN type = 'cash_refund' OR source = 'refund' THEN amount ELSE 0 END), 0) as refunds")
            ->first();

        $sales = (float) ($row->sales_cash ?? 0);
        $cashIn = (float) ($row->cash_in ?? 0);
        $cashOut = (float) ($row->cash_out ?? 0);
        $refunds = (float) ($row->refunds ?? 0);

        return [
            'sales_cash' => $sales,
            'cash_in' => $cashIn,
            'cash_out' => $cashOut,
            'refunds' => $refunds,
            'voucher_payouts' => 0.0,
            'expected_balance' => round($sales + $cashIn - $cashOut - $refunds, 2),
        ];
    }

    public function mount(): void
    {
        $this->calculateArchiveDifferences();
    }

    protected function needsTillManagementApproval(): bool
    {
        return app(ApprovalPasswords::class)->asks(ApprovalPasswords::POS_TILL_MANAGEMENT);
    }

    public function taCapProgress(): array
    {
        $tenantId = app(CurrentContext::class)->tenantId();

        if (! $tenantId) {
            return [
                'cap' => 0,
                'normal_sales' => 0,
                'percentage' => 0,
                'exceeded' => false,
                'exceeded_amount' => 0,
            ];
        }

        $tenant = Tenant::find($tenantId);

        if (! $tenant || ! $tenant->is_ta_enabled || $tenant->isTaQuarantined()) {
            return [
                'cap' => 0,
                'normal_sales' => 0,
                'percentage' => 0,
                'exceeded' => false,
                'exceeded_amount' => 0,
            ];
        }

        $dayOfWeek = strtolower(Carbon::now()->format('l'));
        $thresholds = $tenant->ta_daily_thresholds ?? [];
        $cap = (float) ($thresholds[$dayOfWeek] ?? 0);

        if ($cap <= 0) {
            return [
                'cap' => 0,
                'normal_sales' => 0,
                'percentage' => 0,
                'exceeded' => false,
                'exceeded_amount' => 0,
            ];
        }

        $normalSales = Invoice::query()
            ->where('tenant_id', $tenantId)
            ->whereDate('created_at', Carbon::today())
            ->where('is_ta_invoice', false)
            ->whereDoesntHave('orderStatus', fn ($q) => $q->whereIn('code', ['cancelled', 'void']))
            ->sum('net_total');

        $percentage = $cap > 0 ? ($normalSales / $cap) * 100 : 0;
        $exceeded = $normalSales > $cap;
        $exceededAmount = max(0, $normalSales - $cap);

        return [
            'cap' => $cap,
            'normal_sales' => $normalSales,
            'percentage' => min(100, $percentage),
            'exceeded' => $exceeded,
            'exceeded_amount' => $exceededAmount,
        ];
    }

    public function closeTillAction(): Action
    {
        return Action::make('closeTill')
            ->label('Close till')
            ->icon(Heroicon::OutlinedLockClosed)
            ->color('danger')
            ->visible(fn (): bool => $this->canClose())
            ->modalHeading('Close Till Session')
            ->modalDescription(null)
            ->modalSubmitActionLabel('Confirm & Close Till')
            ->schema(function (array $arguments): array {
                $session = PosSession::query()->whereKey($arguments['session'] ?? 0);
                app(CurrentContext::class)->restrictToAccessibleTills($session, 'pos_sessions.till_id');
                $session = $session->first();
                $expected = $session ? app(CashMovementService::class)->expectedBalance($session) : 0.0;
                $variance = function (Get $get) use ($expected): float {
                    $counted = $get('closing_balance');

                    return $counted === null || $counted === '' ? 0.0 : round((float) $counted - $expected, 2);
                };

                return [
                    TextInput::make('till_management_password')
                        ->label('Till management approval password')
                        ->password()
                        ->revealable()
                        ->autocomplete('new-password')
                        ->inputMode('numeric')
                        ->maxLength(ApprovalPasswords::MAX_LENGTH)
                        ->required(fn (): bool => $this->needsTillManagementApproval())
                        ->rule('regex:/^\\d{4}$/')
                        ->visible(fn (): bool => $this->needsTillManagementApproval())
                        ->helperText('A Till management password assigned to this till is required to close it.'),
                    View::make('filament.pages.till-close-summary')->viewData([
                        'reconciliation' => $session ? app(PosSessionService::class)->reconciliation($session) : null,
                        'currencySymbol' => app(CurrentContext::class)->currencySymbol(),
                    ]),
                    TextInput::make('closing_balance')
                        ->label('Counted cash (Actual in drawer)')
                        ->placeholder('Leave blank to use expected balance')
                        ->numeric()->minValue(0)->maxValue(99999999.99)
                        ->live(debounce: 500)
                        ->autofocus(),
                    Select::make('reason')
                        ->label('Reason for the variance (required)')
                        ->options(ReasonOptions::tillVariance())
                        ->placeholder('Select a reason…')
                        ->visible(fn (Get $get): bool => $variance($get) !== 0.0),
                    Textarea::make('note')
                        ->label('Note (optional)')
                        ->rows(2)
                        ->placeholder("Why doesn't the counted cash match the expected balance?")
                        ->visible(fn (Get $get): bool => $variance($get) !== 0.0),
                ];
            })
            ->action(function (array $data, array $arguments): void {
                if (! $this->canClose()) {
                    abort(403);
                }

                $session = PosSession::query()
                    ->inStatus(Status::SESSION_OPEN)
                    ->whereKey($arguments['session'] ?? 0);
                app(CurrentContext::class)->restrictToAccessibleTills($session, 'pos_sessions.till_id');
                $session = $session->first();

                if (! $session) {
                    Notification::make()->title('This till is already closed.')->warning()->send();

                    return;
                }

                $approvals = app(ApprovalPasswords::class);
                $purpose = ApprovalPasswords::POS_TILL_MANAGEMENT;
                if ($approvals->asks($purpose)) {
                    try {
                        $approver = $approvals->approverFor($purpose, (string) ($data['till_management_password'] ?? ''), (int) $session->till_id);
                    } catch (RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    if (! $approver) {
                        Notification::make()->title('Enter a valid 4-digit Till management password assigned to this till.')->danger()->send();

                        return;
                    }

                    $approvals->markUsed($approver);
                    AuditLog::record('approval_password.used', null, $approvals->auditContext($approver) + [
                        'purpose' => ApprovalPasswords::purposeLabel($purpose),
                        'till_id' => (int) $session->till_id,
                    ]);
                }

                $processor = app(QueuedSaleProcessor::class);
                $processor->releaseStale($session->id);
                QueuedSale::query()
                    ->where('pos_session_id', $session->id)
                    ->where('status', QueuedSale::RECEIVED)
                    ->orderBy('id')
                    ->get()
                    ->each(fn ($sale) => $processor->process($sale));
                app(QueuedSaleAutoResolver::class)->settleSession((int) $session->id);

                try {
                    DB::transaction(fn () => app(PosSessionService::class)->close(
                        $session,
                        isset($data['closing_balance']) && $data['closing_balance'] !== '' ? (float) $data['closing_balance'] : null,
                        $data['note'] ?? null,
                        $data['reason'] ?? null,
                    ));
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                $session->loadMissing(['till.branch', 'openedBy', 'closedBy']);
                $tenant = app(CurrentContext::class)->tenant();
                $this->closeReceiptHtml = view('pos.print.session-close-80', [
                    'session' => $session,
                    'business' => InvoiceBusiness::forTenant($tenant),
                    'reconciliation' => app(PosSessionService::class)->reconciliation($session),
                    'currencySymbol' => app(CurrentContext::class)->currencySymbol(),
                    'showExtendedCloseReport' => (bool) ($tenant?->settingsRow?->pos_show_extended_close_report ?? false),
                ])->render();

                Notification::make()->title('Till closed.')->success()->send();
            });
    }
}
