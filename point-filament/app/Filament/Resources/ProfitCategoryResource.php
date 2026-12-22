<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Models\Finance\ProfitCategory;
use App\Services\CurrentContext;
use App\Services\ProfitCategoryService;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

abstract class ProfitCategoryResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static function hasModulePermission(string $action): bool
    {
        return (Auth::user()?->hasPermissionTo(static::$permissionModuleKey.'.access') ?? false)
            && (Auth::user()?->hasPermissionTo(static::$permissionModuleKey.'.'.$action) ?? false);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(100)
                ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('tenant_id', app(CurrentContext::class)->tenantId())),
            TextInput::make('code')->maxLength(30)
                ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('tenant_id', app(CurrentContext::class)->tenantId())),
            Select::make('classification')->options(static::getModel()::CLASSIFICATIONS)->required(),
            Toggle::make('is_active')->label('Active')->default(true)
                ->helperText('Deactivate a category to stop using it on new entries while keeping past records intact.'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->description('Add, view, edit, or deactivate categories. Unused categories can be deleted; categories referenced by saved entries must be deactivated instead.')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('code')->searchable(),
                TextColumn::make('classification')->formatStateUsing(fn (string $state): string => static::getModel()::CLASSIFICATIONS[$state]),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])->filters([
                SelectFilter::make('classification')->options(fn (): array => static::getModel()::CLASSIFICATIONS),
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->headerActions([])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()->using(fn (ProfitCategory $record, array $data): ProfitCategory => app(ProfitCategoryService::class)->save($record, $data)),
                DeleteAction::make()->disabled(fn (ProfitCategory $record): bool => $record->isInUse())
                    ->tooltip(fn (ProfitCategory $record): ?string => $record->isInUse() ? 'This category is in use. Deactivate it instead.' : null)
                    ->using(function (ProfitCategory $record): bool {
                        try {
                            app(ProfitCategoryService::class)->delete($record);

                            return true;
                        } catch (ValidationException $error) {
                            Notification::make()->title('Category cannot be deleted')->body(collect($error->errors())->flatten()->implode(' '))->danger()->send();

                            return false;
                        }
                    }),
            ]);
    }
}
