<?php

namespace App\Filament\Pages\Reports;

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Department;
use App\Models\Inventory\StockBatch;
use App\Models\Lookups\Status;
use App\Services\CostTracking;
use App\Services\CurrentContext;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Ported from ReportController::expiry(). Same bucket thresholds
 * (expired / <=7 critical / <=30 warning / <=90 watch / else ok), same FEFO
 * ordering, same "expired rows always shown regardless of the window" rule,
 * and the same value-at-risk arithmetic.
 *
 * The source computed the window (`days until expiry <= withinDays`, expired
 * always included) in PHP AFTER fetching; here it is pushed into the query so
 * the native table can paginate server-side. The per-row bucket is still
 * derived per record (it drives badge colors, the CSV and the summary).
 *
 * The `reports_expiry` module key is defined in MenuDefinition (source
 * parity, Decision #57), so `reports_expiry.access` is grantable; the
 * `withinDays` window is a live-bound prop rendered above the table.
 */
class ExpiryReport extends ReportPage
{
    protected static ?int $navigationSort = 17;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?string $navigationLabel = 'Expiry Report';

    protected static ?string $slug = 'reports/expiry';

    protected static ?string $title = 'Expiry Report';

    /** The "expiring within (days)" box; null while it is being retyped. */
    public ?int $withinDays = 30;

    public static function moduleKey(): string
    {
        return 'reports_expiry';
    }

    public function csvFilename(): string
    {
        return 'expiry-report.csv';
    }

    public function hasDateFilters(): bool
    {
        return true;
    }

    public function extraFilters(): string
    {
        return '<label class="text-sm">
            <span class="mb-1 block text-gray-500">Show expiring within (days)</span>
            <input type="number" min="0" wire:model.live.debounce.500ms="withinDays"
                   class="fi-input rounded-lg border-gray-300 text-sm dark:bg-gray-800"
                   style="width: 8rem">
        </label>';
    }

    public function columns(): array
    {
        return [
            'product' => 'Product',
            'sku' => 'SKU',
            'department' => 'Department',
            'internal_batch_number' => 'Batch #',
            'branch' => 'Branch',
            'expiry_date' => 'Expiry Date',
            'days_until_expiry' => 'Days Until Expiry',
            'bucket' => 'Status',
            'available_quantity' => 'Available Qty',
            'reserved_quantity' => 'Reserved Qty',
            'unit' => 'Unit',
            ...(app(CostTracking::class)->enabled() ? ['batch_cost' => 'Batch Cost', 'value_at_risk' => 'Value At Risk'] : []),
        ];
    }

    public function reportDescription(): string
    {
        return 'This report shows stock batches that are already expired or due to expire soon, in order of expiry — the most urgent rows appear first. The "Show expiring within (days)" box sets how far ahead to look (30 days by default); expired batches are always listed no matter what is set. The summary cards count batches by urgency and show the total value at risk, so you can see what to sell first or clear out. There is no date range here — the window is the one set in the box.';
    }

    public function columnLegend(): array
    {
        return [
            'product' => 'The name of the product.',
            'sku' => 'The product\'s SKU — its stock-keeping code.',
            'internal_batch_number' => 'The batch of stock this row belongs to.',
            'branch' => 'Which branch is holding this batch.',
            'expiry_date' => 'The date the batch expires.',
            'days_until_expiry' => 'How many days are left before the expiry date; a negative number means it already expired.',
            'bucket' => 'How urgent the batch is: expired, critical (7 days or less), warning (30 days or less), watch (90 days or less) or ok.',
            'available_quantity' => 'How many units are available to sell.',
            'reserved_quantity' => 'How many units are set aside for orders that have been placed.',
            'unit' => 'The unit items are counted in, for example EACH.',
            'batch_cost' => 'What the batch cost per unit.',
            'value_at_risk' => 'Available units times the batch cost — the money tied up in this batch if it is never sold.',
        ];
    }

    protected function reportQuery(): Builder
    {
        $branchId = $this->branchFilter();
        $withinDays = $this->withinDays ?? 30;

        $productId = $this->getTableFilterState('product')['value'] ?? null;
        $status = $this->getTableFilterState('status')['value'] ?? null;
        $departmentId = $this->getTableFilterState('department')['value'] ?? null;
        $mainCategoryId = $this->getTableFilterState('main_category')['value'] ?? null;
        $subCategoryId = $this->getTableFilterState('sub_category')['value'] ?? null;
        $minValueAtRisk = $this->getTableFilterState('min_value_at_risk')['value'] ?? null;
        $maxValueAtRisk = $this->getTableFilterState('max_value_at_risk')['value'] ?? null;

        $query = StockBatch::query()
            ->with([
                'product:id,name,sku,main_category_id,sub_category_id,base_unit_id',
                'product.mainCategory:id,name,department:id,name',
                'product.subCategory:id,name',
                'product.baseUnit:id,code,name',
                'branch:id,name',
                'status:id,code,name,color',
            ])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($productId, fn ($q) => $q->where('product_id', $productId))
            ->when($status, fn ($q) => $q->where('status_id', $status))
            ->when($departmentId, fn ($q) => $q->whereHas('product.mainCategory', fn ($q) => $q->where('department_id', $departmentId)))
            ->when($mainCategoryId, fn ($q) => $q->whereHas('product', fn ($q) => $q->where('main_category_id', $mainCategoryId)))
            ->when($subCategoryId, fn ($q) => $q->whereHas('product', fn ($q) => $q->where('sub_category_id', $subCategoryId)))
            ->whereNotNull('expiry_date')
            ->where(fn ($q) => $q->where('available_quantity', '>', 0)->orWhere('reserved_quantity', '>', 0))
            ->whereHas('status', fn ($q) => $q->whereIn('code', [Status::BATCH_ACTIVE, Status::BATCH_EXPIRED]))
            ->whereDate('expiry_date', '<=', now()->addDays($withinDays))
            ->fefoOrder();

        // Value at risk is calculated as available_quantity * batch_cost.
        // filled(), not !== null: a cleared box arrives as "".
        if (filled($minValueAtRisk)) {
            $query->havingRaw('(available_quantity * COALESCE(batch_cost, 0)) >= ?', [$minValueAtRisk]);
        }
        if (filled($maxValueAtRisk)) {
            $query->havingRaw('(available_quantity * COALESCE(batch_cost, 0)) <= ?', [$maxValueAtRisk]);
        }

        return $query;
    }

    protected function tableFilters(): array
    {
        return [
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
            SelectFilter::make('product')
                ->label('Product')
                ->options(Product::query()->pluck('name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('status')
                ->label('Status')
                ->options(Status::query()->where('context', Status::CTX_STOCK_BATCH)->pluck('name', 'id')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('department')
                ->label('Department')
                ->options(Department::query()->pluck('name', 'id')->toArray())
                ->searchable()
                ->modifyFormFieldUsing(fn (Select $field): Select => $field
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('../main_category.value', null);
                        $set('../sub_category.value', null);
                    }))
                ->query(fn ($query) => $query),
            SelectFilter::make('main_category')
                ->label('Main Category')
                ->modifyFormFieldUsing(fn (Select $field): Select => $field
                    ->key(fn (Get $get): string => 'expiry-category-filter-'.(($get('../department.value') ?: 'all')))
                    ->live()
                    ->options(fn (Get $get): array => MainCategory::query()
                        ->when($get('../department.value'), fn (Builder $query, $departmentId) => $query->where('department_id', $departmentId))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->afterStateUpdated(fn (Set $set) => $set('../sub_category.value', null)))
                ->searchable()
                ->query(fn ($query) => $query),
            SelectFilter::make('sub_category')
                ->label('Sub Category')
                ->modifyFormFieldUsing(fn (Select $field): Select => $field
                    ->key(fn (Get $get): string => 'expiry-subcategory-filter-'.(($get('../main_category.value') ?: 'all')).'-'.(($get('../department.value') ?: 'all')))
                    ->options(fn (Get $get): array => SubCategory::query()
                        ->when($get('../main_category.value'), fn (Builder $query, $categoryId) => $query->where('main_category_id', $categoryId))
                        ->when($get('../department.value'), fn (Builder $query, $departmentId) => $query->where('department_id', $departmentId))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()))
                ->searchable()
                ->query(fn ($query) => $query),
            Filter::make('min_value_at_risk')
                ->label('Min Value At Risk')
                ->form([
                    TextInput::make('value')
                        ->label('Min Value At Risk')
                        ->numeric()
                        ->placeholder('No minimum'),
                ])
                ->query(fn ($query) => $query),
            Filter::make('max_value_at_risk')
                ->label('Max Value At Risk')
                ->form([
                    TextInput::make('value')
                        ->label('Max Value At Risk')
                        ->numeric()
                        ->placeholder('No maximum'),
                ])
                ->query(fn ($query) => $query),
        ];
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table)
            ->columns([
                TextColumn::make('product.name')->label('Product')->searchable(),
                TextColumn::make('product.sku')->label('SKU')->searchable(),
                TextColumn::make('product.mainCategory.department.name')->label('Department')->placeholder('—'),
                TextColumn::make('product.mainCategory.name')->label('Category')->placeholder('—'),
                TextColumn::make('internal_batch_number')->label('Batch #')->searchable()->sortable(),
                TextColumn::make('branch.name')->label('Branch')->placeholder('—'),
                TextColumn::make('expiry_date')->label('Expiry Date')->date()->sortable(),
                TextColumn::make('days_until_expiry')
                    ->label('Days Until Expiry')
                    ->state(fn (StockBatch $record): int => $this->daysUntilExpiry($record)),
                TextColumn::make('bucket')
                    ->label('Status')
                    ->state(fn (StockBatch $record): string => $this->bucketFor($record))
                    ->badge()
                    ->color(fn (StockBatch $record): string => $this->bucketColor($this->bucketFor($record))),
                TextColumn::make('available_quantity')->label('Available Qty')->numeric()->sortable(),
                TextColumn::make('reserved_quantity')->label('Reserved Qty')->numeric(),
                TextColumn::make('unit')->label('Unit')->state(fn (StockBatch $record): string => $record->product?->baseUnit?->code ?? 'EACH'),
                TextColumn::make('batch_cost')->label('Batch Cost')->money(fn () => app(CurrentContext::class)->currencyCode())->placeholder('—'),
                TextColumn::make('value_at_risk')
                    ->label('Value At Risk')
                    ->money(fn () => app(CurrentContext::class)->currencyCode())
                    ->state(fn (StockBatch $record): float => $this->valueAtRisk($record)),
            ]);
    }

    protected function daysUntilExpiry(StockBatch $batch): int
    {
        return (int) now()->diffInDays($batch->expiry_date, false);
    }

    protected function bucketFor(StockBatch $batch): string
    {
        $daysUntil = $this->daysUntilExpiry($batch);

        return match (true) {
            $daysUntil < 0 => 'expired',
            $daysUntil <= 7 => 'critical',
            $daysUntil <= 30 => 'warning',
            $daysUntil <= 90 => 'watch',
            default => 'ok',
        };
    }

    protected function bucketColor(string $bucket): string
    {
        return match ($bucket) {
            'expired' => 'danger',
            'critical' => 'danger',
            'warning' => 'warning',
            'watch' => 'gray',
            default => 'success',
        };
    }

    protected function valueAtRisk(StockBatch $batch): float
    {
        return (float) $batch->available_quantity * (float) ($batch->batch_cost ?? 0);
    }

    protected function exportRow(Model $record): array
    {
        $batch = $record;

        return [
            'product' => $batch->product?->name,
            'sku' => $batch->product?->sku,
            'department' => $batch->product?->mainCategory?->department?->name,
            'internal_batch_number' => $batch->internal_batch_number,
            'branch' => $batch->branch?->name,
            'expiry_date' => $batch->expiry_date?->toDateString(),
            'days_until_expiry' => $this->daysUntilExpiry($batch),
            'bucket' => $this->bucketFor($batch),
            'available_quantity' => (float) $batch->available_quantity,
            'reserved_quantity' => (float) $batch->reserved_quantity,
            'unit' => $batch->product?->baseUnit?->code ?? 'EACH',
            'batch_cost' => (float) ($batch->batch_cost ?? 0),
            'value_at_risk' => $this->valueAtRisk($batch),
        ];
    }

    public function summary(): array
    {
        $rows = $this->filteredQuery()->get()->map(fn (StockBatch $b): array => $this->exportRow($b));
        if (! app(CostTracking::class)->enabled()) {
            return ['Expired' => (string) $rows->where('bucket', 'expired')->count(),
                'Critical (≤7d)' => (string) $rows->where('bucket', 'critical')->count(),
                'Warning (≤30d)' => (string) $rows->where('bucket', 'warning')->count()];
        }

        return [
            'Expired' => $rows->where('bucket', 'expired')->count()
                .' (Rs. '.number_format((float) $rows->where('bucket', 'expired')->sum('value_at_risk'), 2).')',
            'Critical (≤7d)' => $rows->where('bucket', 'critical')->count()
                .' (Rs. '.number_format((float) $rows->where('bucket', 'critical')->sum('value_at_risk'), 2).')',
            'Warning (≤30d)' => $rows->where('bucket', 'warning')->count()
                .' (Rs. '.number_format((float) $rows->where('bucket', 'warning')->sum('value_at_risk'), 2).')',
            'Total value at risk' => 'Rs. '.number_format((float) $rows->sum('value_at_risk'), 2),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        $batch = $record;

        return [
            'label' => ($batch->product?->name ?? '—').' ['.$batch->internal_batch_number.'] · '.($batch->expiry_date?->toDateString() ?? '—'),
            'value' => number_format((float) $batch->available_quantity, 2)
                .(app(CostTracking::class)->enabled() ? ' @ '.$this->formatAmount($batch->batch_cost ?? 0) : ''),
        ];
    }
}
