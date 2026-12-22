<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\DepartmentResource\Pages\CreateDepartment;
use App\Filament\Resources\DepartmentResource\Pages\EditDepartment;
use App\Filament\Resources\DepartmentResource\Pages\ListDepartments;
use App\Models\Department;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class DepartmentResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = Department::class;

    protected static string $permissionModuleKey = 'isms_departments';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?string $navigationLabel = 'Departments';

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Department')
                ->description('Departments are the highest-level groups of your catalog (e.g. Grocery, Electronics, Pharmacy). Main categories belong to departments.')
                ->schema([
                    TextInput::make('name')
                        ->required()
                        ->maxLength(100)
                        ->unique(ignoreRecord: true, modifyRuleUsing: function ($rule) {
                            $rule->where('tenant_id', auth()->user()?->tenant_id ?? null);
                        })
                        ->helperText('The department name shown in the catalog hierarchy.'),
                    Textarea::make('description')
                        ->maxLength(500)
                        ->columnSpanFull(),
                    Toggle::make('is_active')
                        ->default(true)
                        ->helperText('On: offered when picking a department for a main category. Off: existing main categories keep it, but it is no longer offered for new ones.'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No departments yet')
            ->emptyStateDescription('Group your catalog into departments as the highest level.')
            ->description(static::tableInfoBox('Every highest-level group of your catalog, e.g. Grocery or Electronics. Departments are created here and then main categories are assigned to them. Search by name, filter by Active, click a row to edit, or delete one you no longer need.'))
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('description')->limit(50),
                TextColumn::make('main_categories_count')
                    ->label('Main Categories')
                    ->counts('mainCategories')
                    ->sortable(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->defaultSort('name')
            ->filters([
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->actions([
                DeleteAction::make()
                    ->authorize(fn () => auth()->user()?->hasPermissionTo('isms_departments.delete')),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDepartments::route('/'),
            'create' => CreateDepartment::route('/create'),
            'edit' => EditDepartment::route('/{record}/edit'),
        ];
    }
}
