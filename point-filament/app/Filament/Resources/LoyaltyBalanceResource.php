<?php

namespace App\Filament\Resources;

use App\Filament\Actions\AdjustLoyaltyPointsAction;
use App\Filament\Exports\CustomerLoyaltyBalanceExporter;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\LoyaltyBalanceResource\Pages\ListLoyaltyBalances;
use App\Filament\Support\Perm;
use App\Models\Loyalty\CustomerLoyaltyBalance;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The customer points balances half of LoyaltyProgramController::index()
 * (docs/migration-plan.md Phase 7), plus its `adjust` action
 * (POST customers/{customer}/loyalty/adjust, gated by isms_loyalty.manage).
 *
 * Read-only: balances are only ever written by LoyaltyService (earn/redeem/
 * reverse) or the manual adjustment below, never created or deleted by hand.
 * The source renders these on the same screen as the programs; Filament gives
 * each its own listing, which is the same access pattern a tabbed page
 * provides in the Inertia SPA.
 */
class LoyaltyBalanceResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = CustomerLoyaltyBalance::class;

    protected static string $permissionModuleKey = 'isms_loyalty';

    protected static string $exporter = CustomerLoyaltyBalanceExporter::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static string|\UnitEnum|null $navigationGroup = 'Promotions & Loyalty';

    protected static ?string $navigationLabel = 'Loyalty Balances';

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'loyalty-balances';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['customer:id,business_name,phone', 'tier:id,name,color']);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No loyalty balances yet')
            ->emptyStateDescription('Customers earn points once a loyalty program is active.')
            ->description(static::tableInfoBox('One row per customer: the points they can spend now, what they have earned in total, and their current tier. Balances come from sales, redemptions and manual adjustments — this screen is read-only, so you cannot add or delete a balance here. Search by customer, filter by tier or points range, sort by any column, export the list, or use Adjust points to add or take away points for a customer.'))
            ->columns([
                TextColumn::make('customer.business_name')->label('Customer')->searchable()->placeholder('—'),
                TextColumn::make('customer.phone')->label('Phone')->placeholder('—'),
                TextColumn::make('points_balance')->label('Points')->sortable(),
                TextColumn::make('lifetime_points')->label('Lifetime')->sortable(),
                TextColumn::make('tier.name')->label('Tier')->badge()->placeholder('—'),
            ])
            // Matches the source's orderByDesc('points_balance').
            ->defaultSort('points_balance', 'desc')
            ->filters([
                Filter::make('customer')
                    ->schema([TextInput::make('value')->label('Customer')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $value) => $q->whereHas('customer', fn ($qq) => $qq->where('business_name', 'like', "%{$value}%")),
                    )),
                Filter::make('points_balance')
                    ->schema([
                        TextInput::make('from')->label('Points from')->numeric(),
                        TextInput::make('to')->label('Points to')->numeric(),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $v) => $q->where('points_balance', '>=', $v))
                        ->when($data['to'] ?? null, fn (Builder $q, $v) => $q->where('points_balance', '<=', $v))),
                SelectFilter::make('tier_id')->label('Tier')->relationship('tier', 'name'),
            ])
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                AdjustLoyaltyPointsAction::make()->customer(fn (CustomerLoyaltyBalance $record) => $record->customer),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLoyaltyBalances::route('/'),
        ];
    }
}
