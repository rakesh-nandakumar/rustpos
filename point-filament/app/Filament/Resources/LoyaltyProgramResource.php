<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\LoyaltyProgramResource\Pages\CreateLoyaltyProgram;
use App\Filament\Resources\LoyaltyProgramResource\Pages\EditLoyaltyProgram;
use App\Filament\Resources\LoyaltyProgramResource\Pages\ListLoyaltyPrograms;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Loyalty\LoyaltyEarnRule;
use App\Models\Loyalty\LoyaltyProgram;
use App\Services\CurrentContext;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Tabs;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Ported from App\Http\Controllers\Isms\LoyaltyProgramController
 * (docs/migration-plan.md Phase 7).
 *
 * The module's catalog actions are `access` and `manage` only — there are no
 * create/edit/delete verbs — so create and edit both resolve to
 * `isms_loyalty.manage` (same shape as TillResource's `pos.access`, Decisions
 * Log #32). There is no destroy route in the source, so no delete surface.
 *
 * Tier handling reproduces the source's update() exactly: every tier row is
 * deleted and recreated on save rather than diffed, which is why the tiers
 * repeater is deliberately NOT ->relationship()-bound.
 */
class LoyaltyProgramResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = LoyaltyProgram::class;

    protected static string $permissionModuleKey = 'isms_loyalty';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|\UnitEnum|null $navigationGroup = 'Promotions & Loyalty';

    protected static ?string $navigationLabel = 'Loyalty Programs';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canCreate(): bool
    {
        return static::hasModulePermission('manage');
    }

    public static function canEdit(Model $record): bool
    {
        return static::hasModulePermission('manage');
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('Program Settings')->tabs([
                Tab::make('Earning')
                    ->schema([
                        Section::make('Base Settings')
                            ->description('How points are earned by default across all products.')
                            ->schema([
                                TextInput::make('name')->required()->maxLength(100),
                                TextInput::make('base_earn_rate')
                                    ->numeric()->required()->minValue(0)
                                    ->helperText('Points a customer earns for each unit of currency spent, e.g. 1 = one point per rupee, 0.5 = one point for every two rupees.'),
                                TextInput::make('minimum_purchase_to_earn')->numeric()->minValue(0)->default(0)->prefix('Rs.')
                                    ->helperText('Optional. A purchase must reach at least this much before it earns points; 0 means every purchase earns.'),
                                Select::make('earn_trigger')
                                    ->options([
                                        LoyaltyProgram::TRIGGER_INVOICED => 'When invoiced',
                                        LoyaltyProgram::TRIGGER_PAID => 'When fully paid',
                                    ])
                                    ->default(LoyaltyProgram::TRIGGER_PAID)
                                    ->required()
                                    ->helperText('When points are earned. "When fully paid" means credit sales only earn points when settled.'),
                            ])->columns(3),

                        Section::make('Product & Category Rules')
                            ->description('Override the base earn rate for specific products or categories. Rules are checked in order: product → sub-category → main-category.')
                            ->schema([
                                Repeater::make('earnRules')
                                    ->relationship()
                                    ->schema([
                                        TextInput::make('name')->required()->maxLength(100)
                                            ->helperText('Rule name for internal reference, e.g. "Electronics Double Points".'),
                                        Select::make('scope_type')
                                            ->options([
                                                LoyaltyEarnRule::SCOPE_PRODUCT => 'Product',
                                                LoyaltyEarnRule::SCOPE_SUB_CATEGORY => 'Sub-category',
                                                LoyaltyEarnRule::SCOPE_MAIN_CATEGORY => 'Main category',
                                            ])
                                            ->required()
                                            ->reactive()
                                            ->live()
                                            ->afterStateUpdated(function ($state, callable $set) {
                                                $set('scope_id', null);
                                            }),
                                        Select::make('scope_id')
                                            ->label(fn ($get) => match ($get('scope_type')) {
                                                LoyaltyEarnRule::SCOPE_PRODUCT => 'Product',
                                                LoyaltyEarnRule::SCOPE_SUB_CATEGORY => 'Sub-category',
                                                LoyaltyEarnRule::SCOPE_MAIN_CATEGORY => 'Main category',
                                                default => 'Scope',
                                            })
                                            ->searchable()
                                            ->required()
                                            ->options(function ($get) {
                                                return match ($get('scope_type')) {
                                                    LoyaltyEarnRule::SCOPE_PRODUCT => Product::pluck('name', 'id'),
                                                    LoyaltyEarnRule::SCOPE_SUB_CATEGORY => SubCategory::pluck('name', 'id'),
                                                    LoyaltyEarnRule::SCOPE_MAIN_CATEGORY => MainCategory::pluck('name', 'id'),
                                                    default => [],
                                                };
                                            }),
                                        Select::make('mode')
                                            ->options([
                                                LoyaltyEarnRule::MODE_MULTIPLIER => 'Multiplier',
                                                LoyaltyEarnRule::MODE_EXCLUDE => 'Exclude (0 points)',
                                            ])
                                            ->required()
                                            ->default(LoyaltyEarnRule::MODE_MULTIPLIER),
                                        TextInput::make('multiplier')
                                            ->numeric()->minValue(0)->default(1)
                                            ->visible(fn ($get) => $get('mode') === LoyaltyEarnRule::MODE_MULTIPLIER)
                                            ->helperText('Multiply the base earn rate by this amount, e.g. 2 = double points.'),
                                        DatePicker::make('starts_at')->label('Start date'),
                                        DatePicker::make('ends_at')->label('End date')->after('starts_at'),
                                        Toggle::make('is_active')->default(true),
                                    ])
                                    ->orderColumn('sort_order')
                                    ->reorderable()
                                    ->columns(3)
                                    ->defaultItems(0)
                                    ->addActionLabel('Add rule')
                                    ->columnSpanFull(),
                            ]),
                    ]),

                Tab::make('Redemption')
                    ->schema([
                        Section::make('Redemption Settings')
                            ->description('How customers spend their points.')
                            ->schema([
                                TextInput::make('redemption_rate')
                                    ->numeric()->required()->minValue(0.0001)
                                    ->helperText('How many points buy one unit of currency off the bill, e.g. 10 = 10 points for Rs. 1 off.'),
                                TextInput::make('minimum_points_to_redeem')->numeric()->minValue(0)->default(0)
                                    ->helperText('Optional. The smallest balance a customer needs before they can spend points; 0 means any balance can be redeemed.'),
                            ])->columns(2),
                    ]),

                Tab::make('Tiers')
                    ->description('Tiers reward customers as they spend more over time. A customer is placed in the highest tier whose lifetime-points threshold they have reached, and earns points at that tier\'s multiplier.')
                    ->schema([
                        Repeater::make('tiers')
                            ->relationship()
                            ->schema([
                                TextInput::make('name')->required()->maxLength(50)
                                    ->helperText('The tier name shown to customers and in reports, e.g. Silver.'),
                                TextInput::make('code')->required()->maxLength(20)
                                    ->helperText('Short internal identifier, e.g. SILVER.')
                                    ->distinct(),
                                TextInput::make('min_lifetime_points')->numeric()->required()->minValue(0)
                                    ->helperText('Total points a customer must have earned (ever) to reach this tier.'),
                                TextInput::make('earn_multiplier')->numeric()->minValue(0)->default(1)
                                    ->helperText('How many times the base earn rate this tier earns, e.g. 2 = double points, 0 = no points.'),
                                TextInput::make('color')->maxLength(20)
                                    ->helperText('Optional. The color used for the tier badge in lists, e.g. a name or hex code.'),
                            ])
                        ->orderColumn('sort_order')
                        ->reorderable()
                        ->columns(3)
                        ->defaultItems(0)
                        ->addActionLabel('Add tier')
                        ->columnSpanFull(),
                    ]),

                Tab::make('Schedule')
                    ->schema([
                        Section::make('Program Schedule')
                            ->description('When this program is active.')
                            ->schema([
                                DatePicker::make('started_at')
                                    ->label('Start date')
                                    ->helperText('Optional. The program starts on this date; blank means immediately.'),
                                DatePicker::make('ended_at')
                                    ->label('End date')
                                    ->after('started_at')
                                    ->helperText('Optional. The program ends on this date; blank means no end date.'),
                                TextInput::make('points_validity_days')->numeric()->integer()->minValue(1)
                                    ->helperText('Optional. How long earned points stay usable before they expire; blank means they never expire.'),
                                Toggle::make('is_active')
                                    ->default(true)
                                    ->helperText('On: customers earn and redeem points right now. Off: the program is suspended — no points are earned or spent, but existing balances and history are kept.'),
                            ])->columns(2),
                    ]),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No loyalty programs yet')
            ->emptyStateDescription('Create a program to start rewarding customers.')
            ->description(static::tableInfoBox('Every loyalty program set up here is shown in this list with its earn and redemption rates and tier count. Programs are created and edited only in this screen; customers earn and spend points at checkout while a program is active. Search by name, sort by any column, and click a row to edit its settings or tiers.'))
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('base_earn_rate')->label('Earn rate'),
                TextColumn::make('redemption_rate')->label('Redemption rate'),
                TextColumn::make('minimum_purchase_to_earn')->money(fn () => app(CurrentContext::class)->currencyCode()),
                TextColumn::make('minimum_points_to_redeem'),
                TextColumn::make('points_validity_days')->label('Validity (days)')->placeholder('∞'),
                TextColumn::make('tiers_count')->label('Tiers')->counts('tiers'),
                IconColumn::make('is_active')->boolean(),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Active'),
            ])
            // Matches the source's orderByDesc('is_active').
            ->defaultSort('is_active', 'desc')
            ->headerActions(static::standardExportActions())
            ->toolbarActions(static::standardExportBulkActions())
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLoyaltyPrograms::route('/'),
            'create' => CreateLoyaltyProgram::route('/create'),
            'edit' => EditLoyaltyProgram::route('/{record}/edit'),
        ];
    }
}
