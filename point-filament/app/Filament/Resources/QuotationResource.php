<?php

namespace App\Filament\Resources;

use App\Filament\Pages\Pos;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\QuotationResource\Pages\CreateQuotation;
use App\Filament\Resources\QuotationResource\Pages\EditQuotation;
use App\Filament\Resources\QuotationResource\Pages\ListQuotations;
use App\Filament\Resources\QuotationResource\Pages\ViewQuotation;
use App\Filament\Support\RelationSelect;
use App\Filament\Support\TableFilters;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\SubCategory;
use App\Models\Sales\Quotation;
use App\Services\CurrentContext;
use App\Services\QuotationService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class QuotationResource extends Resource
{
    use HasModulePermissions;

    protected static ?string $model = Quotation::class;

    protected static string $permissionModuleKey = 'isms_quotations';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentDuplicate;

    protected static string|\UnitEnum|null $navigationGroup = 'Sales';

    protected static ?int $navigationSort = 15;

    protected static ?string $recordTitleAttribute = 'quotation_number';

    public static function canEdit(Model $record): bool
    {
        return $record->status !== 'invoiced' && static::hasModulePermission('edit');
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    private static function money(float|string|null $amount): string
    {
        return app(CurrentContext::class)->currencySymbol().' '.number_format((float) $amount, 2);
    }

    public static function saveQuotation(array $data, ?int $id = null): Quotation
    {
        try {
            return app(QuotationService::class)->save($data, $id);
        } catch (ValidationException $exception) {
            static::showValidationFailure($exception);

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn ($messages, $key) => ['data.'.$key => $messages])->all());
        }
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Hidden::make('revision'),
            Section::make('Quotation')->schema([
                RelationSelect::make('customer_id', 'customer', 'business_name', modifyQueryUsing: fn ($query) => $query->where('is_active', true))
                    ->label('Customer')->placeholder('Walk-in customer')
                    ->helperText('Optional. Leave empty to quote a walk-in customer.'),
                RelationSelect::make('branch_id', 'branch', 'name', modifyQueryUsing: fn ($query) => $query->where('is_active', true))
                    ->required()->label('Branch')->live()
                    ->helperText('Choose the branch first. Existing quoted prices stay as entered if you change it.'),
                DateTimePicker::make('expires_at')->label('Valid until')->seconds(false)->nullable()
                    ->helperText('Leave empty for no expiry. It cannot be sent to the POS after this date and time.'),
                Textarea::make('note')->label('Notes / terms')->maxLength(2000)->columnSpanFull(),
            ])->columns(3),
            Section::make('Products')
                ->description('Scan a barcode or search by name, SKU or barcode to add a product; scanning one already on the quotation adds one more. Out-of-stock products can be quoted: the POS sale takes their stock negative. Prices exclude VAT. Saving changes to a confirmed quotation requires it to be confirmed again.')
                ->schema([
                    // The editor view owns the rows (search, scan, quantities,
                    // prices); QuotationService::save() validates them.
                    Repeater::make('items')
                        ->view('filament.forms.quotation-items-editor')
                        ->viewData(fn (): array => [
                            'unlistedEnabled' => app(QuotationService::class)->unlistedEnabled(),
                            'units' => app(QuotationService::class)->unitLabels(),
                            'currency' => app(CurrentContext::class)->currencySymbol(),
                        ])
                        ->hiddenLabel()
                        ->schema([
                            Hidden::make('id'),
                            Hidden::make('is_unlisted')->default(false),
                            Hidden::make('product_id'),
                            Hidden::make('product_name'),
                            Hidden::make('unit_id'),
                            Hidden::make('quantity')->default(1),
                            Hidden::make('unit_price'),
                        ])
                        ->defaultItems(0)->minItems(1)->maxItems(200)->reorderable(false)
                        ->validationMessages(['min' => 'Add at least one product to the quotation.'])
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Quotation')->schema([
                TextEntry::make('quotation_number')->label('Quotation'),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => Quotation::STATUSES[$state] ?? $state)
                    ->color(fn ($state) => static::statusColor($state)),
                TextEntry::make('customer.business_name')->label('Customer')->placeholder('Walk-in customer'),
                TextEntry::make('branch.name')->label('Branch'),
                TextEntry::make('expires_at')->label('Valid until')->dateTime()->placeholder('No expiry'),
                TextEntry::make('expiry_notice')->label('Expiry')->state(fn (Quotation $record) => $record->isExpired() ? 'Expired — edit the expiry and confirm again before sending it to the POS.' : 'Within validity period')->color(fn (Quotation $record) => $record->isExpired() ? 'danger' : 'success'),
                TextEntry::make('confirmer.name')->label('Confirmed by')->placeholder('Not confirmed'),
                TextEntry::make('heldSale.reference')->label('Held at the POS as')->placeholder('Not sent to the POS')
                    ->visible(fn (Quotation $record) => $record->status === Quotation::STATUS_SENT_TO_POS),
                TextEntry::make('invoice.invoice_number')->label('Invoice')->placeholder('Not invoiced'),
            ])->columns(3),
            Section::make('Products')->schema([
                RepeatableEntry::make('items')->hiddenLabel()->schema([
                    TextEntry::make('product_name')->label('Item')
                        ->formatStateUsing(fn ($state, $record) => $record->is_unlisted ? $state.' (unlisted)' : $state),
                    TextEntry::make('quantity')->numeric(decimalPlaces: 4),
                    TextEntry::make('unit_price')->label('Quoted unit price')->formatStateUsing(fn ($state) => static::money($state)),
                    TextEntry::make('vat_amount')->label('VAT')->formatStateUsing(fn ($state) => static::money($state)),
                    TextEntry::make('line_total')->label('Total excl. VAT')->formatStateUsing(fn ($state) => static::money($state)),
                ])->columns(5),
            ]),
            Section::make('Totals & terms')->schema([
                TextEntry::make('subtotal')->label('Subtotal excl. VAT')->formatStateUsing(fn ($state) => static::money($state)),
                TextEntry::make('vat_total')->label('VAT')->formatStateUsing(fn ($state) => static::money($state)),
                TextEntry::make('net_total')->label('Total')->formatStateUsing(fn ($state) => static::money($state)),
                TextEntry::make('note')->label('Notes / terms')->placeholder('—')->columnSpanFull(),
            ])->columns(3),
        ]);
    }

    private static function statusColor(?string $status): string
    {
        return match ($status) {
            'confirmed' => 'success', Quotation::STATUS_SENT_TO_POS => 'warning', 'invoiced' => 'info', default => 'gray',
        };
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->searchPlaceholder('Search or scan quotation barcode…')->columns([
            TextColumn::make('quotation_number')->label('Quotation')->searchable()->sortable(),
            TextColumn::make('customer.business_name')->label('Customer')->placeholder('Walk-in customer')->searchable(),
            TextColumn::make('branch.name')->label('Branch'),
            TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Quotation::STATUSES[$state] ?? $state)
                ->color(fn ($state) => static::statusColor($state)),
            TextColumn::make('net_total')->label('Total')->formatStateUsing(fn ($state) => static::money($state))->sortable(),
            TextColumn::make('expires_at')->label('Valid until')->dateTime()->placeholder('No expiry')
                ->color(fn (Quotation $record) => $record->isExpired() ? 'danger' : null),
            TextColumn::make('creator.name')->label('Created by')->toggleable(),
            TextColumn::make('invoice.invoice_number')->label('Invoice')->toggleable(),
        ])->filters([
            TableFilters::text('quotation_number', 'Quotation #', 'quotation_number', 'Quotation number'),
            TableFilters::date('created_at', 'Date'),
            SelectFilter::make('status')->options(Quotation::STATUSES),
            SelectFilter::make('main_category')->label('Main category')->options(fn () => MainCategory::orderBy('name')->pluck('name', 'id'))
                ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $id) => $q->whereHas('items.product', fn ($p) => $p->where('main_category_id', $id)))),
            SelectFilter::make('sub_category')->label('Subcategory')->options(fn () => SubCategory::orderBy('name')->pluck('name', 'id'))
                ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $id) => $q->whereHas('items.product', fn ($p) => $p->where('sub_category_id', $id)))),
            TableFilters::customer(),
            TableFilters::branch(),
            TableFilters::user('created_by', 'creator', 'Created by'),
            TableFilters::toggle('expired', 'Past its expiry date', fn (Builder $query) => $query->whereNotNull('expires_at')->whereDate('expires_at', '<', today())),
        ])->recordActions([ViewAction::make(), EditAction::make(), static::confirmAction(), static::sendToPosAction()]);
    }

    public static function confirmAction(): Action
    {
        return Action::make('confirmQuotation')->label('Confirm quotation')->icon(Heroicon::OutlinedCheckCircle)
            ->visible(fn (Quotation $record) => $record->status === 'draft' && static::hasModulePermission('confirm'))
            ->requiresConfirmation()->modalHeading('Are you sure you want to confirm this quotation?')
            ->modalDescription('Review the products, prices and expiry first. Changes after confirmation require another approval.')
            ->schema([Hidden::make('revision')->default(fn (Quotation $record) => $record->revision)])
            ->action(function (Quotation $record, array $data): void {
                try {
                    app(QuotationService::class)->confirm($record->id, true, (int) $data['revision']);
                } catch (ValidationException $exception) {
                    static::showValidationFailure($exception);

                    throw $exception;
                }
                $record->refresh();
                Notification::make()->success()->title('Quotation confirmed')->send();
            });
    }

    /**
     * A quotation is completed at the till, never invoiced from here: this
     * parks it at its branch as a held sale (QuotationService::sendToPos()) and,
     * for someone who can use the POS, opens the POS with it in the cart.
     */
    public static function sendToPosAction(): Action
    {
        return Action::make('sendToPos')
            ->label(fn (Quotation $record) => $record->status === Quotation::STATUS_SENT_TO_POS ? 'Send to POS again' : 'Send to POS')
            ->icon(Heroicon::OutlinedShoppingCart)
            ->visible(fn (Quotation $record) => in_array($record->status, ['confirmed', Quotation::STATUS_SENT_TO_POS], true)
                && static::hasModulePermission('invoice'))
            ->requiresConfirmation()->modalHeading('Send this quotation to the POS?')
            ->modalDescription('It waits at the branch\'s till as a held sale at the quoted prices. The cashier can review or change the items, then completes it as a normal POS sale. Stock may go negative. Nothing is invoiced until that sale is completed.')
            ->modalSubmitActionLabel('Send to POS')
            ->schema(function (Quotation $record): array {
                $warnings = app(QuotationService::class)->costWarnings($record);

                return [
                    Hidden::make('revision')->default($record->revision),
                    TextEntry::make('quote_total')->label('Quotation total')->state(static::money($record->net_total)),
                    TextEntry::make('resend_notice')->label('Already sent')
                        ->state('The held sale still waiting at the till is replaced by this one.')
                        ->visible($record->status === Quotation::STATUS_SENT_TO_POS),
                    TextEntry::make('expiry_warning')->label('Quotation expired')
                        ->state('Edit the expiry and confirm the quotation again. It cannot be sent to the POS until then.')
                        ->color('danger')->visible($record->isExpired()),
                    TextEntry::make('cost_warnings')->label('Review before selling')->state(implode("\n", $warnings))->color('warning')->visible($warnings !== []),
                    Checkbox::make('approve_cost_warnings')->label('I have reviewed these warnings and approve selling at the quoted prices, including any loss or negative stock.')
                        ->accepted()->required()->visible($warnings !== []),
                ];
            })
            ->action(function (Quotation $record, array $data, $livewire): void {
                try {
                    $quote = app(QuotationService::class)->sendToPos(
                        $record->id, (int) $data['revision'], (bool) ($data['approve_cost_warnings'] ?? false),
                    );
                } catch (ValidationException $exception) {
                    static::showValidationFailure($exception);

                    throw $exception;
                }
                $held = $quote->heldSale;
                Notification::make()->success()->title('Quotation sent to the POS')
                    ->body('It is waiting in Held sales at '.$record->branch?->name.' as '.$held->reference.'.')->send();
                if (Pos::canAccess()) {
                    $livewire->redirect(Pos::getUrl(['resume_held' => $held->id, 'branch_id' => $quote->branch_id]));

                    return;
                }
                $record->refresh();
            });
    }

    private static function showValidationFailure(ValidationException $exception): void
    {
        Notification::make()->danger()->title('Quotation needs attention')
            ->body(collect($exception->errors())->flatten()->map(fn ($message) => e($message))->implode(' '))->persistent()->send();
    }

    public static function printActions(): array
    {
        return collect(['a5' => 'Print A5', 'thermal80' => 'Print 80 mm'])->map(fn ($label, $paper) => Action::make('print_'.$paper)
            ->label($label)->icon(Heroicon::OutlinedPrinter)->visible(fn () => static::hasModulePermission('print'))
            ->url(fn (Quotation $record) => route('quotations.print', ['quotation' => $record->id, 'paper' => $paper]))->openUrlInNewTab())->values()->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQuotations::route('/'), 'create' => CreateQuotation::route('/create'),
            'view' => ViewQuotation::route('/{record}'), 'edit' => EditQuotation::route('/{record}/edit'),
        ];
    }
}
