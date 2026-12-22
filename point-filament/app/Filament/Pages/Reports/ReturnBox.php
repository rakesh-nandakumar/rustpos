<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Resources\ReturnResource;
use App\Filament\Support\ReportDateRange;
use App\Models\Catalog\Product;
use App\Models\Returns\ReturnItem;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/** A view over existing return lines; held goods are never available stock. */
class ReturnBox extends ReportPage
{
    protected static string|\UnitEnum|null $navigationGroup = 'Sales';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $navigationLabel = 'Return Box';

    protected static ?string $title = 'Return Box';

    protected static ?string $slug = 'return-box';

    protected static ?int $navigationSort = 41;

    public static function moduleKey(): string
    {
        return 'isms_return_box';
    }

    public function canExport(): bool
    {
        return static::canAccess() && parent::canExport();
    }

    public function hasDateFilters(): bool
    {
        return true;
    }

    public function reportDescription(): string
    {
        return 'Returned goods held separately, including unused items. These items are outside saleable stock. This list includes all dates and follows the existing branch and return ownership restrictions. Damaged goods continue through the existing damage process.';
    }

    protected function reportQuery(): Builder
    {
        abort_unless(static::canAccess(), 403);

        return ReturnItem::where('is_in_return_box', true)->fromActiveReturn()
            ->whereHas('returnDoc', fn ($q) => $q
                ->when(! ReturnResource::canViewAll(), fn ($q) => $q->where('created_by', Auth::id())))
            ->with(['returnDoc.branch', 'invoice' => fn ($q) => $q->withTrashed(), 'invoiceItem', 'product', 'unit', 'stockBatch', 'serial', 'reason']);
    }

    protected function tableFilters(): array
    {
        return [
            ReportDateRange::filter()->query(fn (Builder $query, array $data): Builder => $query->whereHas('returnDoc', fn ($q) => ReportDateRange::apply($q, $data, 'returns.created_at'))),
            Filter::make('product')->schema([
                Select::make('id')->label('Product')->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => Product::withTrashed()->where('name', 'like', '%'.$search.'%')->limit(50)->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn ($value): ?string => Product::withTrashed()->find($value)?->name),
            ])->query(fn (Builder $query, array $data): Builder => $query->when(filled($data['id'] ?? null), fn ($q) => $q->where('product_id', $data['id']))),
            SelectFilter::make('branch_id')
                ->label('Branch')
                ->visible(fn (): bool => $this->shouldShowBranchFilter())
                ->relationship('returnDoc.branch', 'name')
                ->searchable()
                ->preload()
                ->query(fn (Builder $query, array $data): Builder => $query->when(filled($data['value'] ?? null), fn ($q) => $q->whereHas('returnDoc', fn ($qq) => $qq->where('branch_id', $data['value'])))),
            SelectFilter::make('invoice_id')
                ->label('Invoice')
                ->relationship('invoice', 'invoice_number')
                ->searchable()
                ->preload()
                ->query(fn (Builder $query, array $data): Builder => $query->when(filled($data['value'] ?? null), fn ($q) => $q->where('invoice_id', $data['value']))),
            SelectFilter::make('return_reason_id')
                ->label('Return reason')
                ->relationship('reason', 'name')
                ->searchable()
                ->preload()
                ->query(fn (Builder $query, array $data): Builder => $query->when(filled($data['value'] ?? null), fn ($q) => $q->where('return_reason_id', $data['value']))),
        ];
    }

    public function table(Table $table): Table
    {
        return $this->baseTable($table)
            ->headerActions([])
            ->columns([
                TextColumn::make('returnDoc.return_number')->label('Return Number')->searchable(),
                TextColumn::make('returnDoc.created_at')->label('Date')->dateTime(),
                TextColumn::make('invoice.invoice_number')->label('Invoice')->searchable(),
                TextColumn::make('invoiceItem.product_name')->label('Product')
                    ->state(fn (ReturnItem $record): string => $record->invoiceItem?->product_name ?? $record->product?->name ?? 'Unlisted item')->searchable(),
                TextColumn::make('returnDoc.branch.name')->label('Branch'),
                TextColumn::make('quantity')->numeric(4)->suffix(fn (ReturnItem $record): string => ' '.($record->unit?->code ?? 'units')),
                TextColumn::make('stockBatch.internal_batch_number')->label('Batch')->placeholder('—'),
                TextColumn::make('serial.serial_number')->label('Serial')->placeholder('—'),
                TextColumn::make('reason.name')->label('Reason')->placeholder('—'),
                TextColumn::make('reason_note')->label('Why not restocked')->wrap()->searchable()->placeholder('—'),
                TextColumn::make('returnDoc.note')->label('Note')->wrap()->placeholder('—'),
            ])->recordActions([
                Action::make('view')->label('View return')->icon('heroicon-m-eye')
                    ->visible(fn (ReturnItem $record): bool => ReturnResource::canViewAny() && ReturnResource::canView($record->returnDoc))
                    ->url(fn (ReturnItem $record): string => ReturnResource::getUrl('view', ['record' => $record->return_id])),
            ])->defaultSort('id', 'desc');
    }

    public function summary(): array
    {
        $query = $this->filteredQuery();

        return ['Held Items' => (string) $query->clone()->count(), 'Held Quantity' => number_format((float) $query->clone()->sum('quantity'), 4)];
    }

    public function columns(): array
    {
        return ['return' => 'Return Number', 'product' => 'Product', 'quantity' => 'Quantity'];
    }

    protected function exportRow(Model $record): array
    {
        return ['return' => $record->returnDoc->return_number, 'product' => $record->invoiceItem?->product_name ?? $record->product?->name, 'quantity' => $record->quantity];
    }

    public function csvFilename(): string
    {
        return 'return-box.csv';
    }

    protected function receiptLine(Model $record): array
    {
        return ['label' => $record->invoiceItem?->product_name ?? $record->product?->name ?? 'Unlisted item', 'value' => $record->quantity];
    }
}
