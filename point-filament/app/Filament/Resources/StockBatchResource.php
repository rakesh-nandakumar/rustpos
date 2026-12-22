<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\StockBatchResource\Pages\ListStockBatches;
use App\Filament\Resources\StockBatchResource\Pages\ViewStockBatch;
use App\Filament\Support\Chip;
use App\Filament\Support\Perm;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TableFilters;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Services\AuditLog;
use App\Services\BatchService;
use App\Services\LotPricingService;
use App\Services\PriceSettings;
use App\Support\Quantity;
use App\Support\ReasonOptions;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ported from App\Http\Controllers\Isms\StockBatchController
 * (docs/migration-plan.md Phase 4). Read-only + recall — batches are only
 * ever created via GRN confirmation (Phase 3's GrnService), matching the
 * source (no create/edit route here at all). Default sort replicates the
 * source's fefoOrder() scope: soonest-expiring first, nulls last.
 */
class StockBatchResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = StockBatch::class;

    protected static string $permissionModuleKey = 'inventory_batches';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCubeTransparent;

    protected static string|\UnitEnum|null $navigationGroup = 'Inventory';

    protected static ?string $navigationLabel = 'Stock Batches';

    protected static ?int $navigationSort = 40;

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No stock batches yet')
            ->emptyStateDescription('Batches received against GRNs will appear here.')
            ->description(static::tableInfoBox('One row per lot (batch) of goods received — a lot is one delivery of the same product, and each lot keeps its own quantity, cost, price and expiry. Rows open the lot\'s full history. Use the filters to find a product or status, search by batch number, export, or deactivate (park), reactivate and recall a lot from its row actions.'))
            ->columns([
                Chip::documentNumber('internal_batch_number', 'Batch #')->searchable(),
                TextColumn::make('product.name')->searchable(),
                TextColumn::make('branch.name'),
                TextColumn::make('batch_cost')->label('Cost Price')->numeric(6),
                TextColumn::make('discount_limit_price')->label('Cashier Discount Limit')->numeric(2)->placeholder('Usual share')->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn (): bool => app(PriceSettings::class)->costCalculated()),
                TextColumn::make('min_sale_price')->label('Minimum Selling Price')->numeric(2)->placeholder('Cost + markup')->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn (): bool => app(PriceSettings::class)->costCalculated()),
                TextColumn::make('sale_price')->label('Selling Price')->numeric(2),
                TextColumn::make('available_quantity')
                    ->formatStateUsing(fn ($state, StockBatch $record): string => Quantity::format($state, $record->product?->baseUnit)),
                TextColumn::make('expiry_date')->date()->placeholder('—'),
                TextColumn::make('status.name')
                    ->badge()
                    ->color(fn (StockBatch $record): string => StatusLookup::colorOfStatus($record->status)),
            ])
            ->modifyQueryUsing(fn ($query) => $query
                ->with('product.baseUnit')
                ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('expiry_date'))
            ->defaultSort('created_at')
            ->filters([
                TableFilters::text('batch_number', 'Batch #', 'internal_batch_number', 'Batch number'),
                SelectFilter::make('product_id')->relationship('product', 'name'),
                SelectFilter::make('status_id')->label('Status')->options(fn () => StatusLookup::forContext(Status::CTX_STOCK_BATCH)->pluck('name', 'id')),
                TableFilters::branch(),
                SelectFilter::make('expiry')
                    ->label('Expiry')
                    ->options([
                        'expired' => 'Already expired',
                        'soon' => 'Expires within 30 days',
                        'none' => 'No expiry date',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'expired' => $query->whereNotNull('expiry_date')->whereDate('expiry_date', '<', today()),
                        'soon' => $query->whereBetween('expiry_date', [today()->toDateString(), today()->addDays(30)->toDateString()]),
                        'none' => $query->whereNull('expiry_date'),
                        default => $query,
                    }),
                TableFilters::toggle('has_stock', 'Has stock left', fn (Builder $query) => $query->where('available_quantity', '>', 0)),
            ])
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                static::pricingAction(),
                Action::make('view')
                    ->url(fn (StockBatch $record): string => ViewStockBatch::getUrl(['record' => $record]))
                    ->visible(fn (StockBatch $record): bool => static::canView($record)),
                // Active is the ONLY state a lot can be parked from. Allowing it
                // from 'recalled' would open an un-recall backdoor — recall has
                // no inverse action, but deactivate → reactivate would hand a
                // recalled lot back as active.
                Action::make('deactivate')
                    ->label('Deactivate')
                    ->icon(Heroicon::OutlinedPauseCircle)
                    ->color('warning')
                    ->visible(fn (StockBatch $record): bool => Perm::can('inventory_batches', 'deactivate') && $record->isActive())
                    ->requiresConfirmation()
                    ->modalHeading('Deactivate this batch?')
                    ->modalDescription('The batch keeps its stock but stops appearing at the POS, on sales orders, and in transfer, adjustment and write-off pickers. Reactivate it any time.')
                    ->schema([
                        Select::make('reason')
                            ->label('Reason')
                            ->options(ReasonOptions::batchDeactivate())
                            ->helperText('Optional — appended to the batch notes.')
                            ->live(),
                        Textarea::make('reason_detail')
                            ->label(fn (Get $get): string => $get('reason') === ReasonOptions::OTHER ? 'Describe the reason (required)' : 'Details (optional)')
                            ->maxLength(500)
                            ->visible(fn (Get $get): bool => blank($get('reason')) || $get('reason') === ReasonOptions::OTHER)
                            ->required(fn (Get $get): bool => $get('reason') === ReasonOptions::OTHER),
                    ])
                    ->action(function (StockBatch $record, array $data): void {
                        $reason = ReasonOptions::combine($data['reason'] ?? null, $data['reason_detail'] ?? null, ReasonOptions::batchDeactivate());
                        app(BatchService::class)->deactivate($record, $reason);
                        AuditLog::record('batch.deactivated', $record, [
                            'internal_batch_number' => $record->internal_batch_number,
                            'reason' => $reason,
                        ]);
                        Notification::make()->title('Batch deactivated.')->success()->send();
                    }),
                Action::make('reactivate')
                    ->label('Reactivate')
                    ->icon(Heroicon::OutlinedPlayCircle)
                    ->color('success')
                    ->visible(fn (StockBatch $record): bool => Perm::can('inventory_batches', 'deactivate') && $record->isInactive())
                    ->requiresConfirmation()
                    ->modalHeading('Reactivate this batch?')
                    ->modalDescription('The batch becomes available again everywhere lots are offered. A batch whose expiry passed while it was parked comes back as expired, not active.')
                    ->action(function (StockBatch $record): void {
                        app(BatchService::class)->reactivate($record);
                        AuditLog::record('batch.reactivated', $record->refresh(), [
                            'internal_batch_number' => $record->internal_batch_number,
                            'status' => $record->status?->name,
                        ]);
                        Notification::make()->title('Batch reactivated.')->success()->send();
                    }),
                Action::make('recall')
                    ->visible(fn (StockBatch $record): bool => Perm::can('inventory_batches', 'recall') && $record->status?->code !== Status::BATCH_RECALLED)
                    ->requiresConfirmation()
                    ->schema([
                        Select::make('reason')
                            ->label('Reason')
                            ->options(ReasonOptions::batchRecall())
                            ->required()
                            ->live()
                            ->helperText('Why the batch is being recalled — recorded permanently on the batch.'),
                        Textarea::make('reason_detail')
                            ->label(fn (Get $get): string => $get('reason') === ReasonOptions::OTHER ? 'Describe the reason (required)' : 'Details (optional)')
                            ->maxLength(500)
                            ->visible(fn (Get $get): bool => blank($get('reason')) || $get('reason') === ReasonOptions::OTHER)
                            ->required(fn (Get $get): bool => $get('reason') === ReasonOptions::OTHER),
                    ])
                    ->action(function (StockBatch $record, array $data): void {
                        $reason = ReasonOptions::combine($data['reason'] ?? null, $data['reason_detail'] ?? null, ReasonOptions::batchRecall()) ?? '';
                        app(BatchService::class)->recall($record, $reason);
                        AuditLog::record('batch.recalled', $record, [
                            'internal_batch_number' => $record->internal_batch_number,
                            'reason' => $reason,
                            'description' => "Recalled batch {$record->internal_batch_number}: {$reason}",
                        ]);
                        Notification::make()->title('Batch recalled.')->success()->send();
                    }),
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function pricingAction(): Action
    {
        return Action::make('editPricing')->label('Edit pricing')
            ->modalDescription('Updates inventory pricing and future sales costs. Existing invoice costs, confirmed GRNs and supplier balances are preserved.')
            ->visible(fn (StockBatch $record): bool => static::canEdit($record))
            ->authorize(fn (StockBatch $record): bool => static::canEdit($record))
            ->fillForm(fn (StockBatch $record): array => $record->only(['batch_cost', 'sale_price', 'discount_limit_price', 'min_sale_price']))
            ->schema([
                TextInput::make('batch_cost')->label('Cost Price')->numeric()->minValue(0)->step('0.000001')
                    ->helperText('Leave blank for unknown cost. Enter 0 for verified zero cost.'),
                TextInput::make('sale_price')->label('Selling Price')->numeric()->required()->minValue(0.01),
                TextInput::make('discount_limit_price')->label('Cashier Discount Limit')->numeric()->minValue(0)
                    ->visible(fn (): bool => app(PriceSettings::class)->costCalculated())
                    ->helperText('The lowest price a cashier may give without a discount authorization code. Leave blank for the workspace\'s usual share of the room down to the Minimum Selling Price.'),
                TextInput::make('min_sale_price')->label('Minimum Selling Price')->numeric()->minValue(0)
                    ->visible(fn (): bool => app(PriceSettings::class)->costCalculated())
                    ->placeholder('Cost Price + markup')
                    ->helperText('The lowest price this lot can be sold at, even with a discount authorization code. Leave blank for the Cost Price + the product\'s markup.'),
            ])
            ->action(function (StockBatch $record, array $data): void {
                $calculated = app(PriceSettings::class)->costCalculated();
                app(LotPricingService::class)->update(
                    $record,
                    $data['batch_cost'] ?? null,
                    $data['sale_price'],
                    discountLimit: $calculated ? ($data['discount_limit_price'] ?? null) : false,
                    minimum: $calculated ? ($data['min_sale_price'] ?? null) : false,
                );
                Notification::make()->title('Pricing updated')->success()->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockBatches::route('/'),
            'view' => ViewStockBatch::route('/{record}'),
        ];
    }
}
