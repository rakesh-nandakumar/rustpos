<?php

namespace App\Filament\Resources\ChequeResource\Pages;

use App\Filament\Pages\WriteCheque;
use App\Filament\Resources\ChequeResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListCheques extends ListRecords
{
    protected static string $resource = ChequeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('write')->label('Write Cheque')->icon(Heroicon::OutlinedPencilSquare)
                ->visible(fn (): bool => WriteCheque::canAccess())
                ->url(fn (): string => WriteCheque::getUrl()),
        ];
    }
}
