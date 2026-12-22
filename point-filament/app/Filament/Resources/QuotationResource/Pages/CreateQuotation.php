<?php

namespace App\Filament\Resources\QuotationResource\Pages;

use App\Filament\Resources\QuotationResource;
use App\Filament\Resources\QuotationResource\Pages\Concerns\InteractsWithQuotationProducts;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateQuotation extends CreateRecord
{
    use InteractsWithQuotationProducts;

    protected static string $resource = QuotationResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return QuotationResource::saveQuotation($data);
    }

    protected function getRedirectUrl(): string
    {
        return QuotationResource::getUrl('view', ['record' => $this->record]);
    }
}
