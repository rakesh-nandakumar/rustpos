<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\SubCategoryResource\Pages\CreateSubCategory;
use App\Filament\Resources\SubCategoryResource\Pages\EditSubCategory;
use App\Filament\Resources\SubCategoryResource\Pages\ListSubCategories;
use App\Filament\Support\RelationSelect;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\SubCategory;
use App\Services\AuditLog;
use App\Support\SortCodeGenerator;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

/**
 * Ported from App\Http\Controllers\Isms\SubCategoryController
 * (docs/migration-plan.md Phase 2). The main_category_id field is the
 * canonical example of the ease-of-use pattern requested for the whole
 * migration going forward: searchable relationship select with an inline
 * "+ create" action (App\Filament\Support\RelationSelect, built on
 * Filament's native Select::relationship()->createOptionForm()), gated by
 * the SAME isms_main_categories.create permission the standalone
 * MainCategoryResource create page checks — a user who can't create a main
 * category from its own page can't sneak one in from here either.
 */
class SubCategoryResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = SubCategory::class;

    protected static string $permissionModuleKey = 'isms_sub_categories';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?string $navigationLabel = 'Sub Categories';

    protected static ?int $navigationSort = 20;

    public static function form(Schema $schema): Schema
    {
        $mainCategoryQuery = static fn (Builder $query, Get $get): Builder => $query
            ->where(function (Builder $query) use ($get): void {
                $departmentId = $get('department_id');

                if (blank($departmentId)) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->where(fn (Builder $query) => $query
                        ->where('is_active', true)
                        ->where('department_id', $departmentId));
                }

                if ($mainCategoryId = $get('main_category_id')) {
                    $query->orWhere('id', $mainCategoryId);
                }
            });

        return $schema->components([
            Section::make('Sub Category')
                ->description('Sub categories refine a main category (e.g. Beverages > Cold drinks) and are offered when adding or editing a product.')
                ->schema([
                    RelationSelect::make(
                        name: 'department_id',
                        relationship: 'department',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                    )
                        ->label('Department')
                        ->required()
                        ->helperText('The highest-level group this sub category belongs to. Picking a department filters the main categories shown below.')
                        ->live()
                        ->afterStateUpdated(fn (Get $get, $set) => $set('main_category_id', null)),
                    RelationSelect::make(
                        name: 'main_category_id',
                        relationship: 'mainCategory',
                        titleAttribute: 'name',
                        createForm: fn (Get $get): array => [
                            TextInput::make('name')->required()->maxLength(100)->unique(
                                'main_categories',
                                'name',
                                modifyRuleUsing: fn (Unique $rule): Unique => $rule
                                    ->where('tenant_id', auth()->user()?->tenant_id ?? null)
                                    ->where('department_id', $get('department_id')),
                            ),
                            Textarea::make('description')->maxLength(500),
                            Toggle::make('is_active')->default(true),
                        ],
                        createPermission: 'isms_main_categories.create',
                        // Matches the source app: only active parents are offered
                        // (the edit form additionally keeps the record's current
                        // parent selectable even if it's since been deactivated).
                        modifyQueryUsing: $mainCategoryQuery,
                    )
                        ->createOptionUsing(fn (array $data, Get $get): int => (int) MainCategory::create([
                            ...$data,
                            'department_id' => $get('department_id'),
                        ])->getKey())
                        ->key(fn (Get $get): string => 'main-category-'.$get('department_id'))
                        ->options(fn (Get $get): array => $mainCategoryQuery(
                            MainCategory::query(),
                            $get,
                        )
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->label('Main Category')
                        ->required()
                        ->disabled(fn (Get $get): bool => blank($get('department_id')))
                        ->helperText('The top-level group this sub category belongs to. Only active main categories are offered; you can create a new one right here.'),
                    TextInput::make('name')
                        ->required()
                        ->maxLength(100)
                        ->unique(
                            table: 'sub_categories',
                            column: 'name',
                            ignoreRecord: true,
                            modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule
                                ->where('tenant_id', auth()->user()?->tenant_id ?? null)
                                ->where('main_category_id', $get('main_category_id'))
                                ->whereNull('deleted_at'),
                        ),
                    RelationSelect::make(
                        name: 'default_base_unit_id',
                        relationship: 'defaultBaseUnit',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                    )
                        ->label('Default Base Unit')
                        ->helperText('A convenience only: when a product is filed under this sub category, its Base Unit and tracking flags are pre-filled. The product form can override them, and stock and pricing always use the product\'s own settings.'),
                    Textarea::make('description')
                        ->maxLength(500)
                        ->columnSpanFull(),
                    Toggle::make('is_active')
                        ->default(true)
                        ->helperText('On: offered when picking a sub category for a product. Off: existing products keep it, but it is no longer offered for new ones.'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No sub categories yet')
            ->emptyStateDescription('Refine your main categories into sub categories.')
            ->description(static::tableInfoBox('Every sub category in your catalog, grouped under its main category. Sub categories are created here and then offered when adding or editing a product. Search by name or main category, filter by Active, click a row to edit, or delete one you no longer need - existing products keep it, it is just no longer offered for new ones.'))
            ->columns([
                TextColumn::make('department.name')->label('Department')->searchable()->sortable(),
                TextColumn::make('mainCategory.name')->label('Main Category')->searchable()->sortable(),
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('sort_code')->label('Code')->badge(),
                TextColumn::make('defaultBaseUnit.name')->label('Default Unit')->placeholder('—'),
                TextColumn::make('products_count')->label('Products')->counts('products'),
                IconColumn::make('is_active')->boolean()->label('Active'),
                TextColumn::make('deleter.name')->label('Deleted by')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deleted_at')->label('Deleted at')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('department_id')
                    ->label('Department')
                    ->relationship('department', 'name')
                    ->searchable()
                    ->preload()
                    ->modifyFormFieldUsing(fn (Select $field): Select => $field
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => $set('../main_category_id.value', null))),
                SelectFilter::make('main_category_id')
                    ->label('Main Category')
                    ->relationship('mainCategory', 'name')
                    ->searchable()
                    ->preload()
                    ->modifyFormFieldUsing(fn (Select $field): Select => $field
                        ->key(fn (Get $get): string => 'main-category-filter-'.$get('../department_id.value'))
                        ->options(fn (Get $get): array => MainCategory::query()
                            ->when(
                                $get('../department_id.value'),
                                fn (Builder $query, $departmentId) => $query->where('department_id', $departmentId),
                            )
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->getSearchResultsUsing(fn (Select $component, ?string $search, Get $get): array => MainCategory::query()
                            ->when(
                                $get('../department_id.value'),
                                fn (Builder $query, $departmentId) => $query->where('department_id', $departmentId),
                            )
                            ->when(filled($search), fn (Builder $query) => $query->where('name', 'like', "%{$search}%"))
                            ->orderBy('name')
                            ->limit(50)
                            ->pluck('name', 'id')
                            ->all())),
                TernaryFilter::make('is_active')->label('Active'),
                SelectFilter::make('default_base_unit_id')
                    ->label('Default Unit')
                    ->relationship('defaultBaseUnit', 'name')
                    ->searchable()
                    ->preload(),
                TrashedFilter::make(),
            ])
            ->defaultSort('is_active', 'desc')
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                EditAction::make(),
                // Deleting a sub-category in use is allowed — products keep
                // pointing at it, it just stops being offered going forward.
                DeleteAction::make()
                    ->after(fn (SubCategory $record) => AuditLog::record('sub_category.deleted', $record, [
                        'name' => $record->name,
                        'description' => 'Deleted sub category "'.$record->name.'". Existing products keep it; it is no longer offered for new ones.',
                    ])),
                RestoreAction::make()
                    ->after(fn (SubCategory $record) => AuditLog::record('sub_category.restored', $record, [
                        'name' => $record->name,
                    ])),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSubCategories::route('/'),
            'create' => CreateSubCategory::route('/create'),
            'edit' => EditSubCategory::route('/{record}/edit'),
        ];
    }

    public static function generateSortCode(string $name): string
    {
        return SortCodeGenerator::generate(SubCategory::class, $name, 'SUB');
    }
}
