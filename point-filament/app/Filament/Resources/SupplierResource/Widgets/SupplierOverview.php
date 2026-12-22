<?php

namespace App\Filament\Resources\SupplierResource\Widgets;

use App\Filament\Resources\SupplierResource;
use App\Filament\Resources\SupplierResource\Pages\ListSuppliers;
use App\Models\Lookups\Status;
use App\Services\CurrentContext;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\Widget;

class SupplierOverview extends Widget
{
    use InteractsWithPageTable;

    protected string $view = 'filament.widgets.supplier-overview';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return SupplierResource::canViewAny();
    }

    protected function getTablePage(): string
    {
        return ListSuppliers::class;
    }

    protected function getViewData(): array
    {
        $query = $this->getPageTableQuery();
        $activeStatus = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
        $owedToSuppliers = (float) (clone $query)->where('suppliers.outstanding_balance', '>', 0)->sum('suppliers.outstanding_balance');
        $owedBySuppliers = -(float) (clone $query)->where('suppliers.outstanding_balance', '<', 0)->sum('suppliers.outstanding_balance');
        $currency = app(CurrentContext::class)->currencyCode();

        return [
            'cards' => [
                [
                    'label' => 'Total suppliers',
                    'value' => number_format((clone $query)->count()),
                    'description' => 'Suppliers in this list',
                    'icon' => 'heroicon-o-building-storefront',
                    'tone' => 'blue',
                ],
                [
                    'label' => 'Active suppliers',
                    'value' => number_format((clone $query)->where('suppliers.status_id', $activeStatus)->count()),
                    'description' => 'Currently active',
                    'icon' => 'heroicon-o-check-circle',
                    'tone' => 'green',
                ],
                [
                    'label' => 'Owed to suppliers (debit)',
                    'value' => number_format($owedToSuppliers, 2),
                    'currency' => $currency,
                    'description' => 'Current balance, not necessarily overdue',
                    'icon' => 'heroicon-o-arrow-up-right',
                    'tone' => 'amber',
                ],
                [
                    'label' => 'Owed by suppliers (credit)',
                    'value' => number_format($owedBySuppliers, 2),
                    'currency' => $currency,
                    'description' => 'Current balance in your favour',
                    'icon' => 'heroicon-o-arrow-down-left',
                    'tone' => 'teal',
                ],
            ],
        ];
    }
}
