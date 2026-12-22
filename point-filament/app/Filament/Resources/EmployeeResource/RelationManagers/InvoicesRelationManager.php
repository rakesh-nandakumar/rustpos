<?php

namespace App\Filament\Resources\EmployeeResource\RelationManagers;

use App\Filament\Pages\Hris\EmployeeInvoices;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\EmployeeResource\Pages\ViewEmployee;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Support\Perm;
use App\Filament\Support\TableFilters;
use App\Filament\Support\TillFilter;
use App\Models\Sales\Invoice;
use App\Services\CurrentContext;
use App\Support\EmployeeCommission;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * The invoices an employee was on, on their page in Employee Master: each
 * with their share of it and the commission it earned them. Read-only, and
 * voided invoices are left out. See App\Support\EmployeeCommission.
 */
class InvoicesRelationManager extends RelationManager
{
    protected static string $relationship = 'invoices';

    protected static ?string $title = 'Invoices';

    protected static ?string $recordTitleAttribute = 'invoice_number';

    // No Invoice policy exists; who may see this is decided below.
    protected static bool $shouldSkipAuthorization = true;

    /** Whether the viewer may open invoices, worked out once per request. */
    private ?array $invoiceAccess = null;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $pageClass === ViewEmployee::class && EmployeeResource::canView($ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        $currency = fn (): string => app(CurrentContext::class)->currencyCode();
        $pivot = fn (Invoice $record, string $column): mixed => $record->pivot?->{$column} ?? $record->getAttribute('pivot_'.$column);

        return $table
            ->recordTitleAttribute('invoice_number')
            ->columns([
                TextColumn::make('created_at')->label('Date')->dateTime()
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('invoices.created_at', $direction)),
                TextColumn::make('invoice_number')->label('Invoice')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('invoices.invoice_number', 'like', "%{$search}%"))
                    ->url(fn (Invoice $record): ?string => $this->invoiceUrl($record)),
                TextColumn::make('branch.name')->label('Branch')->placeholder('—'),
                TextColumn::make('net_total')->label('Invoice Total')->money($currency)->alignEnd(),
                TextColumn::make('employees_on_sale')->label('Employees on Sale')
                    ->state(fn (Invoice $record): int => (int) $pivot($record, 'contributor_count'))->alignEnd(),
                TextColumn::make('share')->label('Their Share')
                    ->state(fn (Invoice $record): float => EmployeeCommission::share($record->net_total, $pivot($record, 'contributor_count')))
                    ->money($currency)->alignEnd(),
                TextColumn::make('rate')->label('Rate')
                    ->state(fn (Invoice $record): ?float => $pivot($record, 'commission_rate') === null ? null : (float) $pivot($record, 'commission_rate'))
                    ->formatStateUsing(fn ($state): string => EmployeeInvoices::percent((float) $state))
                    ->placeholder('—')->alignEnd(),
                TextColumn::make('commission')->label('Commission')
                    ->state(fn (Invoice $record): float => EmployeeCommission::commission($record->net_total, $pivot($record, 'contributor_count'), $pivot($record, 'commission_rate')))
                    ->formatStateUsing(fn ($state): string => EmployeeInvoices::money((float) $state))
                    ->alignEnd(),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('branch:id,name'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('invoices.created_at')->orderByDesc('invoices.id'))
            ->filters([
                TableFilters::date('invoices.created_at', 'Date'),
                TillFilter::make(fn (Builder $query, int $till) => $query->where('invoices.till_id', $till)),
            ])
            ->recordActions([])
            ->toolbarActions([])
            ->headerActions([])
            ->emptyStateHeading('No invoices yet')
            ->emptyStateDescription('Sales this employee is selected on at the till appear here.');
    }

    /** The invoice's page, when the viewer may open it (InvoiceResource::canView()). */
    private function invoiceUrl(Invoice $record): ?string
    {
        $access = $this->invoiceAccess ??= ['view' => Perm::can('isms_invoices', 'view'), 'all' => InvoiceResource::canViewAll()];

        if (! $access['view'] || (! $access['all'] && (int) $record->created_by !== (int) Auth::id())) {
            return null;
        }

        return InvoiceResource::getUrl('view', ['record' => $record]);
    }
}
