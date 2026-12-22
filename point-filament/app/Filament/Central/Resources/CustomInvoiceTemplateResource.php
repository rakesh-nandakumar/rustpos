<?php

namespace App\Filament\Central\Resources;

use App\Filament\Central\Resources\CustomInvoiceTemplateResource\Pages\CreateCustomInvoiceTemplate;
use App\Filament\Central\Resources\CustomInvoiceTemplateResource\Pages\DesignCustomInvoiceTemplate;
use App\Filament\Central\Resources\CustomInvoiceTemplateResource\Pages\EditCustomInvoiceTemplate;
use App\Filament\Central\Resources\CustomInvoiceTemplateResource\Pages\ListCustomInvoiceTemplates;
use App\Models\Central\CustomInvoiceTemplate;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class CustomInvoiceTemplateResource extends Resource
{
    protected static ?string $model = CustomInvoiceTemplate::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Custom Templates';

    protected static ?int $navigationSort = 5;

    public static function canView(Model $record): bool
    {
        return true;
    }

    public static function canViewAny(): bool
    {
        return true;
    }

    public static function canCreate(): bool
    {
        return true;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Template Name')
                    ->searchable(),
                Tables\Columns\TextColumn::make('description')
                    ->label('Description')
                    ->limit(50),
                Tables\Columns\IconColumn::make('is_default')
                    ->label('Default')
                    ->boolean()
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-x-circle'),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime()
                    ->sortable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('New Template')
                    ->icon('heroicon-o-plus'),
            ])
            ->filters([
                Tables\Filters\Filter::make('active')
                    ->query(fn ($query) => $query->where('is_active', true)),
                TernaryFilter::make('is_default')->label('Default template'),
            ])
            ->actions([
                EditAction::make(),
                Action::make('design')
                    ->label('Design')
                    ->icon('heroicon-o-pencil')
                    ->color('warning')
                    ->url(fn (CustomInvoiceTemplate $record): string => route('filament.resources.custom-invoice-templates.design', $record->getKey())),
                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomInvoiceTemplates::route('/'),
            'create' => CreateCustomInvoiceTemplate::route('/create'),
            'edit' => EditCustomInvoiceTemplate::route('/edit/{record}'),
            'design' => DesignCustomInvoiceTemplate::route('/design/{record}'),
        ];
    }
}
