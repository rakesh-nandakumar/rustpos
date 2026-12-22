<?php

namespace App\Filament\Resources\DiscountAuthorizationResource\Pages;

use App\Filament\Resources\DiscountAuthorizationResource;
use Filament\Resources\Pages\ManageRecords;

class ManageDiscountAuthorizations extends ManageRecords
{
    protected static string $resource = DiscountAuthorizationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DiscountAuthorizationResource::generateAction(),
        ];
    }
}
