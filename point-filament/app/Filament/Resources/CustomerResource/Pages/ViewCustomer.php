<?php

namespace App\Filament\Resources\CustomerResource\Pages;

use App\Filament\Actions\AdjustLoyaltyPointsAction;
use App\Filament\Resources\CustomerResource;
use App\Filament\Support\StatusLookup;
use App\Models\Customers\Customer;
use App\Models\Lookups\Status;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use App\Models\Loyalty\LoyaltyPointTransaction;
use App\Models\Returns\CreditNote;
use App\Models\Returns\ReturnDoc;
use App\Models\Sales\Invoice;
use App\Models\Sales\Transaction;
use App\Services\CurrentContext;
use App\Services\LoyaltyService;
use App\Services\PosSettings;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ViewCustomer extends ViewRecord
{
    protected static string $resource = CustomerResource::class;

    protected string $view = 'filament.resources.customer-resource.pages.view-customer';

    public function getTitle(): string|Htmlable
    {
        return 'Customer details';
    }

    protected function getHeaderActions(): array
    {
        return [
            AdjustLoyaltyPointsAction::make()->customer($this->record),
        ];
    }

    protected function getViewData(): array
    {
        return [
            ...parent::getViewData(),
            'vm' => static::viewModel($this->record),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function viewModel(Customer $customer): array
    {
        $currency = app(CurrentContext::class)->currencyCode();
        $formatMoney = fn ($value): string => $currency.' '.number_format((float) $value, 2);
        $formatDate = fn ($value): ?string => $value ? Carbon::parse($value)->format('d M Y') : null;

        $summary = static::summaryFor($customer);
        $limit = (float) $customer->credit_limit;
        $hasLimit = $customer->allow_credit && $limit > 0;
        $usage = $hasLimit ? (int) round($summary['outstanding_balance'] / $limit * 100) : null;
        $collection = $summary['total_invoiced'] > 0
            ? (int) round($summary['total_paid'] / $summary['total_invoiced'] * 100)
            : null;

        $invoices = Invoice::where('customer_id', $customer->id)
            ->with('paymentStatus:id,code,name')
            ->latest()
            ->limit(100)
            ->get();
        $unpaidCount = Invoice::where('customer_id', $customer->id)
            ->where('balance', '>', 0)
            ->count();

        $loyaltyEnabled = app(PosSettings::class)->loyaltyEnabled();
        $loyaltyBalance = $loyaltyEnabled
            ? CustomerLoyaltyBalance::with('tier')->where('customer_id', $customer->id)->first()
            : null;

        $timelineRows = collect(static::timelineFor($customer))
            ->map(function (array $row) use ($formatMoney): array {
                [$icon, $tone] = match ($row['type']) {
                    'invoice' => ['heroicon-o-document-text', 'primary'],
                    'payment' => ['heroicon-o-banknotes', 'success'],
                    'return' => ['heroicon-o-arrow-uturn-left', 'warning'],
                    'credit_note' => ['heroicon-o-receipt-refund', 'info'],
                    default => ['heroicon-o-clock', 'gray'],
                };

                return $row + [
                    'icon' => $icon,
                    'tone' => $tone,
                    'amount_fmt' => $formatMoney($row['amount']),
                    'month' => $row['date'] ? Carbon::parse($row['date'])->format('F Y') : 'Undated',
                ];
            });
        $timelineCount = $timelineRows->count();
        $timeline = $timelineRows->groupBy('month');

        return [
            'currency' => $currency,
            'customer' => [
                'name' => $customer->business_name,
                'initials' => collect(preg_split('/\s+/', trim((string) $customer->business_name)))
                    ->filter()
                    ->take(2)
                    ->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))
                    ->implode('') ?: '?',
                'active' => (bool) $customer->is_active,
                'allow_credit' => (bool) $customer->allow_credit,
                'phone' => $customer->phone,
                'email' => $customer->email,
                'nic' => $customer->nic,
                'city' => $customer->city?->name,
                'assigned' => $customer->assignedUser?->name,
            ],
            'kpi' => [
                'outstanding' => $formatMoney($summary['outstanding_balance']),
                'outstanding_raw' => $summary['outstanding_balance'],
                'unpaid_count' => $unpaidCount,
                'invoiced' => $formatMoney($summary['total_invoiced']),
                'orders' => $summary['total_orders'],
                'paid' => $formatMoney($summary['total_paid']),
                'collection' => $collection,
                'available' => ! $customer->allow_credit
                    ? 'Not allowed'
                    : (! $hasLimit ? 'Unlimited' : $formatMoney(max(0, $limit - $summary['outstanding_balance']))),
            ],
            'credit' => [
                'allowed' => (bool) $customer->allow_credit,
                'limit' => $hasLimit ? $formatMoney($limit) : null,
                'usage' => $usage,
                'delay' => $summary['avg_payment_delay_days'],
                'returns' => $formatMoney($summary['total_returns']),
                'credit_notes' => $formatMoney($summary['credit_notes']),
                'credit_balance' => $formatMoney($summary['credit_balance']),
            ],
            'loyalty' => $loyaltyEnabled ? [
                'tier' => $loyaltyBalance?->tier?->name,
                'points' => number_format((float) ($loyaltyBalance?->points_balance ?? 0), 2),
                'lifetime' => number_format((float) ($loyaltyBalance?->lifetime_points ?? 0), 2),
                'expiring' => (float) app(LoyaltyService::class)->expiringWithin($customer, 30),
                'store_credit' => $formatMoney($customer->creditBalance?->balance ?? 0),
            ] : null,
            'timeline' => $timeline,
            'timeline_count' => $timelineCount,
            'invoices' => $invoices->map(fn (Invoice $invoice): array => [
                'number' => $invoice->invoice_number,
                'date' => $formatDate($invoice->created_at),
                'total' => $formatMoney($invoice->net_total),
                'paid' => $formatMoney($invoice->paid_amount),
                'balance' => $formatMoney($invoice->balance),
                'owing' => (float) $invoice->balance > 0,
                'status' => $invoice->paymentStatus?->name ?? '—',
                'color' => StatusLookup::colorOf(Status::CTX_INVOICE_PAYMENT, $invoice->paymentStatus?->code ?? ''),
            ])->all(),
            'payments' => Transaction::where('customer_id', $customer->id)
                ->with(['method:id,name', 'status:id,code,name'])
                ->latest('taken_on')
                ->limit(100)
                ->get()
                ->map(fn (Transaction $transaction): array => [
                    'number' => $transaction->transaction_number,
                    'date' => $formatDate($transaction->taken_on),
                    'amount' => $formatMoney($transaction->amount),
                    'used' => $formatMoney($transaction->used_amount),
                    'method' => $transaction->method?->name,
                    'status' => $transaction->status?->name ?? '—',
                    'color' => StatusLookup::colorOf(Status::CTX_TRANSACTION, $transaction->status?->code ?? ''),
                ])
                ->all(),
            'returns' => ReturnDoc::where('customer_id', $customer->id)
                ->with('status:id,code,name')
                ->latest()
                ->limit(100)
                ->get()
                ->map(fn (ReturnDoc $return): array => [
                    'number' => $return->return_number,
                    'date' => $formatDate($return->created_at),
                    'total' => $formatMoney($return->total),
                    'status' => $return->status?->name ?? '—',
                    'color' => StatusLookup::colorOf(Status::CTX_RETURN, $return->status?->code ?? ''),
                ])
                ->all(),
            'credit_notes' => CreditNote::where('customer_id', $customer->id)
                ->with('status:id,code,name')
                ->orderByDesc('issued_at')
                ->limit(100)
                ->get()
                ->map(fn (CreditNote $note): array => [
                    'number' => $note->cn_number,
                    'amount' => $formatMoney($note->amount),
                    'issued' => $formatDate($note->issued_at),
                    'claimed' => $formatDate($note->claimed_at),
                    'status' => $note->status?->name ?? '—',
                    'color' => StatusLookup::colorOf(Status::CTX_CREDIT_NOTE, $note->status?->code ?? ''),
                ])
                ->all(),
            'loyalty_txns' => $loyaltyEnabled
                ? LoyaltyPointTransaction::where('customer_id', $customer->id)
                    ->with('type:id,code,name')
                    ->orderByDesc('created_at')
                    ->limit(100)
                    ->get()
                    ->map(fn (LoyaltyPointTransaction $transaction): array => [
                        'date' => $formatDate($transaction->created_at),
                        'type' => $transaction->type?->name ?? 'Unknown',
                        'color' => match ($transaction->type?->code) {
                            'earn' => 'success',
                            'redeem' => 'warning',
                            'expire', 'clawback' => 'danger',
                            'adjust' => 'info',
                            default => 'gray',
                        },
                        'points' => (float) $transaction->points,
                        'balance_after' => number_format((float) $transaction->balance_after, 2),
                        'expires' => $formatDate($transaction->expires_at),
                        'description' => $transaction->description,
                    ])
                    ->all()
                : [],
        ];
    }

    /**
     * @return array<string, float|int|null>
     */
    public static function summaryFor(Customer $customer): array
    {
        static $cache = [];

        if (isset($cache[$customer->id])) {
            return $cache[$customer->id];
        }

        $invoiceSummary = Invoice::where('customer_id', $customer->id)
            ->selectRaw('COUNT(*) as total_count, SUM(net_total) as total_invoiced, SUM(paid_amount) as total_paid, SUM(balance) as total_outstanding')
            ->first();

        $returnTotal = ReturnDoc::where('customer_id', $customer->id)->sum('total');

        $creditNoteTotal = CreditNote::where('customer_id', $customer->id)
            ->whereNull('deleted_at')
            ->sum('amount');

        $delays = DB::table('invoices')
            ->where('invoices.customer_id', $customer->id)
            ->whereNotNull('paid_amount')
            ->where('paid_amount', '>', 0)
            ->join('transaction_claims', 'invoices.id', '=', 'transaction_claims.invoice_id')
            ->join('transactions', 'transaction_claims.transaction_id', '=', 'transactions.id')
            ->select('invoices.created_at as invoiced_at', 'transactions.taken_on as paid_at')
            ->get();

        $averageDelay = $delays->isEmpty()
            ? null
            : $delays->avg(fn ($row) => (strtotime($row->paid_at) - strtotime($row->invoiced_at)) / 86400);

        return $cache[$customer->id] = [
            'outstanding_balance' => (float) ($invoiceSummary->total_outstanding ?? 0),
            'total_orders' => (int) ($invoiceSummary->total_count ?? 0),
            'total_invoiced' => (float) ($invoiceSummary->total_invoiced ?? 0),
            'total_paid' => (float) ($invoiceSummary->total_paid ?? 0),
            'total_returns' => (float) $returnTotal,
            'credit_notes' => (float) $creditNoteTotal,
            'credit_balance' => (float) ($customer->creditBalance?->balance ?? 0),
            'avg_payment_delay_days' => $averageDelay !== null ? round((float) $averageDelay, 1) : null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function timelineFor(Customer $customer): array
    {
        $timeline = collect();

        foreach (Invoice::where('customer_id', $customer->id)->with('paymentStatus:id,code')->get() as $invoice) {
            $timeline->push([
                'type' => 'invoice',
                'date' => $invoice->created_at,
                'label' => "Invoice {$invoice->invoice_number} created",
                'amount' => (float) $invoice->net_total,
                'reference' => $invoice->invoice_number,
                'status' => $invoice->paymentStatus?->code,
            ]);
        }

        foreach (Transaction::where('customer_id', $customer->id)->with('method:id,name')->get() as $transaction) {
            $timeline->push([
                'type' => 'payment',
                'date' => $transaction->taken_on,
                'label' => "Payment {$transaction->transaction_number} received",
                'amount' => (float) $transaction->amount,
                'reference' => $transaction->transaction_number,
                'method' => $transaction->method?->name,
            ]);
        }

        foreach (ReturnDoc::where('customer_id', $customer->id)->get() as $return) {
            $timeline->push([
                'type' => 'return',
                'date' => $return->created_at,
                'label' => "Return {$return->return_number}",
                'amount' => (float) $return->total,
                'reference' => $return->return_number,
            ]);
        }

        foreach (CreditNote::where('customer_id', $customer->id)->whereNull('deleted_at')->with('status:id,code')->get() as $creditNote) {
            $timeline->push([
                'type' => 'credit_note',
                'date' => $creditNote->issued_at,
                'label' => "Credit Note {$creditNote->cn_number} issued",
                'amount' => (float) $creditNote->amount,
                'reference' => $creditNote->cn_number,
                'status' => $creditNote->status?->code,
            ]);
        }

        return $timeline
            ->sortByDesc('date')
            ->values()
            ->map(fn (array $row): array => [
                ...$row,
                'date' => $row['date'] ? Carbon::parse($row['date'])->format('d M Y') : null,
            ])
            ->all();
    }
}
