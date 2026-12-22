<?php

namespace App\Filament\Resources\DealResource\Pages;

use App\Filament\Resources\DealResource;
use App\Filament\Resources\DealResource\Concerns\ChoosesDealProducts;
use Filament\Resources\Pages\EditRecord;

class EditDeal extends EditRecord
{
    use ChoosesDealProducts;

    protected static string $resource = DealResource::class;

    protected function afterFill(): void
    {
        $this->exemptIds = $this->record->exemptProducts()->pluck('products.id')->map(fn ($id): int => (int) $id)->all();
    }

    protected function afterSave(): void
    {
        $this->saveDealProducts('deal.updated');
    }
}
