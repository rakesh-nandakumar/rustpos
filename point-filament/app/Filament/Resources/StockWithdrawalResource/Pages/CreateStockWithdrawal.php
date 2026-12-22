<?php

namespace App\Filament\Resources\StockWithdrawalResource\Pages;

use App\Filament\Resources\StockWithdrawalResource;
use App\Models\Inventory\StockWithdrawal;
use App\Services\StockWithdrawalService;
use Filament\Resources\Pages\CreateRecord;

class CreateStockWithdrawal extends CreateRecord
{
    protected static string $resource = StockWithdrawalResource::class;

    protected function handleRecordCreation(array $data): StockWithdrawal
    {
        return app(StockWithdrawalService::class)->create(
            (int) $data['branch_id'],
            (int) $data['recipient_user_id'],
            (string) $data['reason'],
            $data['items'],
            $data['note'] ?? null,
        );
    }

    protected function getCreateFormAction(): \Filament\Actions\Action
    {
        return parent::getCreateFormAction()->label('Confirm Withdrawal');
    }
}
