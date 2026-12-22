<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Filament\Support\TillFilter;
use App\Models\Branch;
use App\Models\Sales\InvoiceItem;
use App\Services\CurrentContext;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Item Discount Wise Sales Report - Shows sales aggregated by discount type.
 * Displays sales data grouped by discount type and discount value.
 */
class ItemDiscountWiseSalesReport extends ReportPage
{
    protected static ?int $navigationSort = 11;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?string $navigationLabel = 'Discount Report';

    protected static ?string $slug = 'reports/discount-report';

    protected static ?string $title = 'Discount Report';

    public static function moduleKey(): string
    {
        return 'reports_item_discount_wise_sales';
    }

    public function csvFilename(): string
    {
        return 'item-discount-wise-sales-report.csv';
    }

    public function reportDescription(): string
    {
        return 'This report shows sales aggregated by discount type and discount value. It displays the discount type, discount value, number of items sold with that discount, total sales value, total discount amount, and average discount percentage.';
    }

    public function columns(): array
    {
        return [
            'discount_type' => 'Discount Type',
            'discount_value' => 'Discount Value',
            'items_count' => 'Items Count',
            'sales_value' => 'Sales Value',
            'discount_amount' => 'Discount Amount',
            'avg_discount_percent' => 'Avg Discount %',
        ];
    }

    public function columnLegend(): array
    {
        return [
            'discount_type' => 'The type of discount applied (e.g., percentage, fixed amount, bundle).',
            'discount_value' => 'The value of the discount (e.g., 10%, Rs. 100).',
            'items_count' => 'The number of items sold with this discount.',
            'sales_value' => 'The total sales value before discount.',
            'discount_amount' => 'The total discount amount given.',
            'avg_discount_percent' => 'The average discount percentage across all items.',
        ];
    }

    public function hasDateFilters(): bool
    {
        return true;
    }

    public function getTableRecordKey(Model|array $record): string
    {
        if (is_array($record)) {
            return ($record['discount_type'] ?? '').'_'.($record['discount_value'] ?? '');
        }

        return ($record->discount_type ?? '').'_'.($record->discount_value ?? '');
    }

    protected function reportQuery(): Builder
    {
        $bounds = ReportDateRange::bounds($this->getTableFilterState('date') ?? []);
        $tenantId = app(CurrentContext::class)->tenantId();

        $discountType = $this->getTableFilterState('discount_type')['value'] ?? null;
        $discountValueMin = $this->getTableFilterState('discount_value_min')['value'] ?? null;
        $discountValueMax = $this->getTableFilterState('discount_value_max')['value'] ?? null;

        $query = InvoiceItem::query()
            ->selectRaw('
                invoice_items.discount_type,
                invoice_items.discount_value,
                COUNT(*) as items_count,
                SUM(invoice_items.quantity * invoice_items.unit_price) as sales_value,
                SUM(invoice_items.discount_amount) as discount_amount,
                AVG(CASE WHEN invoice_items.unit_price > 0 THEN (invoice_items.discount_amount / (invoice_items.quantity * invoice_items.unit_price)) * 100 ELSE 0 END) as avg_discount_percent
            ')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.tenant_id', $tenantId)
            ->whereNull('invoices.deleted_at')
            ->whereNotNull('invoice_items.discount_type')
            ->when($discountType, fn ($q) => $q->where('invoice_items.discount_type', $discountType))
            ->when($discountValueMin, fn ($q) => $q->where('invoice_items.discount_value', '>=', $discountValueMin))
            ->when($discountValueMax, fn ($q) => $q->where('invoice_items.discount_value', '<=', $discountValueMax))
            ->groupBy('invoice_items.discount_type', 'invoice_items.discount_value');

        if ($bounds !== null) {
            [$from, $to] = $bounds;
            if ($from->year > 1) {
                $query->where('invoices.created_at', '>=', $from);
            }
            if ($to->year < 9999) {
                $query->where('invoices.created_at', '<=', $to);
            }
        }

        return $query;
    }

