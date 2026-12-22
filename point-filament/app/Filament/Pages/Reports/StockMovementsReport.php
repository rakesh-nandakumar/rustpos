<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Lookups\MovementType;
use App\Models\StockMovement;
use App\Support\Quantity;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class StockMovementsReport extends ReportPage
{
    protected static ?int $navigationSort = 5;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?string $navigationLabel = 'Stock Movements Report';

    protected static ?string $slug = 'reports/stock-movements';

    protected static ?string $title = 'Stock Movements Report';

    public static function moduleKey(): string
    {
        return 'isms_bin_card';
    }

    public function csvFilename(): string
    {
        return 'stock-movements-report.csv';
    }

    public function columns(): array
    {
        return [
            'date' => 'Date',
            'product' => 'Product',
            'branch' => 'Branch',
            'to_branch' => 'To Branch',
            'transfer_type' => 'Transfer Type',
            'movement_type' => 'Movement Type',
            'qty_change' => 'Qty Change',
            'qty_after' => 'Qty After',
            'reference' => 'Reference',
            'recorded_by' => 'Recorded By',
        ];
    }

    public function reportDescription(): string
    {
        return 'The bin card is the complete history of every stock movement for each product — receipts, sales, returns, adjustments, transfers and damages, in date order, with the quantity remaining after each movement. Nothing here can be edited; it is the audit trail of your stock. Filter by movement type, product or reference, search, and export for your records.';
    }

    public function columnLegend(): array
    {
        return [
            'date' => 'The date and time the stock movement was recorded.',
            'product' => 'The product whose stock was affected.',
            'branch' => 'The branch where the movement occurred.',
            'to_branch' => 'The destination branch for transfer movements (shows external entity name for external transfers).',
            'transfer_type' => 'The transfer type for transfer movements — internal (between branches) or external (outside system).',
            'movement_type' => 'The movement type — receipt, sale, return, adjustment, transfer or damage.',
            'qty_change' => 'How much the stock changed. Positive means stock increased, negative means it decreased.',
            'qty_after' => 'The quantity remaining after this movement.',
            'reference' => 'The related document number, such as an invoice, GRN or transfer ID.',
            'recorded_by' => 'The user who recorded this movement.',
        ];
    }

    protected function reportQuery(): Builder
    {
        return StockMovement::query()
            ->when($this->branchFilter(), fn ($q, $branchId) => $q->where('branch_id', $branchId))
            ->with(['product:id,name', 'branch:id,name', 'movementType:id,name', 'creator:id,name'])
            ->with('reference')
            ->orderByDesc('created_at');
    }

    protected function tableFilters(): array
    {
        return [
            ReportDateRange::filter(),
            SelectFilter::make('branch')
                ->label('Branch')
                ->visible(fn (): bool => $this->shouldShowBranchFilter())
                ->options(function () {
                    $branches = Branch::query()->orderBy('name')->get(['id', 'name']);
                    $options = ['all' => 'All branches'];
                    foreach ($branches as $branch) {
                        $options[$branch->id] = $branch->name;
                    }

                    return $options;
                })
                ->default('all')
                ->query(fn ($query) => $query),
            SelectFilter::make('movement_type')
                ->label('Movement Type')
                ->options(MovementType::query()->pluck('name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('product')
                ->label('Product')
                ->options(Product::query()->pluck('name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            Filter::make('reference')
                ->label('Reference')
                ->form([
                    TextInput::make('value')
                        ->label('Reference')
                        ->placeholder('Search reference...'),
                ])
                ->query(fn ($query) => $query),
            Filter::make('to_branch')
                ->label('To Branch')
                ->form([
                    TextInput::make('value')
                        ->label('To Branch')
                        ->placeholder('Search destination branch...'),
                ])
                ->query(function (Builder $query, array $data) {
                    if (isset($data['value']) && filled($data['value'])) {
                        $query->whereHas('reference', function ($q) use ($data) {
                            $q->where(function ($subQuery) use ($data) {
                                $subQuery->where('to_external_name', 'like', '%'.$data['value'].'%')
                                    ->orWhereHas('toBranch', function ($branchQuery) use ($data) {
                                        $branchQuery->where('name', 'like', '%'.$data['value'].'%');
                                    });
                            });
                        });
                    }
                }),
            SelectFilter::make('transfer_type')
                ->label('Transfer Type')
                ->options([
                    'internal' => 'Internal',
                    'external' => 'External',
                ])
                ->query(function (Builder $query, array $data) {
                    if (isset($data['value']) && filled($data['value'])) {
                        $query->whereHas('reference', function ($q) use ($data) {
                            $q->where('transfer_type', $data['value']);
                        });
                    }
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table)
            ->columns([
                TextColumn::make('created_at')->label('Date')->dateTime()->sortable(),
                TextColumn::make('product.name')->label('Product')->searchable(),
                TextColumn::make('branch.name')->label('Branch'),
                TextColumn::make('to_branch_name')->label('To Branch')->placeholder('—'),
                TextColumn::make('transfer_type')->label('Transfer Type')->placeholder('—')->badge(),
                TextColumn::make('movementType.name')->label('Movement Type')->badge(),
                TextColumn::make('quantity_change')
                    ->label('Qty Change')
                    ->formatStateUsing(fn ($state, StockMovement $record): string => Quantity::format($state, $record->unit))
                    ->color(fn (StockMovement $record): string => (float) $record->quantity_change >= 0 ? 'success' : 'danger'),
                TextColumn::make('quantity_after')
                    ->label('Qty After')
                    ->formatStateUsing(fn ($state, StockMovement $record): string => Quantity::format($state, $record->unit)),
                TextColumn::make('reference_number')->label('Reference')->placeholder('—'),
                TextColumn::make('creator.name')->label('Recorded By')->placeholder('—'),
            ])
            ->defaultSort('created_at', 'desc');
    }

    protected function exportRow(Model $record): array
    {
        return [
            'date' => $record->created_at->toDateTimeString(),
            'product' => $record->product?->name ?? '—',
            'branch' => $record->branch?->name ?? '—',
            'to_branch' => $record->to_branch_name ?? '—',
            'transfer_type' => $record->transfer_type ?? '—',
            'movement_type' => $record->movementType?->name ?? '—',
            'qty_change' => $record->quantity_change,
            'qty_after' => $record->quantity_after,
            'reference' => $record->reference_number ?? '—',
            'recorded_by' => $record->creator?->name ?? '—',
        ];
    }

    public function summary(): array
    {
        $records = $this->filteredQuery()->get();

        $totalMovements = $records->count();
        $totalIn = $records->where('quantity_change', '>', 0)->sum('quantity_change');
        $totalOut = abs($records->where('quantity_change', '<', 0)->sum('quantity_change'));

        return [
            'Total movements' => (string) $totalMovements,
            'Total stock in' => number_format($totalIn, 2),
            'Total stock out' => number_format($totalOut, 2),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        return [
            'label' => $record->created_at->format('d/m/y H:i').' '.$record->product?->name.' — '.$record->movementType?->name,
            'value' => number_format($record->quantity_change, 2),
        ];
    }

    protected function receiptTotals(): array
    {
        $records = $this->filteredQuery()->get();
        $totalIn = $records->where('quantity_change', '>', 0)->sum('quantity_change');
        $totalOut = abs($records->where('quantity_change', '<', 0)->sum('quantity_change'));

        return [
            ['label' => 'Total movements', 'value' => (string) $records->count()],
            ['label' => 'Total stock in', 'value' => number_format($totalIn, 2)],
            ['label' => 'Total stock out', 'value' => number_format($totalOut, 2)],
        ];
    }
}
