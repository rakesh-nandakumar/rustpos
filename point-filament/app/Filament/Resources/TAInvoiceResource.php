<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\InvoiceResource\Pages\CreateLegacyInvoice;
use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Filament\Resources\TAInvoiceResource\Pages\ListTAInvoices;
use App\Filament\Resources\TAInvoiceResource\Pages\TillDetails;
use App\Filament\Support\Chip;
use App\Filament\Support\Perm;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TableFilters;
use App\Filament\Support\TillFilter;
use App\Models\Lookups\Status;
use App\Models\Sales\Invoice;
use App\Services\CurrentContext;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class TAInvoiceResource extends Resource
{
    use HasModulePermissions;

    protected static ?string $model = Invoice::class;

    protected static string $permissionModuleKey = 'isms_ta_invoices';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $navigationLabel = 'Archived';

    protected static ?string $modelLabel = 'Archived Invoice';

    protected static ?string $pluralModelLabel = 'Archived Invoices';

    protected static string|\UnitEnum|null $navigationGroup = 'Sales';

    protected static ?int $navigationSort = 11;

    /**
     * In quarantine the archived invoices pages are gone for everyone — only
     * master control can lift that. The Open View till dashboard is a separate
     * permission and stays reachable.
     */
    public static function canViewAny(): bool
    {
        return ! app(CurrentContext::class)->isTaQuarantined()
            && static::hasModulePermission('access');
    }

    public static function getNavigationLabel(): string
    {
        return app(CurrentContext::class)->isTaQuarantined() ? 'Open View' : static::$navigationLabel;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny() || TillDetails::canAccess();
    }

    public static function getNavigationUrl(): string
    {
        return TillDetails::canViewTillDetails()
            ? static::getUrl('index')
            : static::getUrl('hidden');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordUrl(fn (Invoice $record): string => ViewInvoice::getUrl(['record' => $record]))
            ->emptyStateHeading('No archived invoices yet')
            ->emptyStateDescription('Invoices archived from the till, sales orders, or manual entry will appear here.')
            ->description('Invoices archived from the till, sales orders, or manual entry — who bought what, from which branch, what it cost and what has been paid. Search by invoice number or customer, filter by channel, order status, payment status, total or date, sort any column, and export the list to Excel, CSV or PDF. Click a row to view the full invoice, use the row actions to update its order status, or delete an invoice by mistake.')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withTrashed()
                ->when(! Perm::can('isms_ta_invoices', 'view_all'), fn (Builder $q) => $q->where('created_by', Auth::id())))
            ->columns([
                Chip::documentNumber('invoice_number', 'Invoice #')
                    ->searchable(['invoice_number', 'offline_reference'])
                    ->description(fn (Invoice $record): ?string => $record->offline_reference ? 'Receipt '.$record->offline_reference : null)
                    ->sortable(),
                TextColumn::make('customer.business_name')->label('Customer')->searchable()->placeholder('Walk-in'),
                TextColumn::make('branch.name')->label('Branch')->placeholder('—'),
                TextColumn::make('channel')->badge()->color('gray'),
                TextColumn::make('orderStatus.name')
                    ->label('Order status')
                    ->badge()
                    ->color(fn (Invoice $record): string => StatusLookup::colorOf(Status::CTX_INVOICE_ORDER, $record->orderStatus?->code ?? '')),
                TextColumn::make('paymentStatus.name')
                    ->label('Payment')
                    ->badge()
                    ->color(fn (Invoice $record): string => StatusLookup::colorOf(Status::CTX_INVOICE_PAYMENT, $record->paymentStatus?->code ?? '')),
                TextColumn::make('net_total')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('paid_amount')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('balance')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('creator.name')->label('Created by')->placeholder('—')->toggleable(),
                TextColumn::make('deleted_at')->label('Deleted')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Filter::make('invoice_number')
                    ->schema([TextInput::make('value')->label('Invoice #')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $value) => $q->where('invoice_number', 'like', "%{$value}%"),
                    )),
                Filter::make('customer')
                    ->schema([TextInput::make('value')->label('Customer')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $value) => $q->whereHas('customer', fn ($qq) => $qq->where('business_name', 'like', "%{$value}%")),
                    )),
                SelectFilter::make('channel')->options([
                    'till' => 'Till',
                    'sales_order' => 'Sales Order',
                    'manual' => 'Manual',
                    'legacy' => 'Legacy',
                ]),
                TillFilter::make(fn (Builder $q, int $till) => $q->where('till_id', $till)),
                SelectFilter::make('order_status')
                    ->label('Order status')
                    ->options(fn (): array => StatusLookup::options(Status::CTX_INVOICE_ORDER))
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $code) => $q->whereHas('orderStatus', fn ($qq) => $qq->where('code', $code)),
                    )),
                SelectFilter::make('payment_status')
                    ->label('Payment status')
                    ->options(fn (): array => StatusLookup::options(Status::CTX_INVOICE_PAYMENT))
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, $code) => $q->whereHas('paymentStatus', fn ($qq) => $qq->where('code', $code)),
                    )),
                Filter::make('net_total')
                    ->schema([
                        TextInput::make('from')->label('Total from')->numeric()->prefix('Rs.'),
                        TextInput::make('to')->label('Total to')->numeric()->prefix('Rs.'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $v) => $q->where('net_total', '>=', $v))
                        ->when($data['to'] ?? null, fn (Builder $q, $v) => $q->where('net_total', '<=', $v))),
                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('date_from'),
                        DatePicker::make('date_to'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['date_from'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['date_to'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '<=', $d))),
                TableFilters::branch(),
                TableFilters::user('created_by', 'creator', 'Created by'),
                TableFilters::toggle('has_balance', 'Balance still owed', fn (Builder $query) => $query->where('balance', '>', 0)),
                SelectFilter::make('deleted')
                    ->label('Deleted invoices')
                    ->options(['without' => 'Hide deleted', 'only' => 'Only deleted'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'only' => $query->whereNotNull('deleted_at'),
                        'without' => $query->whereNull('deleted_at'),
                        default => $query,
                    }),
            ])
            ->headerActions([
                Action::make('export')
                    ->label('Export')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->action(fn () => InvoiceResource::exporter::download()),
            ])
            ->recordActions([
                Action::make('view')
                    ->url(fn (Invoice $record): string => ViewInvoice::getUrl(['record' => $record]))
                    ->visible(fn (Invoice $record): bool => InvoiceResource::canView($record) && ! $record->trashed()),
                Action::make('updateStatus')
                    ->label('Update status')
                    ->visible(fn (Invoice $record): bool => Perm::can('isms_ta_invoices', 'update_order_status') && ! $record->trashed())
                    ->schema([
                        Select::make('status_code')
                            ->label('Order status')
                            ->options(fn (): array => StatusLookup::options(Status::CTX_INVOICE_ORDER))
                            ->required(),
                        Textarea::make('note')->maxLength(500),
                    ])
                    ->action(function (Invoice $record, array $data): void {
                        InvoiceResource::updateOrderStatus($record, $data['status_code']);
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => TillDetails::route('/'),
            'hidden' => ListTAInvoices::route('/hidden'),
            'create' => CreateInvoice::route('/create'),
            'create-legacy' => CreateLegacyInvoice::route('/create-legacy'),
            'view' => ViewInvoice::route('/{record}'),
            'edit' => EditInvoice::route('/{record}/edit'),
        ];
    }
}
