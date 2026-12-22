<?php

namespace App\Filament\Resources;

use App\Filament\Resources\StockWithdrawalResource\Pages\CreateStockWithdrawal;
use App\Filament\Resources\StockWithdrawalResource\Pages\ListStockWithdrawals;
use App\Filament\Support\ProductSelect;
use App\Filament\Support\TableFilters;
use App\Models\Catalog\Product;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Inventory\StockWithdrawal;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\StockWithdrawalService;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class StockWithdrawalResource extends Resource
{
    protected static ?string $model = StockWithdrawal::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBoxArrowDown;

    protected static string|\UnitEnum|null $navigationGroup = 'Point of Sale';

    protected static ?string $navigationLabel = 'Stock Withdrawals';

    protected static ?int $navigationSort = 5;

    public static function canViewAny(): bool
    {
        return Auth::user()?->hasPermissionTo('pos_stock_withdrawals.access') ?? false;
    }

    public static function canCreate(): bool
    {
        return static::canViewAny()
            && (Auth::user()?->hasPermissionTo('pos.stock_withdrawal') ?? false);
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
        return parent::getEloquentQuery()->with(['items.batch', 'items.serial', 'branch']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Stock Withdrawal')
                ->description('Select stock and record who will take it. Confirmation deducts inventory immediately without a sale or payment.')
                ->schema([
                    Select::make('branch_id')
                        ->label('Branch')
                        ->options(fn (): array => app(CurrentContext::class)->branches()->pluck('name', 'id')->all())
                        ->default(function (): ?int {
                            $posBranch = (int) session('pos_branch_id');

                            return $posBranch && app(CurrentContext::class)->canAccessBranch($posBranch)
                                ? $posBranch
                                : app(CurrentContext::class)->branchId();
                        })
                        ->required()->live(),
                    Select::make('recipient_user_id')
                        ->label('Recipient')
                        ->options(fn (): array => User::query()->where('status', User::STATUS_ACTIVE)->orderBy('name')->get()->mapWithKeys(
                            fn (User $user): array => [$user->id => $user->name.' ('.($user->role?->name ?? 'Employee').')']
                        )->all())
                        ->searchable()->required(),
                    Select::make('reason')
                        ->options(StockWithdrawalService::REASONS)
                        ->required(),
                    Textarea::make('note')->maxLength(500)->columnSpanFull(),
                    Repeater::make('items')
                        ->label('Products')
                        ->schema([
                            ProductSelect::standalone(modifyQueryUsing: fn ($query) => $query->where('is_active', true))
                                ->required()->live()
                                ->afterStateUpdated(function (Set $set): void {
                                    $set('stock_batch_id', null);
                                    $set('product_serial_id', null);
                                }),
                            Select::make('stock_batch_id')
                                ->label('Lot')
                                ->options(function (Get $get): array {
                                    $branchId = (int) $get('../../branch_id');
                                    $productId = (int) $get('product_id');
                                    if (! $branchId || ! $productId) {
                                        return [];
                                    }

                                    return StockBatch::query()->withoutGlobalScope(BranchScope::class)
                                        ->where('branch_id', $branchId)->where('product_id', $productId)
                                        ->active()->where('available_quantity', '>', 0)
                                        ->orderBy('created_at')
                                        ->get()->mapWithKeys(fn (StockBatch $batch): array => [
                                            $batch->id => $batch->internal_batch_number.' (available: '.$batch->available_quantity.')',
                                        ])->all();
                                })
                                ->searchable()->required()->live()
                                ->afterStateUpdated(fn (Set $set) => $set('product_serial_id', null)),
                            TextInput::make('quantity')->numeric()->minValue(0.0001)->required()->default(1),
                            Select::make('product_serial_id')
                                ->label('Serial number')
                                ->options(function (Get $get): array {
                                    $batchId = (int) $get('stock_batch_id');
                                    $branchId = (int) $get('../../branch_id');
                                    if (! $batchId || ! $branchId) {
                                        return [];
                                    }

                                    return ProductSerial::query()->withoutGlobalScope(BranchScope::class)
                                        ->where('stock_batch_id', $batchId)->where('branch_id', $branchId)
                                        ->available()->orderBy('serial_number')->pluck('serial_number', 'id')->all();
                                })
                                ->searchable()
                                ->visible(fn (Get $get): bool => (bool) Product::find((int) $get('product_id'))?->is_serial_tracked)
                                ->required(fn (Get $get): bool => (bool) Product::find((int) $get('product_id'))?->is_serial_tracked),
                        ])->columns(2)->defaultItems(1)->minItems(1)->columnSpanFull(),
                ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('Withdrawal #')->sortable(),
            TextColumn::make('created_at')->label('Date')->dateTime()->sortable(),
            TextColumn::make('branch.name')->label('Branch'),
            TextColumn::make('recipient_name')->label('Recipient')->searchable(),
            TextColumn::make('reason')->formatStateUsing(fn (string $state): string => StockWithdrawalService::REASONS[$state] ?? $state),
            TextColumn::make('items_summary')->label('Products and quantities')
                ->state(fn (StockWithdrawal $record): string => $record->items->map(
                    fn ($item): string => $item->product_name.' × '.$item->quantity
                        .($item->batch ? ' ('.$item->batch->internal_batch_number.')' : '')
                        .($item->serial ? ' ['.$item->serial->serial_number.']' : '')
                )->implode(', '))->wrap(),
            TextColumn::make('performed_by_name')->label('Performed by'),
            TextColumn::make('note')->wrap()->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            TableFilters::date('created_at', 'Date'),
            TableFilters::branch(),
            SelectFilter::make('reason')->options(StockWithdrawalService::REASONS),
            TableFilters::text('recipient', 'Recipient', 'recipient_name', 'Who took the stock'),
            TableFilters::text('performed_by', 'Performed by', 'performed_by_name'),
        ])->defaultSort('created_at', 'desc')->recordUrl(null);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockWithdrawals::route('/'),
            'create' => CreateStockWithdrawal::route('/create'),
        ];
    }
}
