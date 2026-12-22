<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\MainCategoryResource\Pages\CreateMainCategory;
use App\Filament\Resources\MainCategoryResource\Pages\EditMainCategory;
use App\Filament\Resources\MainCategoryResource\Pages\ListMainCategories;
use App\Filament\Support\RelationSelect;
use App\Models\Catalog\MainCategory;
use App\Services\AuditLog;
use App\Support\SortCodeGenerator;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;

/**
 * Ported from App\Http\Controllers\Isms\MainCategoryController
 * (docs/migration-plan.md Phase 2). sort_code is server-generated
 * (SortCodeGenerator, same algorithm as the source controller's private
 * generateSortCode()), never user-editable — matches the source app, which
 * never exposes it on the create/edit forms either.
 */
class MainCategoryResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = MainCategory::class;

    protected static string $permissionModuleKey = 'isms_main_categories';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?string $navigationLabel = 'Main Categories';

    protected static ?int $navigationSort = 10;

    /**
     * A system category is undeletable for everyone, permission or not —
     * {@see MainCategory::delete()} enforces the same rule at the model.
     */
    public static function canDelete(Model $record): bool
    {
        return ! $record->is_system && static::hasModulePermission('delete');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Category')
                ->description('Main categories are the second-level groups of your catalog (e.g. Groceries, Beverages). They belong to departments and are offered when adding or editing a product, so keep names short and clear.')
                ->schema([
                    RelationSelect::make(
                        name: 'department_id',
                        relationship: 'department',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                    )
                        ->label('Department')
                        ->required()
                        ->helperText('The department this main category belongs to. Required for all main categories.'),
                    TextInput::make('name')
                        ->required()
                        ->maxLength(100)
                        ->unique(
                            ignoreRecord: true,
                            modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule
                                ->where('tenant_id', auth()->user()?->tenant_id ?? null)
                                ->where('department_id', $get('department_id')),
                        )
                        // MainCategory rejects a rename of a system row outright;
                        // disabling the field says so before the save rather than
                        // after it.
                        ->disabled(fn (?MainCategory $record): bool => (bool) $record?->is_system)
                        ->helperText(fn (?MainCategory $record): ?string => $record?->is_system
                            ? 'System category — its name is fixed.'
                            : 'Shown when picking a main category for a product.'),
                    Textarea::make('description')
                        ->maxLength(500)
                        ->columnSpanFull(),
                    Toggle::make('is_active')
                        ->default(true)
                        ->helperText('On: offered when picking a main category for a product. Off: existing products keep it, but it is no longer offered for new ones.'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No main categories yet')
            ->emptyStateDescription('Group your products into categories to keep the catalog tidy.')
            ->description(static::tableInfoBox('Every second-level group of your catalog, e.g. Groceries or Beverages within a department. Categories are created here and then offered when adding or editing a product. Search by name, filter by Active, click a row to edit, or delete one you no longer need - existing products keep it, it is just no longer offered for new ones.'))
            ->modifyQueryUsing(fn ($query) => $query->with('department'))
            ->columns([
                TextColumn::make('department.name')->label('Department')->searchable(),
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('sort_code')->label('Code')->badge(),
                TextColumn::make('sub_categories_count')->label('Sub-categories')->counts('subCategories'),
                TextColumn::make('products_count')->label('Products')->counts('products'),
                IconColumn::make('is_system')->boolean()->label('System'),
                IconColumn::make('is_active')->boolean()->label('Active'),
                TextColumn::make('deleter.name')->label('Deleted by')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deleted_at')->label('Deleted at')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Active'),
                TernaryFilter::make('is_system')->label('System'),
                TrashedFilter::make(),
                SelectFilter::make('department_id')->label('Department')->relationship('department', 'name')->searchable()->preload(),
            ])
            ->defaultSort('is_active', 'desc')
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                EditAction::make(),
                // Deleting a category in use is allowed — products keep
                // pointing at it (Product::mainCategory() reads through
                // soft-deleted rows), it just stops being offered on new
                // products going forward. See UnitOfMeasureResource for the
                // same reasoning.
                DeleteAction::make()
                    ->hidden(fn (MainCategory $record): bool => $record->is_system)
                    ->after(fn (MainCategory $record) => AuditLog::record('main_category.deleted', $record, [
                        'name' => $record->name,
                        'description' => 'Deleted main category "'.$record->name.'". Existing products keep it; it is no longer offered for new ones.',
                    ])),
                RestoreAction::make()
                    ->after(fn (MainCategory $record) => AuditLog::record('main_category.restored', $record, [
                        'name' => $record->name,
                    ])),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMainCategories::route('/'),
            'create' => CreateMainCategory::route('/create'),
            'edit' => EditMainCategory::route('/{record}/edit'),
        ];
    }

    public static function generateSortCode(string $name): string
    {
        return SortCodeGenerator::generate(MainCategory::class, $name, 'CAT');
    }
}
