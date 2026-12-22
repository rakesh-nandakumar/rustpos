<?php

namespace App\Filament\Resources\SupplierResource\Pages;

use App\Filament\Resources\SupplierResource;
use App\Models\Purchasing\Supplier;
use App\Services\AuditLog;
use App\Services\SupplierService;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;

class EditSupplier extends EditRecord
{
    protected static string $resource = SupplierResource::class;

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::SevenExtraLarge;
    }

    protected function afterSave(): void
    {
        /** @var Supplier $supplier */
        $supplier = $this->record;

        AuditLog::record('supplier.updated', $supplier, ['name' => $supplier->name]);

        // Handle opening balance - set it if provided
        $openingBalance = (float) ($this->data['opening_balance'] ?? 0);
        $openingBalanceType = $this->data['opening_balance_type'] ?? 'debit';

        if ($openingBalance > 0) {
            app(SupplierService::class)->setOpeningBalance($supplier, $openingBalance, $openingBalanceType);
        }
    }
}
