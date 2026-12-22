<?php

namespace App\Filament\Resources\Pages;

use App\Models\Finance\ProfitEntry;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

abstract class ManageProfitEntries extends ManageRecords
{
    protected function getHeaderActions(): array
    {
        $resource = static::getResource();
        $model = $resource::getModel();

        return [CreateAction::make()->using(fn (array $data): ProfitEntry => $resource::saveEntry(new $model, $data))];
    }
}
