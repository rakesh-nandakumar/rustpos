<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Support\ReportDateRange;
use App\Filament\Support\TillFilter;
use App\Models\Branch;
use App\Models\Catalog\UnlistedItemCode;
use App\Models\Sales\InvoiceItem;
use App\Services\CurrentContext;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What was sold off-book: every unlisted line, by the unlisted item code it was
 * rung up with ("*1 Stationery", "*2 Cosmetics" …), plus the lines with no
 * code. It is what the shop reconciles its stock against - these sales moved
 * no stock, so the shelf is short by exactly what this report says.
 *
 * A code linked to a catalogue product (the Visvam "2 COSMETIC ITEM" kind of
 * stand-in) also counts that product's ordinary sales under it, so the figure
 * covers what was sold the old way and the new way alike.
 *
 * Voided (deleted) invoices are left out. Returns are not netted off.
 */
class UnlistedItemSalesReport extends ReportPage
{
    protected static ?int $navigationSort = 12;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedHashtag;

    protected static ?string $navigationLabel = 'Unlisted Item Sales';

    protected static ?string $title = 'Unlisted Item Sales';

    protected static ?string $slug = 'reports/unlisted-item-sales';

    /** @var Collection<int, UnlistedItemCode>|null */
    private ?Collection $codes = null;

    public static function moduleKey(): string
    {
        return 'reports_unlisted_sales';
    }

    public function csvFilename(): string
    {
        return 'unlisted-item-sales-'.$this->mode().'.csv';
    }

    public function reportDescription(): string
    {
        return 'What was sold as unlisted items, by the unlisted item code it was rung up with (*1, *2 …), and the unlisted items sold without a code. These sales moved no stock, so use this report to reconcile stock. A code linked to a product also counts that product\'s sales. Voided invoices are left out; returns are not deducted. Choose "By day" for a day-by-day breakdown, or "Every sale" for each line.';
    }

    /** 'code', 'day' or 'lines'. */
    public function mode(): string
    {
        $view = $this->getTableFilterState('view')['value'] ?? 'code';

        return in_array($view, ['code', 'day', 'lines'], true) ? $view : 'code';
    }

    public function columns(): array
    {
        return match ($this->mode()) {
            'lines' => [
                'sold_at' => 'Date', 'invoice_number' => 'Invoice', 'code' => 'Code', 'item' => 'Item',
                'category' => 'Category', 'quantity' => 'Quantity', 'unit_price' => 'Unit Price',
                'discount' => 'Discount', 'net' => 'Net Amount',
            ],
            'day' => [
                'sold_on' => 'Date', 'code' => 'Code', 'name' => 'Name', 'bills' => 'Bills',
                'quantity' => 'Quantity', 'gross' => 'Gross', 'discount' => 'Discount', 'net' => 'Net Amount',
            ],
            default => [
                'code' => 'Code', 'name' => 'Name', 'category' => 'Category', 'bills' => 'Bills', 'lines' => 'Lines',
                'quantity' => 'Quantity', 'gross' => 'Gross', 'discount' => 'Discount', 'net' => 'Net Amount',
                'last_sold' => 'Last Sold',
            ],
        };
    }

    public function columnLegend(): array
    {
        return [
            'code' => 'The unlisted item code the line was rung up with. "No code" is an unlisted item typed in without one.',
            'name' => 'The code\'s name in Master Data → Unlisted Item Codes (each sale may have been renamed at the till).',
            'category' => 'The main and sub category the code is filed under.',
            'bills' => 'How many invoices sold it.',
            'lines' => 'How many invoice lines sold it.',
            'quantity' => 'The total quantity sold.',
            'gross' => 'Quantity × unit price, before discounts.',
            'discount' => 'The line discounts given.',
            'net' => 'What was charged: gross less discount.',
            'last_sold' => 'When it was last sold in the period.',
        ];
    }

