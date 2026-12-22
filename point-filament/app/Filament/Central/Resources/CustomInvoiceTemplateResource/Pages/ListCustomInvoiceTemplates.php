<?php

namespace App\Filament\Central\Resources\CustomInvoiceTemplateResource\Pages;

use App\Filament\Central\Resources\CustomInvoiceTemplateResource;
use Filament\Resources\Pages\ListRecords;

class ListCustomInvoiceTemplates extends ListRecords
{
    protected static string $resource = CustomInvoiceTemplateResource::class;
}
