<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Sales\InvoiceItem;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use App\Services\MissingCostService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class MissingCostReport extends ReportPage
{
    protected static ?int $navigationSort = 18;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static ?string $navigationLabel = 'Missing Cost Report';

    protected static ?string $title = 'Missing Cost Report';

    protected static ?string $slug = 'reports/missing-cost';

    public static function moduleKey(): string
    {
        return 'reports_missing_cost';
    }

    public static function canAccess(): bool
    {
        return parent::canAccess() && app(CostTracking::class)->enabled();
    }

    public function canExport(): bool
    {
        return static::canAccess() && parent::canExport();
    }

    public function reportDescription(): string
    {
        return 'Sold invoice lines with an unknown original purchase cost. Their original net selling value is assumed COGS in Gross Profit and Net Profit, making affected results Estimated. Record the verified cost per sold unit to resolve a line. Cost corrections require Missing Cost Report edit permission.';
    }

    protected function reportQuery(): Builder
    {
        $query = app(MissingCostService::class)->query($this->branchFilter());

        // Filter by Min Net Sales (calculated field)
        $filterState = $this->getTableFilterState('min_net_sales') ?? [];
        $minNetSales = $filterState['value'] ?? null;
        if (filled($minNetSales) && $minNetSales > 0) {
            $query->where(function ($q) use ($minNetSales) {
                $ids = $q->get()->filter(function ($item) use ($minNetSales) {
                    return app(MissingCostService::class)->amounts($item)['net_sales'] >= (float) $minNetSales;
                })->pluck('id');
                $q->whereIn('id', $ids);
            });
        }

        // Filter by Min Assumed COGS (calculated field)
        $filterState = $this->getTableFilterState('min_assumed_cogs') ?? [];
        $minAssumedCogs = $filterState['value'] ?? null;
        if (filled($minAssumedCogs) && $minAssumedCogs > 0) {
            $query->where(function ($q) use ($minAssumedCogs) {
                $ids = $q->get()->filter(function ($item) use ($minAssumedCogs) {
                    return app(MissingCostService::class)->amounts($item)['assumed_cogs'] >= (float) $minAssumedCogs;
                })->pluck('id');
                $q->whereIn('id', $ids);
            });
        }

        return $query;
    }

    protected function tableFilters(): array
    {
        return [ReportDateRange::filter()->query(fn (Builder $query, array $data): Builder => $query->whereHas('invoice', fn ($q) => ReportDateRange::apply($q, $data, 'invoices.created_at'))),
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
                ->query(fn (Builder $query): Builder => $query),
            Filter::make('product')->schema([
                Select::make('id')->label('Product')->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => Product::withTrashed()->where('name', 'like', '%'.$search.'%')->limit(50)->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn ($value): ?string => Product::withTrashed()->find($value)?->name),
            ])->query(fn (Builder $query, array $data): Builder => $query->when(filled($data['id'] ?? null), fn ($q) => $q->where('product_id', $data['id']))),
            Filter::make('min_quantity')
                ->label('Min Quantity')
                ->form([
                    TextInput::make('value')
                        ->label('Min Quantity')
                        ->numeric()
                        ->minValue(0)
                        ->placeholder('No minimum'),
                ])
                ->query(fn (Builder $query, array $data): Builder => $query
                    ->when(isset($data['value']) && $data['value'] > 0, fn (Builder $q) => $q->where('quantity', '>=', $data['value']))),
            Filter::make('min_net_sales')
                ->label('Min Net Sales')
                ->form([
                    TextInput::make('value')
                        ->label('Min Net Sales')
                        ->numeric()
                        ->minValue(0)
                        ->placeholder('No minimum'),
                ])
                ->query(fn (Builder $query, array $data): Builder => $query),
            Filter::make('min_assumed_cogs')
                ->label('Min Assumed COGS')
                ->form([
                    TextInput::make('value')
                        ->label('Min Assumed COGS')
                        ->numeric()
                        ->minValue(0)
                        ->placeholder('No minimum'),
                ])
                ->query(fn (Builder $query, array $data): Builder => $query),
        ];
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table)->columns([
            TextColumn::make('invoice.invoice_number')->label('Invoice Number')->searchable(),
            TextColumn::make('invoice.created_at')->label('Date')->dateTime(),
            TextColumn::make('product_name')->label('Product')->searchable(),
            TextColumn::make('invoice.branch.name')->label('Branch'),
            TextColumn::make('quantity')->numeric(4)->suffix(fn (InvoiceItem $record): string => ' '.($record->unit?->code ?? 'units')),
            TextColumn::make('net_sales')->label('Net Selling Amount')->state(fn (InvoiceItem $record) => app(MissingCostService::class)->amounts($record)['net_sales'])->numeric(2),
            TextColumn::make('assumed_cogs')->label('Assumed COGS')->state(fn (InvoiceItem $record) => app(MissingCostService::class)->amounts($record)['assumed_cogs'])->numeric(2),
            TextColumn::make('missing_cost')->label('Missing Cost')->state(fn (): string => 'Unknown')->badge()->color('warning'),
        ])->recordActions([
            Action::make('correctCost')->label('Enter original cost')->icon('heroicon-m-pencil-square')
                ->authorize(fn (): bool => app(MissingCostService::class)->canCorrect())
                ->schema([TextInput::make('unit_cost')->label('Original purchase cost per sold unit')->numeric()->required()->minValue(0)->rule('decimal:0,6')
                    ->prefix(fn (): string => app(CurrentContext::class)->currencySymbol())
                    ->helperText(fn (InvoiceItem $record): string => 'Cost for one '.($record->unit?->name ?? 'unit').' sold on this line. Enter 0 for verified zero cost.')])
                ->action(function (InvoiceItem $record, array $data): void {
                    try {
                        app(MissingCostService::class)->correct($record->id, $data['unit_cost']);
                    } catch (ValidationException $error) {
                        Notification::make()->title('Cost could not be saved')->body(collect($error->errors())->flatten()->implode(' '))->danger()->send();
                        throw $error;
                    }
                    $this->flushCachedTableRecords();
                    Notification::make()->title('Original purchase cost recorded')->success()->send();
                }),
        ])->defaultSort('id', 'desc');
    }

    public function summary(): array
    {
        $items = $this->filteredQuery()->get();
        $affectedSalesValue = $items->sum(fn ($item) => app(MissingCostService::class)->amounts($item)['net_sales']);

        return ['Affected Sales Value' => $this->formatAmount($affectedSalesValue),
            'Affected Items' => (string) $items->count(), 'Affected Quantity' => number_format((float) $items->sum('quantity'), 4),
            'Cost status' => $items->isEmpty() ? 'No missing costs in this period' : 'Estimated'];
    }

    public function columns(): array
    {
        return ['invoice' => 'Invoice Number', 'date' => 'Date', 'product' => 'Product', 'branch' => 'Branch', 'quantity' => 'Quantity', 'unit' => 'Unit',
            'net_sales' => 'Net Selling Amount', 'assumed_cogs' => 'Assumed COGS', 'missing_cost' => 'Missing Cost'];
    }

    protected function exportRow(Model $record): array
    {
        return ['invoice' => $record->invoice->invoice_number, 'date' => $record->invoice->created_at->format('Y-m-d H:i:s'),
            'product' => $record->product_name, 'branch' => $record->invoice->branch?->name,
            'quantity' => $record->quantity, 'unit' => $record->unit?->code,
            ...app(MissingCostService::class)->amounts($record), 'missing_cost' => 'Unknown / Estimated'];
    }

    public function csvFilename(): string
    {
        return 'missing-cost.csv';
    }

    protected function receiptLine(Model $record): array
    {
        return ['label' => $record->invoice->invoice_number.' / '.$record->product_name,
            'value' => $this->formatAmount(app(MissingCostService::class)->amounts($record)['net_sales'])];
    }
}
