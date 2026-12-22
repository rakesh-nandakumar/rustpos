<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\AssertsBranchAccess;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\PurchaseOrderResource\Pages\CreatePurchaseOrder;
use App\Filament\Resources\PurchaseOrderResource\Pages\ListPurchaseOrders;
use App\Filament\Resources\PurchaseOrderResource\Pages\ViewPurchaseOrder;
use App\Filament\Support\Chip;
use App\Filament\Support\Perm;
use App\Filament\Support\ProductSelect;
use App\Filament\Support\RelationSelect;
use App\Filament\Support\StatusLookup;
use App\Filament\Support\TableFilters;
use App\Models\Branch;
use App\Models\Catalog\Product;
use App\Models\Lookups\Status;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\Purchasing\PurchaseOrderItem;
use App\Services\Ai\OrderRecommendationEngine;
use App\Services\CurrentContext;
use App\Services\PurchaseOrderService;
use App\Support\Ai\AiBrand;
use App\Support\Quantity;
use App\Support\ReasonOptions;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use RuntimeException;

/**
 * Ported from App\Http\Controllers\Isms\PurchaseOrderController +
 * PurchaseOrderService (docs/migration-plan.md Phase 3). The source app has
 * NO update/edit route for purchase orders — only create, show, send
 * (draft→sent), and cancel (blocked once fully received). This resource
 * deliberately has no EditRecord page, matching that exactly: a PO's lines
 * are fixed at creation, and its status only moves through
 * send()/cancel()/applyGrnReceipt() (the last driven by GrnController, not
 * a manual edit). branch_id access is re-checked server-side on create via
 * CurrentContext::canAccessBranch(), matching the source controller's
 * abort_unless — the form's branch Select only offers active branches, but
 * that's a UI convenience, not the real gate.
 */
class PurchaseOrderResource extends Resource
{
    use AssertsBranchAccess;
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = PurchaseOrder::class;

    protected static string $permissionModuleKey = 'isms_purchase_orders';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|\UnitEnum|null $navigationGroup = 'Purchasing';

    protected static ?string $navigationLabel = 'Purchase Orders';

    protected static ?int $navigationSort = 0;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            // Unsaved-draft keeper: the form is mirrored into localStorage and
            // restored after a refresh. Renders nothing until it has restored
            // something (see purchase-order-draft.blade.php).
            View::make('filament.forms.purchase-order-draft'),

            // Carries whether/how Vellix AI filled this order — set only by
            // the "AI Recommendations" action below, read back on the view
            // page. Never edited by hand.
            Hidden::make('ai_generated')->default(false),
            Hidden::make('ai_summary'),

            Section::make('Details')
                ->description('The header of the order: who it is going to, which branch it is for, and when you expect delivery.')
                ->schema([
                    RelationSelect::make(
                        name: 'supplier_id',
                        relationship: 'supplier',
                        titleAttribute: 'name',
                        createPermission: 'isms_suppliers.create',
                    )->label('Supplier')
                        ->required()
                        ->live()
                        ->helperText('The supplier you are ordering from. You can create a new supplier from this dropdown if you have permission.'),
                    RelationSelect::make(
                        name: 'branch_id',
                        relationship: 'branch',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                    )->label('Branch')
                        ->required()
                        ->live()
                        ->helperText('The branch the goods will arrive at. Stock lands here when the order is received.'),
                    DatePicker::make('expected_date')
                        ->helperText('When you expect delivery — included in the order so the supplier can confirm. Optional.'),
                    Textarea::make('notes')
                        ->maxLength(1000)
                        ->helperText('Anything to go with the order — payment terms, delivery instructions and so on. Included in the message sent to the supplier.')
                        ->columnSpanFull(),
                ]),

