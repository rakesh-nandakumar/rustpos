<?php

namespace App\Filament\Central\Resources;

use App\Filament\Central\Resources\InvoiceTemplateResource\Pages\ManageInvoiceTemplate;
use App\Models\Central\InvoiceTemplate;
use Filament\Resources\Resource;

class InvoiceTemplateResource extends Resource
{
    protected static ?string $model = InvoiceTemplate::class;

    protected static ?string $navigationLabel = 'Invoice Template';

    protected static ?string $modelLabel = 'invoice template';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?int $navigationSort = 4;

    public static function getPages(): array
    {
        return [
            'index' => ManageInvoiceTemplate::route('/'),
        ];
    }
}
