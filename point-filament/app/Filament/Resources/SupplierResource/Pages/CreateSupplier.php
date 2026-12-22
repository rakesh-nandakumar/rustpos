<?php

namespace App\Filament\Resources\SupplierResource\Pages;

use App\Filament\Resources\SupplierResource;
use App\Models\Lookups\Status;
use App\Models\Purchasing\Supplier;
use App\Services\AuditLog;
use App\Services\SupplierService;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Width;

class CreateSupplier extends CreateRecord
{
    protected static string $resource = SupplierResource::class;

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::SevenExtraLarge;
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['status_id'] = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);

        return $data;
    }

    protected function afterCreate(): void
    {
        /** @var Supplier $supplier */
        $supplier = $this->record;

        AuditLog::record('supplier.created', $supplier, ['name' => $supplier->name]);

        // Set opening balance if provided
        $openingBalance = (float) ($this->data['opening_balance'] ?? 0);
        $openingBalanceType = $this->data['opening_balance_type'] ?? 'debit';
        if ($openingBalance > 0) {
            app(SupplierService::class)->setOpeningBalance($supplier, $openingBalance, $openingBalanceType);
        }
    }

    /** On to the edit page, where the supplier's products are added under Products. */
    protected function getRedirectUrl(): string
    {
        return SupplierResource::canEdit($this->getRecord())
            ? SupplierResource::getUrl('edit', ['record' => $this->getRecord()])
            : parent::getRedirectUrl();
    }
}