    public function table(Table $table): Table
    {
        $money = fn (): string => app(CurrentContext::class)->currencyCode();

        return $this->baseTable($table)
            // Grouped rows have no key of their own to sort by.
            ->defaultKeySort(fn (): bool => $this->mode() === 'lines')
            ->emptyStateHeading('No unlisted item sales in this period')
            ->columns([
                TextColumn::make('sold_at')->label('Date')->dateTime('d M Y, H:i')
                    ->visible(fn (): bool => $this->mode() === 'lines'),
                TextColumn::make('sold_on')->label('Date')->date('d M Y')
                    ->visible(fn (): bool => $this->mode() === 'day'),
                TextColumn::make('invoice_number')->label('Invoice')
                    ->visible(fn (): bool => $this->mode() === 'lines'),
                TextColumn::make('code')->label('Code')->badge()->fontFamily('mono')
                    ->state(fn (Model $record): string => $this->codeText($record->code_id)),
                TextColumn::make('product_name')->label('Item')
                    ->description(fn (Model $record): ?string => $record->is_unlisted ? null : 'Sold as the linked product')
                    ->visible(fn (): bool => $this->mode() === 'lines'),
                TextColumn::make('name')->label('Name')
                    ->state(fn (Model $record): string => $this->codeName($record->code_id))
                    ->visible(fn (): bool => $this->mode() !== 'lines'),
                TextColumn::make('category')->label('Category')->placeholder('—')
                    ->state(fn (Model $record): string => $this->codeCategory($record->code_id))
                    ->visible(fn (): bool => $this->mode() !== 'day'),
                TextColumn::make('bills')->label('Bills')->numeric()
                    ->visible(fn (): bool => $this->mode() !== 'lines'),
                TextColumn::make('line_count')->label('Lines')->numeric()
                    ->visible(fn (): bool => $this->mode() === 'code'),
                TextColumn::make('quantity')->label('Quantity')->numeric(fn (Model $record): int => $this->decimals($record->quantity)),
                TextColumn::make('unit_price')->label('Unit Price')->money($money)
                    ->visible(fn (): bool => $this->mode() === 'lines'),
                TextColumn::make('gross')->label('Gross')->money($money)
                    ->visible(fn (): bool => $this->mode() !== 'lines'),
                TextColumn::make('discount')->label('Discount')->money($money),
                TextColumn::make('net')->label('Net Amount')->money($money)->weight('semibold'),
                TextColumn::make('last_sold')->label('Last Sold')->dateTime('d M Y, H:i')
                    ->visible(fn (): bool => $this->mode() === 'code'),
            ]);
    }

    public function getTableRecordKey(Model|array $record): string
    {
        $get = fn (string $key) => is_array($record) ? ($record[$key] ?? null) : $record->{$key};

        return match ($this->mode()) {
            'lines' => (string) $get('id'),
            'day' => $get('sold_on').'_'.($get('code_id') ?? 'none'),
            default => (string) ($get('code_id') ?? 'none'),
        };
    }

    protected function reportQuery(): Builder
    {
        $tenantId = app(CurrentContext::class)->tenantId();
        $branchId = $this->branchFilter();
        $codeFilter = $this->getTableFilterState('code')['value'] ?? null;
        $codeKey = 'COALESCE(invoice_items.unlisted_item_code_id, linked_codes.id)';

        $query = InvoiceItem::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            // A catalogue line counts under a code when the code is linked to
            // its product.
            ->leftJoin('unlisted_item_codes as linked_codes', function (JoinClause $join) use ($tenantId): void {
                $join->on('linked_codes.product_id', '=', 'invoice_items.product_id')
                    ->where('invoice_items.is_unlisted', false)
                    ->where('linked_codes.tenant_id', $tenantId);
            })
            ->where('invoices.tenant_id', $tenantId)
            ->whereNull('invoices.deleted_at')
            ->whereIn('invoices.branch_id', app(CurrentContext::class)->branches()->pluck('id'))
            ->when($branchId, fn (Builder $q) => $q->where('invoices.branch_id', $branchId))
            ->where(function (Builder $q): void {
                // Unlisted lines - but not gift vouchers, which ride as one.
                $q->where(fn (Builder $u) => $u->where('invoice_items.is_unlisted', true)->whereNull('invoice_items.voucher_id'))
                    ->orWhereNotNull('linked_codes.id');
            })
            ->when($codeFilter === 'none', fn (Builder $q) => $q->whereRaw("{$codeKey} IS NULL"))
            ->when(filled($codeFilter) && $codeFilter !== 'none', fn (Builder $q) => $q->whereRaw("{$codeKey} = ?", [(int) $codeFilter]));

        return match ($this->mode()) {
            'lines' => $query
                ->select([
                    'invoice_items.id', 'invoice_items.product_name', 'invoice_items.is_unlisted',
                    'invoice_items.quantity', 'invoice_items.unit_price',
                    'invoice_items.discount_amount as discount', 'invoice_items.line_total as net',
                    'invoices.invoice_number', 'invoices.created_at as sold_at',
                ])
                ->selectRaw("{$codeKey} as code_id")
                ->orderByDesc('invoices.created_at'),
            'day' => $query
                ->selectRaw("DATE(invoices.created_at) as sold_on, {$codeKey} as code_id")
                ->selectRaw(self::TOTALS)
                ->groupByRaw("DATE(invoices.created_at), {$codeKey}")
                ->orderByDesc('sold_on')
                ->orderByDesc('net'),
            default => $query
                ->selectRaw("{$codeKey} as code_id")
                ->selectRaw(self::TOTALS)
                ->selectRaw('COUNT(*) as line_count, MAX(invoices.created_at) as last_sold')
                ->groupByRaw($codeKey)
                ->orderByDesc('net'),
        };
    }

