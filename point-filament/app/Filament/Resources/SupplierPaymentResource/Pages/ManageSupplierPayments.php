<?php

namespace App\Filament\Resources\SupplierPaymentResource\Pages;

use App\Filament\Resources\Concerns\HasKpiHeader;
use App\Filament\Resources\SupplierPaymentResource;
use App\Filament\Resources\SupplierPaymentResource\Widgets\SupplierPaymentOverview;
use App\Models\Purchasing\SupplierPayment;
use App\Services\SupplierPaymentService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageSupplierPayments extends ManageRecords
{
    use HasKpiHeader;

    protected static string $resource = SupplierPaymentResource::class;

    protected static string $kpiWidget = SupplierPaymentOverview::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Record supply payment')
            ->using(fn (array $data): SupplierPayment => app(SupplierPaymentService::class)->save(new SupplierPayment, $data))];
    }
}
