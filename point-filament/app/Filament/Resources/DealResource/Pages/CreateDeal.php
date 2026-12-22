<?php

namespace App\Filament\Resources\DealResource\Pages;

use App\Filament\Resources\DealResource;
use App\Filament\Resources\DealResource\Concerns\ChoosesDealProducts;
use Filament\Resources\Pages\CreateRecord;

class CreateDeal extends CreateRecord
{
    use ChoosesDealProducts;

    protected static string $resource = DealResource::class;

    // The list of products left out belongs to one deal.
    protected static bool $canCreateAnother = false;

    protected function afterCreate(): void
    {
        $this->saveDealProducts('deal.created');
    }
}