    protected function tableFilters(): array
    {
        return [
            ReportDateRange::filter('invoices.created_at', allowAll: true),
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
            TillFilter::make(fn (Builder $query, int $till) => $query->where('invoices.till_id', $till)),
            SelectFilter::make('discount_type')
                ->label('Discount Type')
                ->options(InvoiceItem::query()->select('discount_type')->distinct()->whereNotNull('discount_type')->where('discount_type', '!=', '')->pluck('discount_type', 'discount_type')->toArray())
                ->searchable()
                ->query(fn ($query) => $query),
            Filter::make('discount_value_min')
                ->label('Min Discount Value')
                ->form([
                    TextInput::make('value')
                        ->label('Min Discount Value')
                        ->numeric()
                        ->placeholder('No minimum'),
                ])
                ->query(fn ($query) => $query),
            Filter::make('discount_value_max')
                ->label('Max Discount Value')
                ->form([
                    TextInput::make('value')
                        ->label('Max Discount Value')
                        ->numeric()
                        ->placeholder('No maximum'),
                ])
                ->query(fn ($query) => $query),
            Filter::make('min_items_count')
                ->label('Min Items Count')
                ->form([
                    TextInput::make('value')
                        ->label('Min Items Count')
                        ->numeric()
                        ->minValue(1)
                        ->placeholder('No minimum'),
                ])
                ->query(fn (Builder $query, array $data): Builder => $query
                    ->when(isset($data['value']) && $data['value'] > 0, fn (Builder $q) => $q->having('items_count', '>=', $data['value']))),
        ];
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table)
            ->columns([
                TextColumn::make('discount_type')->label('Discount Type')->searchable()->sortable(),
                TextColumn::make('discount_value')->label('Discount Value')->searchable()->sortable(),
                TextColumn::make('items_count')->label('Items Count')->numeric()->sortable(),
                TextColumn::make('sales_value')->label('Sales Value')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('discount_amount')->label('Discount Amount')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('avg_discount_percent')->label('Avg Discount %')->numeric()->sortable(),
            ]);
    }

    protected function exportRow(Model $record): array
    {
        return [
            'discount_type' => $record->discount_type ?? '—',
            'discount_value' => $record->discount_value ?? '—',
            'items_count' => (int) ($record->items_count ?? 0),
            'sales_value' => round((float) ($record->sales_value ?? 0), 2),
            'discount_amount' => round((float) ($record->discount_amount ?? 0), 2),
            'avg_discount_percent' => round((float) ($record->avg_discount_percent ?? 0), 2),
        ];
    }

    public function summary(): array
    {
        $rows = $this->rows();

        $totalItems = array_sum(array_column($rows, 'items_count'));
        $totalSales = array_sum(array_column($rows, 'sales_value'));
        $totalDiscount = array_sum(array_column($rows, 'discount_amount'));

        return [
            'Total Items' => number_format($totalItems),
            'Total Sales' => app(CurrentContext::class)->currencySymbol().number_format($totalSales, 2),
            'Total Discount' => app(CurrentContext::class)->currencySymbol().number_format($totalDiscount, 2),
            'Avg Discount %' => $totalSales > 0 ? number_format(($totalDiscount / $totalSales) * 100, 2).'%' : '0%',
        ];
    }

    protected function receiptLine(Model $record): array
    {
        return [
            'label' => ($record->discount_type ?? '—').': '.($record->discount_value ?? '—'),
            'value' => $this->formatAmount((float) ($record->discount_amount ?? 0)),
        ];
    }

    protected function receiptTotals(): array
    {
        $rows = $this->rows();

        $totalDiscount = array_sum(array_column($rows, 'discount_amount'));

        return [
            ['label' => 'Total Discount', 'value' => $this->formatAmount($totalDiscount)],
            ['label' => 'Discount Types', 'value' => (string) count($rows)],
        ];
    }
}
