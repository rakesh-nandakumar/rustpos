<?php

namespace App\Filament\Resources;

use App\Filament\Exports\ChequeExporter;
use App\Filament\Resources\ChequeResource\Pages\ListCheques;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Support\Perm;
use App\Filament\Support\TableFilters;
use App\Models\Cheques\Cheque;
use App\Models\Cheques\ChequeAccount;
use App\Services\ChequeService;
use App\Services\CurrentContext;
use App\Support\Cheque\SriLankanBanks;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Cheque Details: every cheque written from the Cheque Writer. A cheque is not
 * edited once written; it is reprinted, or cancelled and written again.
 */
class ChequeResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = Cheque::class;

    protected static string $permissionModuleKey = Cheque::MODULE;

    protected static string $exporter = ChequeExporter::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|\UnitEnum|null $navigationGroup = 'Cheque Writer';

    protected static ?string $navigationLabel = 'Cheque Details';

    protected static ?string $modelLabel = 'cheque';

    protected static ?string $pluralModelLabel = 'Cheque Details';

    protected static ?string $slug = 'cheques';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'cheque_number';

    /** Cheques are written on the Write Cheque page only. */
    public static function canCreate(): bool
    {
        return false;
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

    public static function canView(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextEntry::make('cheque_number')->label('Cheque no.'),
            TextEntry::make('status')->badge()->formatStateUsing(fn (string $state): string => Cheque::STATUSES[$state] ?? $state)
                ->color(fn (string $state): string => $state === Cheque::ISSUED ? 'success' : 'danger'),
            TextEntry::make('payee')->label('Pay'),
            TextEntry::make('cheque_date')->label('Cheque date')->date(),
            TextEntry::make('amount')->money(fn (): string => app(CurrentContext::class)->currencyCode()),
            TextEntry::make('amount_in_words')->label('Amount in words'),
            TextEntry::make('bank_name')->label('Bank'),
            TextEntry::make('branch_name')->label('Branch')->placeholder('-'),
            TextEntry::make('account_number')->label('Account number'),
            TextEntry::make('details')->label('Cheque details')->placeholder('-'),
            IconEntry::make('is_account_payee')->label('Account pay only')->boolean(),
            IconEntry::make('is_crossed')->label('Crossed')->boolean(),
            TextEntry::make('creator.name')->label('Written by')->placeholder('-'),
            TextEntry::make('created_at')->label('Written at')->dateTime(),
            TextEntry::make('print_count')->label('Times printed'),
            TextEntry::make('last_printed_at')->label('Last printed')->dateTime()->placeholder('-'),
            TextEntry::make('cancel_reason')->label('Why it was cancelled')->visible(fn (Cheque $record): bool => $record->isCancelled()),
            TextEntry::make('canceller.name')->label('Cancelled by')->visible(fn (Cheque $record): bool => $record->isCancelled())->placeholder('-'),
        ]);
    }

    public static function table(Table $table): Table
    {
        $currency = fn (): string => app(CurrentContext::class)->currencyCode();

        return static::standardTableDefaults($table)
            ->description(static::tableInfoBox('Every cheque written here, with the total of the cheques shown. Filter by bank, account or date. A wrong cheque is cancelled and written again; supplier payments and ledgers are not changed from here.'))
            ->columns([
                TextColumn::make('cheque_number')->label('Cheque no.')->searchable()->sortable(),
                TextColumn::make('cheque_date')->label('Cheque date')->date()->sortable(),
                TextColumn::make('payee')->label('Pay')->searchable()->sortable()->wrap(),
                TextColumn::make('amount')->money($currency)->sortable()->alignEnd()
                    ->summarize(Sum::make()->label('Issued total')->money($currency)
                        ->query(fn ($query) => $query->where('status', Cheque::ISSUED))),
                TextColumn::make('bank_key')->label('Bank')
                    ->formatStateUsing(fn (string $state, Cheque $record): string => $state === SriLankanBanks::OTHER ? $record->bank_name : SriLankanBanks::shortName($state)),
                TextColumn::make('account_number')->label('Account no.')->searchable()->description(fn (Cheque $record): ?string => $record->branch_name),
                TextColumn::make('details')->searchable()->placeholder('-')->wrap()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => Cheque::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => $state === Cheque::ISSUED ? 'success' : 'danger'),
                TextColumn::make('creator.name')->label('Written by')->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Written at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TableFilters::text('payee', 'Payee', 'payee', 'Payee name'),
                SelectFilter::make('bank_key')->label('Bank')->options(SriLankanBanks::groupedOptions()),
                SelectFilter::make('cheque_account_id')->label('Account')
                    ->options(fn (): array => ChequeAccount::query()->orderBy('bank_name')->get()->mapWithKeys(fn (ChequeAccount $a): array => [$a->id => $a->label()])->all()),
                SelectFilter::make('status')->options(Cheque::STATUSES),
                Filter::make('cheque_date')->columns(2)->schema([DatePicker::make('from')->label('Date from'), DatePicker::make('to')->label('Date to')])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $date) => $q->whereDate('cheque_date', '>=', $date))
                        ->when($data['to'] ?? null, fn (Builder $q, string $date) => $q->whereDate('cheque_date', '<=', $date))),
                TableFilters::amount('amount', 'Amount'),
                TableFilters::user('created_by', 'creator', 'Written by'),
            ])
            ->headerActions(static::standardExportActions())
            ->recordActions([
                ViewAction::make(),
                Action::make('reprint')->label('Reprint')->icon(Heroicon::OutlinedPrinter)->color('gray')
                    ->visible(fn (Cheque $record): bool => app(ChequeService::class)->canPrint($record))
                    ->url(fn (Cheque $record): string => route('cheques.print', ['cheque' => $record->id]), shouldOpenInNewTab: true),
                Action::make('cancel')->label('Cancel')->icon(Heroicon::OutlinedXCircle)->color('danger')
                    ->visible(fn (Cheque $record): bool => ! $record->isCancelled())
                    ->authorize(fn (): bool => Perm::can(Cheque::MODULE, 'cancel'))
                    ->modalHeading(fn (Cheque $record): string => 'Cancel cheque '.$record->cheque_number.'?')
                    ->modalDescription('It stays in the list as cancelled, and its number can be used again. If the cheque has already been handed over, ask the bank to stop it as well.')
                    ->modalSubmitActionLabel('Cancel this cheque')
                    ->modalCancelActionLabel('Keep it')
                    ->schema([TextInput::make('reason')->label('Why')->required()->maxLength(255)->autofocus()])
                    ->successNotificationTitle('Cheque cancelled')
                    ->action(function (Cheque $record, array $data, Action $action): void {
                        app(ChequeService::class)->cancel($record, $data['reason']);
                        $action->success();
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('No cheques written yet')
            ->emptyStateDescription('Cheques printed from Write Cheque are listed here.');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['account', 'creator']);
    }

    public static function getPages(): array
    {
        return ['index' => ListCheques::route('/')];
    }
}