    private const TOTALS = 'COUNT(DISTINCT invoice_items.invoice_id) as bills, SUM(invoice_items.quantity) as quantity, '
        .'SUM(invoice_items.gross_total) as gross, SUM(invoice_items.discount_amount) as discount, SUM(invoice_items.line_total) as net';

    protected function tableFilters(): array
    {
        return [
            ReportDateRange::filter('invoices.created_at', allowAll: true),
            SelectFilter::make('view')
                ->label('Show')
                ->options(['code' => 'By code', 'day' => 'By day', 'lines' => 'Every sale'])
                ->default('code')
                ->selectablePlaceholder(false)
                ->query(fn (Builder $query): Builder => $query),
            SelectFilter::make('code')
                ->label('Code')
                ->options(fn (): array => ['none' => 'No code (typed in)'] + UnlistedItemCode::query()->orderBy('code')->get(['id', 'code', 'name'])
                    ->mapWithKeys(fn (UnlistedItemCode $c): array => [$c->id => $c->code.' — '.$c->name])->all())
                ->searchable()
                ->query(fn (Builder $query): Builder => $query),
            TillFilter::make(fn (Builder $query, int $till) => $query->where('invoices.till_id', $till)),
            SelectFilter::make('branch')
                ->label('Branch')
                ->visible(fn (): bool => $this->shouldShowBranchFilter())
                ->options(fn (): array => ['all' => 'All branches'] + Branch::query()->orderBy('name')->pluck('name', 'id')->all())
                ->default('all')
                ->query(fn (Builder $query): Builder => $query),
        ];
    }

    protected function exportRow(Model $record): array
    {
        return [
            'sold_at' => $record->sold_at ? Carbon::parse($record->sold_at)->format('Y-m-d H:i') : '',
            'sold_on' => (string) ($record->sold_on ?? ''),
            'invoice_number' => (string) ($record->invoice_number ?? ''),
            'code' => $this->codeText($record->code_id),
            'item' => (string) ($record->product_name ?? ''),
            'name' => $this->codeName($record->code_id),
            'category' => $this->codeCategory($record->code_id),
            'bills' => (int) ($record->bills ?? 0),
            'lines' => (int) ($record->line_count ?? 0),
            'quantity' => round((float) $record->quantity, 4),
            'unit_price' => round((float) ($record->unit_price ?? 0), 2),
            'gross' => round((float) ($record->gross ?? 0), 2),
            'discount' => round((float) ($record->discount ?? 0), 2),
            'net' => round((float) ($record->net ?? 0), 2),
            'last_sold' => $record->last_sold ? Carbon::parse($record->last_sold)->format('Y-m-d H:i') : '',
        ];
    }

    public function summary(): array
    {
        $rows = $this->rows();
        $net = array_sum(array_column($rows, 'net'));
        $discount = array_sum(array_column($rows, 'discount'));

        return [
            'Quantity Sold' => number_format(array_sum(array_column($rows, 'quantity')), 2),
            'Discount' => $this->formatAmount($discount),
            'Net Amount' => $this->formatAmount($net),
            'Codes Sold' => (string) collect($rows)->pluck('code')->unique()->count(),
        ];
    }

    protected function receiptLine(Model $record): array
    {
        $row = $this->exportRow($record);
        $label = trim(($row['sold_on'] ?: $row['sold_at']).' '.$row['code'].' '.($row['item'] ?: $row['name']));

        return [
            'label' => $label.' × '.rtrim(rtrim(number_format($row['quantity'], 4, '.', ''), '0'), '.'),
            'value' => $this->formatAmount($row['net']),
        ];
    }

    protected function receiptTotals(): array
    {
        $rows = $this->rows();

        return [
            ['label' => 'Net Amount', 'value' => $this->formatAmount(array_sum(array_column($rows, 'net')))],
        ];
    }

    private function code(mixed $id): ?UnlistedItemCode
    {
        $this->codes ??= UnlistedItemCode::query()->with(['mainCategory:id,name', 'subCategory:id,name'])->get()->keyBy('id');

        return $id === null ? null : $this->codes->get((int) $id);
    }

    private function codeText(mixed $id): string
    {
        return $id === null ? 'No code' : ($this->code($id)?->code ?? '#'.$id);
    }

    private function codeName(mixed $id): string
    {
        return $id === null ? 'Unlisted items typed in' : ($this->code($id)?->name ?? '');
    }

    private function codeCategory(mixed $id): string
    {
        return $this->code($id)?->categoryLabel() ?? '';
    }

    private function decimals(mixed $quantity): int
    {
        $q = (float) $quantity;

        return abs($q - round($q)) < 0.00005 ? 0 : 2;
    }
}
