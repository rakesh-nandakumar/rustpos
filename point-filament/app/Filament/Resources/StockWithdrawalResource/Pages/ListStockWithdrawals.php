<?php

namespace App\Filament\Resources\StockWithdrawalResource\Pages;

use App\Filament\Resources\StockWithdrawalResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListStockWithdrawals extends ListRecords
{
    protected static string $resource = StockWithdrawalResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New Stock Withdrawal')];
    }
}
