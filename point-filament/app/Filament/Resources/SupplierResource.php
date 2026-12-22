<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\SupplierResource\Pages\CreateSupplier;
use App\Filament\Resources\SupplierResource\Pages\EditSupplier;
use App\Filament\Resources\SupplierResource\Pages\ListSuppliers;
use App\Filament\Resources\SupplierResource\Pages\ViewSupplier;
use App\Filament\Resources\SupplierResource\RelationManagers\ProductsRelationManager;
use App\Filament\Support\Perm;
use App\Filament\Support\RelationSelect;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TableFilters;
use App\Models\Lookups\Status;
use App\Models\Purchasing\Supplier;
use App\Models\Purchasing\SupplierPayment;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use App\Services\SupplierService;
use App\Support\Ai\AiBrand;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;

/**
 * Ported from App\Http\Controllers\Isms\SupplierController
 * (docs/migration-plan.md Phase 3). contacts/addresses/bank_accounts use
 * Filament's native Repeater::relationship() — the source controller's
 * syncContacts/syncAddresses/syncBankAccounts already do an id-aware
 * update-or-create + delete-orphans diff, which is exactly what Filament's
 * relationship-repeater does natively, so no custom sync helper is needed
 * here (unlike Product's attributes, which do a
 * different delete+reinsert operation and got their own Sync helpers).
 * status_id is never directly editable — set to SUPPLIER_ACTIVE on create,
 * changed only via the blacklist/unblacklist actions (SupplierService),
 * matching the source exactly.
 */
class SupplierResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = Supplier::class;

    protected static string $permissionModuleKey = 'isms_suppliers';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 60;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make()
                    ->description('The suppliers you buy from — who they are, how you pay them, and the credit limit that caps what you owe each one at any time.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')->required()->maxLength(150)->columnSpanFull(),
                        TextInput::make('code')
                            ->label('Supplier Code')
                            ->maxLength(30)
                            ->placeholder('Next free code, e.g. SUP0012')
                            ->unique(
                                table: 'suppliers',
                                column: 'code',
                                ignoreRecord: true,
                                modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('tenant_id', app(CurrentContext::class)->tenantId()),
                            )
                            ->helperText('Identifies this supplier on returns, reports and labels. Leave blank to give it the next free code.'),
                        TextInput::make('business_name')->maxLength(200)
                            ->helperText('The name the supplier trades under, if it differs from the name above.'),
                        TextInput::make('category')
                            ->label('Supplier Category')
                            ->maxLength(100)
                            ->datalist(fn (): array => Supplier::query()
                                ->whereNotNull('category')
                                ->distinct()
                                ->orderBy('category')
                                ->pluck('category')
                                ->all())
                            ->helperText('Your own grouping of suppliers, e.g. Stationery, Cosmetics or Cash. Pick one already in use or type a new one.'),
                        TextInput::make('city')
                            ->maxLength(100)
                            ->helperText('The town or city the supplier is in.'),
                        TextInput::make('registration_number')->maxLength(80)
                            ->helperText('The supplier\'s official business registration number — shown on purchase documents.'),
                        TextInput::make('tax_number')->maxLength(80)
                            ->helperText('The supplier\'s VAT/tax registration number — shown on purchase documents.'),
                        TextInput::make('phone')
                            ->tel()
                            ->maxLength(30)
                            ->placeholder('e.g. +94 77 123 4567')
                            ->helperText('International format with country code.'),
                        TextInput::make('fax')
                            ->label('Fax / other number')
                            ->maxLength(30)
                            ->helperText('A second number for the supplier, such as a fax or office line.'),
                        TextInput::make('email')->email()->maxLength(150),
                        TextInput::make('website')->url()->maxLength(200),
                        RelationSelect::make(
                            name: 'payment_terms_id',
                            relationship: 'paymentTerms',
                            titleAttribute: 'name',
                        )->label('Payment Terms')
                            ->helperText('The agreed payment window (credit days) with this supplier — e.g. Cash on Delivery, Net 7 or Net 30 days.'),
                        Select::make('cheque_maturity_period')
                            ->label('Default cheque maturity')
                            ->options([
                                'one_week' => '1 week',
                                'one_month' => '1 month',
                                'two_months' => '2 months',
                                'six_months' => '6 months',
                                'one_year' => '1 year',
                                'custom' => 'Custom period',
                            ])
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, $state): void {
                                if ($state === 'custom') {
                                    $set('cheque_maturity_custom_unit', $get('cheque_maturity_custom_unit') ?: 'weeks');

                                    return;
                                }

                                $set('cheque_maturity_custom_value', null);
                                $set('cheque_maturity_custom_unit', null);
                            })
                            ->helperText('Used to prefill the maturity date when recording a cheque payment. Leave blank to enter each date manually.'),
                        TextInput::make('cheque_maturity_custom_value')
                            ->label('Custom period')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(365)
                            ->visible(fn (Get $get): bool => $get('cheque_maturity_period') === 'custom')
                            ->required(fn (Get $get): bool => $get('cheque_maturity_period') === 'custom')
                            ->dehydrated()
                            ->helperText('Enter how many units after the cheque issue date.'),
                        Select::make('cheque_maturity_custom_unit')
                            ->label('Custom period unit')
                            ->options([
                                'days' => 'Days',
                                'weeks' => 'Weeks',
                                'months' => 'Months',
                                'years' => 'Years',
                            ])
                            ->visible(fn (Get $get): bool => $get('cheque_maturity_period') === 'custom')
                            ->required(fn (Get $get): bool => $get('cheque_maturity_period') === 'custom')
                            ->dehydrated(),
                        // DB column is `decimal(12,2) default 0`, NOT NULL — same
                        // Eloquent-bypasses-DB-default gotcha as ProductResource::vat_rate.
                        TextInput::make('credit_limit')->numeric()->minValue(0)->maxValue(99999999.99)->prefix('Rs.')->default(0)
                            ->helperText('The most you are prepared to owe this supplier at one time. A purchase that would take the outstanding balance over this amount is blocked. Leave 0 for no limit.'),
                        TextInput::make('opening_balance')->numeric()->minValue(0)->maxValue(99999999.99)->prefix('Rs.')->default(0)
                            ->helperText('The initial balance. This creates a ledger entry on creation.')
                            ->columnSpan(1),
                        Select::make('opening_balance_type')->options(['credit' => 'Credit', 'debit' => 'Debit'])->default('debit')
                            ->helperText('Credit = supplier owes you. Debit = you owe supplier.')
                            ->columnSpan(1),
                        TextInput::make('lead_time_days')
                            ->label('Lead time')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(365)
                            ->suffix('days')
                            ->helperText('How long this supplier usually takes to deliver. '.AiBrand::NAME.' orders far enough ahead to cover it. Leave blank to use the workspace default.'),
                        Textarea::make('notes')->maxLength(1000)->columnSpanFull(),
                    ]),

                Section::make('Contacts')
                    ->description('People at this supplier you can reach — used for purchase orders, follow-ups and payments.')
                    ->schema([
                        Repeater::make('contacts')
                            ->relationship()
                            ->schema([
                                TextInput::make('name')->required()->maxLength(100),
                                TextInput::make('designation')->maxLength(100),
                                TextInput::make('phone')
                                    ->tel()
                                    ->maxLength(30)
                                    ->placeholder('e.g. +94 77 123 4567')
                                    ->helperText('International format with country code.'),
                                TextInput::make('email')->email()->maxLength(150),
                                Toggle::make('is_primary')
                                    ->helperText('On: this is the main contact used for orders and messages to the supplier.'),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->addActionLabel('Add contact')
                            ->columnSpanFull(),
                    ]),

                Section::make('Addresses')
                    ->description('The supplier\'s addresses — billing, warehouse, head office and so on.')
                    ->schema([
                        Repeater::make('addresses')
                            ->relationship()
                            ->schema([
                                RelationSelect::make(
                                    name: 'address_type_id',
                                    relationship: 'addressType',
                                    titleAttribute: 'name',
                                )->label('Type')->required(),
                                TextInput::make('street_line1')->label('Address line 1')->required()->maxLength(200),
                                TextInput::make('street_line2')->label('Address line 2')->maxLength(200),
                                RelationSelect::make(
                                    name: 'city_id',
                                    relationship: 'city',
                                    titleAttribute: 'name',
                                )->label('City'),
                                Toggle::make('is_primary')
                                    ->helperText('On: this is the supplier\'s main address, used on purchase documents.'),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->addActionLabel('Add address')
                            ->columnSpanFull(),
                    ]),

                Section::make('Bank Accounts')
                    ->description('Where payments to this supplier go — used when settling purchase invoices.')
                    ->schema([
                        Repeater::make('bankAccounts')
                            ->relationship()
                            ->schema([
                                TextInput::make('bank_name')->required()->maxLength(100),
                                TextInput::make('branch_name')->maxLength(100),
                                TextInput::make('account_number')->required()->maxLength(50),
                                TextInput::make('account_holder')->required()->maxLength(150),
                                Toggle::make('is_primary')
                                    ->helperText('On: this is the account payments to this supplier are made to.'),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->addActionLabel('Add bank account')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [ProductsRelationManager::class];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            View::make('filament.suppliers.stat-cards'),
            Section::make('Products')
                ->description('Every product has at most one supplier. The same goods from another supplier are a separate product. Add, move, edit and remove this supplier\'s products in the Products list below.')
                ->schema([
                    TextEntry::make('products_count')
                        ->label('Products from this supplier')
                        ->state(fn (Supplier $record): string => number_format($record->products()->count())),
                ]),
            Section::make('Ledger Timeline')
                ->description('Complete history of all transactions with this supplier, in chronological order.')
                ->schema([
                    TextEntry::make('ledgers')->view('filament.suppliers.ledger-timeline'),
                ]),
            Section::make('Supplier invoices')
                ->schema([
                    RepeatableEntry::make('invoices')
                        ->schema([
                            TextEntry::make('invoice_date')->date()->label('Date'),
                            TextEntry::make('invoice_number')->label('Invoice no.'),
                            TextEntry::make('total_value')->money(fn () => app(CurrentContext::class)->currencyCode())->label('Total value'),
                        ])
                        ->columns(3)
                        ->placeholder('No supplier invoices recorded.'),
                ])
                ->visible(fn (Supplier $record): bool => $record->invoices()->exists()),
            Section::make('Goods Received Notes (GRNs)')
                ->description('GRNs recorded for this supplier, showing goods received and amounts.')
                ->visible(fn (): bool => Perm::can('isms_grn', 'access') && Perm::can('isms_grn', 'view'))
                ->schema([
                    TextEntry::make('grns')->view('filament.suppliers.grn-table')->viewData(fn (Supplier $record): array => ['supplier' => $record]),
                ]),
            Section::make('Purchase Return Notes (PRNs)')
                ->description('Returns sent back to this supplier.')
                ->visible(fn (): bool => Perm::can('isms_return_grn', 'access') && Perm::can('isms_return_grn', 'view'))
                ->schema([
                    RepeatableEntry::make('returnGrns')
                        ->schema([
                            TextEntry::make('return_grn_number')->label('PRN no.'),
                            TextEntry::make('created_at')->date()->label('Date'),
                            TextEntry::make('total_cost')->money(fn () => app(CurrentContext::class)->currencyCode())->label('Amount'),
                            TextEntry::make('reason')->label('Reason'),
                            TextEntry::make('returnGrnStatus.name')
                                ->label('Status')
                                ->badge()
                                ->color(fn (string $state): string => match ($state) {
                                    'Draft' => 'gray',
                                    'Confirmed' => 'success',
                                    'Deleted' => 'danger',
                                    default => 'gray',
                                }),
                        ])
                        ->columns(3)
                        ->placeholder('No PRNs recorded.'),
                ]),
            Section::make('Supplier payments')
                ->description('Payments recorded for this supplier, including pending cheques.')
                ->visible(fn (): bool => Perm::can('isms_supplier_payments', 'access')
                    && Perm::can('isms_supplier_payments', 'view'))
                ->schema([
                    RepeatableEntry::make('supplierPayments')
                        ->schema([
                            TextEntry::make('payment_number')->label('Payment no.'),
                            TextEntry::make('payment_date')->date()->label('Payment date'),
                            TextEntry::make('paymentMethod.name')->label('Method'),
                            TextEntry::make('amount')->money(fn () => app(CurrentContext::class)->currencyCode()),
                            TextEntry::make('status')
                                ->badge()
                                ->formatStateUsing(fn (string $state): string => SupplierPayment::STATUSES[$state] ?? ucfirst($state)),
                            TextEntry::make('cheque_date')->date()->label('Cheque maturity')->placeholder('—')
                                ->visible(fn (SupplierPayment $record): bool => $record->isCheque()),
                            TextEntry::make('invoice_reference')->label('Purchase reference')->placeholder('—'),
                        ])
                        ->columns(3)
                        ->placeholder('No payments recorded.'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(fn (Supplier $record): string => route('filament.app.resources.suppliers.view', $record))
            ->emptyStateHeading('No suppliers yet')
            ->emptyStateDescription('Suppliers added to the catalog will appear here.')
            ->description(static::tableInfoBox('Suppliers you buy from, with what you currently owe each one and their status. Search by code, name, business name or city, filter by status — active, inactive or blacklisted — or by supplier category, and sort by outstanding balance. Click a row to view details. Use the row actions to blacklist a supplier (stops new purchases while keeping their history), reinstate them, or delete and restore.'))
            ->columns([
                TextColumn::make('code')->label('Code')->placeholder('—')->searchable()->sortable(),
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('business_name')->placeholder('—')->searchable(),
                TextColumn::make('category')->label('Category')->placeholder('—')->sortable()->toggleable(),
                TextColumn::make('city')->placeholder('—')->searchable()->sortable()->toggleable(),
                TextColumn::make('phone')->placeholder('—'),
                TextColumn::make('fax')->label('Fax / other number')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('paymentTerms.name')->label('Payment Terms')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('opening_balance')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('outstanding_balance')->money(fn () => app(CurrentContext::class)->currencyCode())->sortable(),
                TextColumn::make('status.name')
                    ->badge()
                    ->color(fn (Supplier $record): string => StatusLookup::colorOfStatus($record->status)),
                TextColumn::make('deleter.name')->label('Deleted by')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deleted_at')->label('Deleted at')->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status_id')->label('Status')->options(fn () => StatusLookup::forContext(Status::CTX_SUPPLIER)->pluck('name', 'id')),
                SelectFilter::make('category')
                    ->label('Supplier Category')
                    ->options(fn (): array => Supplier::query()
                        ->whereNotNull('category')
                        ->distinct()
                        ->orderBy('category')
                        ->pluck('category', 'category')
                        ->all())
                    ->searchable(),
                SelectFilter::make('outstanding_balance')
                    ->label('Outstanding Balance')
                    ->options([
                        'has_balance' => 'With Outstanding Balance',
                        'no_balance' => 'No Outstanding Balance',
                    ])
                    ->query(fn ($query, $data) => match ($data) {
                        'has_balance' => $query->where('outstanding_balance', '>', 0),
                        'no_balance' => $query->where('outstanding_balance', '<=', 0),
                        default => $query,
                    }),
                TrashedFilter::make(),
                SelectFilter::make('payment_terms_id')->label('Payment terms')->relationship('paymentTerms', 'name')->searchable()->preload(),
                TableFilters::text('city', 'City', 'city'),
            ])
            ->headerActions([])
            ->toolbarActions([])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                Action::make('blacklist')
                    ->visible(fn (Supplier $record): bool => Perm::can('isms_suppliers', 'blacklist') && ! $record->is_blacklisted && ! $record->trashed())
                    ->requiresConfirmation()
                    ->schema([
                        Textarea::make('reason')->required()->maxLength(500),
                    ])
                    ->action(function (Supplier $record, array $data): void {
                        app(SupplierService::class)->blacklist($record, $data['reason']);
                        Notification::make()->title('Supplier blacklisted.')->success()->send();
                    }),
                Action::make('unblacklist')
                    ->visible(fn (Supplier $record): bool => Perm::can('isms_suppliers', 'blacklist') && $record->is_blacklisted && ! $record->trashed())
                    ->requiresConfirmation()
                    ->action(function (Supplier $record): void {
                        app(SupplierService::class)->unblacklist($record);
                        Notification::make()->title('Supplier reinstated.')->success()->send();
                    }),
                // Deleting a supplier with GRN/PO history is allowed — those
                // documents keep resolving the supplier via ->withTrashed();
                // it just stops being selectable for new purchases.
                DeleteAction::make()
                    ->after(fn (Supplier $record) => AuditLog::record('supplier.deleted', $record, ['name' => $record->name])),
                RestoreAction::make()
                    ->after(fn (Supplier $record) => AuditLog::record('supplier.restored', $record, ['name' => $record->name])),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSuppliers::route('/'),
            'create' => CreateSupplier::route('/create'),
            'view' => ViewSupplier::route('/{record}'),
            'edit' => EditSupplier::route('/{record}/edit'),
        ];
    }
}