            Section::make('Items')
                ->description('The goods you are ordering. These lines are fixed once the order is created — you cannot edit them afterwards, so check them carefully before saving. Use "✨ AI Recommendations" in the page header above to have '.AiBrand::NAME.' fill these in for you.')
                ->schema([
                    Repeater::make('items')
                        ->schema([
                            // The supplier's own products and those with no supplier:
                            // a product of another supplier is ordered from it.
                            ProductSelect::standalone(
                                modifyQueryUsing: fn ($query, Get $get) => $query
                                    ->where('is_active', true)
                                    ->when((int) ($get('../../supplier_id') ?? 0) ?: null, fn ($q, int $supplierId) => $q
                                        ->where(fn ($w) => $w->where('products.supplier_id', $supplierId)->orWhereNull('products.supplier_id'))),
                            )->label('Product')->required()->live()
                                ->helperText('The supplier\'s own products, and products with no supplier.'),
                            // No unit picker — the product's own base unit applies
                            // automatically (HasDefaultUnitFromProduct).
                            TextInput::make('quantity')
                                ->numeric()->required()->minValue(0.01)->maxValue(1000000)
                                ->helperText('How much of this product to order, in the unit shown after the field.')
                                ->suffix(fn (Get $get): ?string => Quantity::unitLabel(Product::find($get('product_id'))?->baseUnit)),
                            TextInput::make('unit_cost')
                                ->numeric()->minValue(0)->maxValue(99999999.99)->prefix('Rs.')
                                ->helperText('The price the supplier quoted per unit — it appears in the order message and makes up the order total.'),
                            // Set only when this line came from (or still
                            // matches) an "AI Recommendations" pick — a plain
                            // hand-added line carries neither.
                            Hidden::make('ai_recommended_quantity'),
                            Hidden::make('ai_reason'),
                            Placeholder::make('ai_note')
                                ->hiddenLabel()
                                ->content(fn (Get $get): string => '✨ '.AiBrand::NAME.' recommended '
                                    .Quantity::format($get('ai_recommended_quantity'), Product::find($get('product_id'))?->baseUnit)
                                    .': '.($get('ai_reason')['reasons'][0] ?? ''))
                                ->visible(fn (Get $get): bool => filled($get('ai_reason')))
                                ->columnSpanFull(),
                        ])
                    // Same reasoning as GrnResource's items repeater: this Section
                    // is one of two side by side on the page, so it only ever gets
                    // roughly half the viewport — 4 columns cramped a searchable
                    // product picker into ~140px.
                        ->columns(2)
                        ->defaultItems(1)
                        ->minItems(1)
                        ->addActionLabel('Add item')
                        ->columnSpanFull(),
                ]),
        ]);
    }

    /**
     * Shared by CreatePurchaseOrder's "AI Recommendations" header action and
     * its hub deep-link mount() — both must build the exact same rows from
     * the same engine call, so "open the modal yourself" and "click through
     * from the AI Recommendations hub" can never disagree.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function aiRecommendationRows(?int $supplierId, ?int $branchId, string $mode): array
    {
        if (blank($supplierId) || blank($branchId)) {
            return [];
        }

        $result = app(OrderRecommendationEngine::class)->recommend([
            'branch_id' => $branchId,
            'supplier_id' => $supplierId,
            'mode' => $mode,
            'fresh' => true,
        ]);

        return collect($result['recommendations'])
            ->map(fn (array $row): array => [
                'include' => $row['recommended_quantity'] > 0,
                'quantity' => $row['recommended_quantity'],
                'unit_cost' => $row['unit_cost'],
                // Carbon instances (last_sold_at) can't cross the Livewire/
                // JSON round trip as component state and aren't needed once
                // the row is on screen, so they're dropped here.
                'ai_row' => Arr::except($row, ['last_sold_at']),
            ])
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public static function aiRecommendationSummary(?int $branchId, array $rows): string
    {
        if (blank($branchId)) {
            return '';
        }

        if ($rows === []) {
            return AiBrand::NAME.' found nothing to reorder for this supplier right now — stock cover looks healthy.';
        }

        $branchName = Branch::withTrashed()->find($branchId)?->name ?? 'this branch';
        $noHistory = (bool) ($rows[0]['ai_row']['supplier_history'] ?? true) === false;

        $summary = sprintf('%s · %d product(s) analysed at %s.', AiBrand::POWERED_BY, count($rows), $branchName);

        if ($noHistory) {
            $summary .= ' No purchase history with this supplier yet — showing everything '.AiBrand::NAME.' thinks you should order.';
        }

        return $summary;
    }

    public static function trimNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.') ?: '0';
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No purchase orders yet')
            ->emptyStateDescription('Send a PO to a supplier to start the purchasing trail.')
            ->description(static::tableInfoBox('Purchase orders sent to your suppliers. A Draft is not yet reviewed — confirm it first (double-check the quantities, especially any filled in by Vellix AI); Confirmed orders can then be sent; Send opens a pre-filled WhatsApp message to the supplier; Received means the goods have arrived; Cancelled stops the order. Search by PO number or supplier, filter by supplier or status, and click a row to view the detail. Use the row actions to confirm, send or cancel an order.'))
            ->columns([
                Chip::documentNumber('po_number', 'PO #')->searchable()->sortable(),
                TextColumn::make('supplier.name')->searchable()->sortable(),
                TextColumn::make('branch.name'),
                TextColumn::make('items_count')->label('Items')->counts('items'),
                TextColumn::make('status.name')
                    ->badge()
                    ->color(fn (PurchaseOrder $record): string => StatusLookup::colorOfStatus($record->status)),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                TableFilters::text('po_number', 'PO #', 'po_number', 'Purchase order number'),
                TableFilters::date('created_at', 'Date'),
                SelectFilter::make('supplier_id')->relationship('supplier', 'name'),
                SelectFilter::make('status_id')->label('Status')->options(fn () => StatusLookup::forContext(Status::CTX_PURCHASE_ORDER)->pluck('name', 'id')),
                TableFilters::branch(),
                TableFilters::user('created_by', 'creator', 'Created by'),
            ])
            ->headerActions(static::standardExportActions())
            ->toolbarActions(static::standardExportBulkActions())
            ->recordActions(static::transitionActions());
    }

    /**
     * Confirm / send / cancel transitions, shared by the table row actions
     * and the view page's header actions so both behave identically — same
     * shape as GrnResource::transitionActions().
     *
     * @return array<int, Action>
     */
    public static function transitionActions(): array
    {
        return [
            Action::make('view')
                ->url(fn (PurchaseOrder $record): string => ViewPurchaseOrder::getUrl(['record' => $record]))
                ->visible(fn (PurchaseOrder $record): bool => static::canView($record)),
            Action::make('confirm')
                ->icon(Heroicon::OutlinedCheckCircle)
                // The review step: a draft's lines — possibly filled in by
                // Vellix AI — must be checked and confirmed before the order
                // can be sent or received. See PurchaseOrderService::confirm().
                ->visible(fn (PurchaseOrder $record): bool => Perm::can('isms_purchase_orders', 'confirm') && $record->isDraft())
                ->requiresConfirmation()
                ->modalHeading(fn (PurchaseOrder $record): string => "Confirm {$record->po_number}?")
                ->modalDescription(function (PurchaseOrder $record): string {
                    $record->loadMissing('items');
                    $count = $record->items->count();
                    $total = $record->items->sum(fn (PurchaseOrderItem $item): float => (float) ($item->unit_cost ?? 0) * (float) $item->ordered_quantity);
                    $symbol = app(CurrentContext::class)->currencySymbol();

                    $description = sprintf(
                        '%d item(s) · total %s%s. Once confirmed, the order can be sent to the supplier and received by GRN.',
                        $count,
                        $symbol,
                        number_format($total, 2),
                    );

                    if ($record->ai_generated) {
                        $aiCount = $record->items->filter(fn (PurchaseOrderItem $item): bool => $item->ai_reason !== null)->count();
                        $description .= sprintf(
                            ' %d of these lines were recommended by %s — double-check the quantities before confirming.',
                            $aiCount,
                            AiBrand::NAME,
                        );
                    }

                    return $description;
                })
                ->action(function (PurchaseOrder $record): void {
                    try {
                        app(PurchaseOrderService::class)->confirm($record, auth()->id());
                        Notification::make()->title('Purchase order confirmed.')->success()->send();
                    } catch (RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Action::make('send')
                ->label('Send via WhatsApp')
                ->icon(Heroicon::OutlinedPaperAirplane)
                // The send flow is a wa.me deep link: the PO (header +
                // lines) is pre-filled into a WhatsApp chat with the
                // supplier. No supplier phone on file → no way to send
                // → the option is hidden entirely.
                ->visible(fn (PurchaseOrder $record): bool => Perm::can('isms_purchase_orders', 'send') && $record->isConfirmed() && filled($record->supplier?->phone))
                ->action(function (Action $action, PurchaseOrder $record): void {
                    try {
                        $service = app(PurchaseOrderService::class);
                        $service->send($record);

                        $link = $service->whatsappLink($record->fresh(['supplier']));
                        $action->redirect($link);
                    } catch (RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Action::make('cancel')
                ->visible(fn (PurchaseOrder $record): bool => Perm::can('isms_purchase_orders', 'cancel') && $record->status?->code !== Status::PO_CANCELLED && $record->status?->code !== Status::PO_RECEIVED)
                ->requiresConfirmation()
                ->schema([
                    Select::make('reason')
                        ->label('Reason')
                        ->options(ReasonOptions::purchaseOrderCancel())
                        ->required()
                        ->live(),
                    Textarea::make('reason_detail')
                        ->label(fn (Get $get): string => $get('reason') === ReasonOptions::OTHER ? 'Describe the reason (required)' : 'Details (optional)')
                        ->maxLength(500)
                        ->visible(fn (Get $get): bool => blank($get('reason')) || $get('reason') === ReasonOptions::OTHER)
                        ->required(fn (Get $get): bool => $get('reason') === ReasonOptions::OTHER),
                ])
                ->action(function (PurchaseOrder $record, array $data): void {
                    try {
                        $reason = ReasonOptions::combine($data['reason'] ?? null, $data['reason_detail'] ?? null, ReasonOptions::purchaseOrderCancel()) ?? '';
                        app(PurchaseOrderService::class)->cancel($record, $reason);
                        Notification::make()->title('Purchase order cancelled.')->success()->send();
                    } catch (RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPurchaseOrders::route('/'),
            'create' => CreatePurchaseOrder::route('/create'),
            'view' => ViewPurchaseOrder::route('/{record}'),
        ];
    }
}
