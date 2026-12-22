<?php

namespace App\Filament\Resources\SupplierPaymentResource\Widgets;

use App\Filament\Resources\SupplierPaymentResource;
use App\Filament\Resources\SupplierPaymentResource\Pages\ManageSupplierPayments;
use App\Models\Purchasing\SupplierPayment;
use App\Services\CurrentContext;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;

class SupplierPaymentOverview extends Widget
{
    use InteractsWithPageTable;

    protected string $view = 'filament.widgets.supplier-payment-overview';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return SupplierPaymentResource::canViewAny();
    }

    protected function getTablePage(): string
    {
        return ManageSupplierPayments::class;
    }

    protected function getViewData(): array
    {
        $query = $this->getPageTableQuery();
        $today = today()->startOfDay();
        $currency = app(CurrentContext::class)->currencyCode();
        $alertPayments = (clone $query)
            ->where('status', 'pending')
            ->whereNotNull('cheque_date')
            ->whereDate('cheque_date', '<=', $today->copy()->addDays(10))
            ->with('supplier')
            ->orderBy('cheque_date')
            ->get([
                'id',
                'supplier_id',
                'payment_number',
                'amount',
                'cheque_number',
                'cheque_bank',
                'cheque_branch',
                'cheque_date',
            ]);

        $overdueCheques = $alertPayments
            ->filter(fn (SupplierPayment $payment): bool => $payment->cheque_date->lt($today))
            ->sortByDesc(fn (SupplierPayment $payment): int => $payment->cheque_date->getTimestamp())
            ->values()
            ->map(fn (SupplierPayment $payment): array => $this->chequeAlert($payment, $today, $currency));
        $maturingCheques = $alertPayments
            ->filter(fn (SupplierPayment $payment): bool => $payment->cheque_date->gte($today))
            ->values()
            ->map(fn (SupplierPayment $payment): array => $this->chequeAlert($payment, $today, $currency));

        return [
            'alertCount' => $overdueCheques->count() + $maturingCheques->count(),
            'alertGroups' => [
                ['label' => 'OVERDUE', 'moreLabel' => 'more overdue', 'limit' => 2, 'cheques' => $overdueCheques],
                ['label' => 'MATURING SOON', 'moreLabel' => 'more maturing soon', 'limit' => 3, 'cheques' => $maturingCheques],
            ],
            'kpis' => [
                [
                    'label' => 'Paid / cleared',
                    'value' => $currency.' '.number_format((float) (clone $query)->where('status', 'paid')->sum('amount'), 2),
                    'tone' => 'success',
                ],
                [
                    'label' => 'Pending payments',
                    'value' => $currency.' '.number_format((float) (clone $query)->where('status', 'pending')->sum('amount'), 2),
                    'tone' => 'neutral',
                ],
                [
                    'label' => 'Pending cheques due',
                    'value' => $currency.' '.number_format((float) (clone $query)
                        ->where('status', 'pending')
                        ->whereDate('cheque_date', '<=', $today)
                        ->sum('amount'), 2),
                    'tone' => 'danger',
                ],
            ],
        ];
    }

    private function chequeAlert(SupplierPayment $payment, Carbon $today, string $currency): array
    {
        $maturityDate = $payment->cheque_date->copy()->startOfDay();
        $days = (int) $today->diffInDays($maturityDate, false);

        return [
            'supplier' => $payment->supplier?->name ?? 'Unknown supplier',
            'payment_number' => $payment->payment_number,
            'details' => implode(' · ', array_filter([
                $payment->cheque_bank,
                $payment->cheque_number,
                $payment->cheque_branch,
            ])),
            'amount' => $currency.' '.number_format((float) $payment->amount, 2),
            'maturity_date' => $maturityDate->format('d M Y'),
            'badge' => match (true) {
                $days < 0 => abs($days).'D OVERDUE',
                $days === 0 => 'TODAY',
                default => $days.'D LEFT',
            },
            'tone' => match (true) {
                $days <= 3 => 'danger',
                $days <= 6 => 'warning',
                default => 'success',
            },
        ];
    }
}
