<?php

namespace App\Filament\Resources\ChequeAccountResource\Pages;

use App\Filament\Pages\WriteCheque;
use App\Filament\Resources\ChequeAccountResource;
use App\Models\Cheques\ChequeAccount;
use App\Services\ChequeService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageChequeAccounts extends ManageRecords
{
    protected static string $resource = ChequeAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('write')->label('Write Cheque')->icon(Heroicon::OutlinedPencilSquare)->color('gray')
                ->visible(fn (): bool => WriteCheque::canAccess())
                ->url(fn (): string => WriteCheque::getUrl()),
            CreateAction::make()->label('Add bank account')
                ->using(fn (array $data): ChequeAccount => app(ChequeService::class)->saveAccount(new ChequeAccount, $data)),
        ];
    }
}
