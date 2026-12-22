<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\StockTransferResource\Pages\CreateStockTransfer;
use App\Filament\Resources\StockTransferResource\Pages\ListStockTransfers;
use App\Filament\Support\RelationSelect;
use App\Filament\Support\TableFilters;
use App\Models\Catalog\Product;
use App\Models\Inventory\ProductSerial;
use App\Models\Inventory\StockBatch;
use App\Models\Inventory\StockTransfer;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\StockTransferReason;
use App\Models\Scopes\AccessibleBranchScope;
use App\Models\Scopes\BranchScope;
use App\Services\AuditLog;
use App\Services\BatchService;
use App\Services\CurrentContext;
use App\Services\DocumentNumberService;
use App\Services\SerialService;
use App\Services\StockMovementService;
use App\Support\Quantity;
use App\Support\SerialInput;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ported from App\Http\Controllers\Isms\StockTransferController
 * (docs/migration-plan.md Phase 4) — logic was inline in the controller in
 * the source (no dedicated service), so apply()/reverse() here reproduce it
 * verbatim rather than delegating to a service that doesn't exist. Two
 * StockMovementService::record() calls per transfer (TRANSFER_OUT at the
 * source, TRANSFER_IN at the destination); serial-tracked quantity is
 * derived from count(serial_ids), not entered; the transfer number
 * (TRF-{year}-{id:5}) is derived from the row's own id after insert, exactly
 * as source. No edit page — matches the source (create + delete only).
 */
class StockTransferResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = StockTransfer::class;

    protected static string $permissionModuleKey = 'isms_stock_transfer';

    /**
     * Override to make hasModulePermission public for use in pages.
     */
    public static function hasModulePermission(string $action): bool
    {
        return Auth::user()?->hasPermissionTo(static::$permissionModuleKey.'.'.$action) ?? false;
    }

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|\UnitEnum|null $navigationGroup = 'Inventory';

    protected static ?string $navigationLabel = 'Stock Transfers';

    protected static ?int $navigationSort = 10;

    public static function canTransfer(string $direction, string $type): bool
    {
        return static::hasModulePermission("{$direction}_{$type}");
    }

    public static function allowedTypes(?string $direction): array
    {
        return array_filter(
            ['internal' => 'Internal', 'external' => 'External'],
            fn (string $type): bool => static::canTransfer((string) $direction, $type),
            ARRAY_FILTER_USE_KEY,
        );
    }

    public static function allowedDirections(): array
    {
        return array_filter(
            ['outward' => 'Outward', 'inward' => 'Inward'],
            fn (string $direction): bool => static::allowedTypes($direction) !== [],
            ARRAY_FILTER_USE_KEY,
        );
    }

    public static function form(Schema $schema): Schema
    {
        $is = fn (Get $get, string $direction, string $type): bool => $get('direction') === $direction && $get('transfer_type') === $type;
        $clearIrrelevantFields = function (Set $set, ?string $direction, ?string $type): void {
            if ($direction === 'outward' && $type === 'external') {
                $set('to_branch_id', null);
                $set('from_external_name', null);
            } elseif ($direction === 'inward' && $type === 'external') {
                $set('from_branch_id', null);
                $set('to_external_name', null);
            } else {
                $set('to_external_name', null);
                $set('from_external_name', null);
            }
        };

        return $schema->components([
            Section::make()
                ->columnSpanFull()
                ->columns(2)
                ->schema([
                    Select::make('direction')
                        ->label('Direction')
                        ->options(fn (): array => static::allowedDirections())
                        ->default('outward')
                        ->selectablePlaceholder(false)
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (Set $set, ?string $state) use ($clearIrrelevantFields): void {
                            $type = array_key_first(static::allowedTypes($state));
                            $set('transfer_type', $type);
                            $clearIrrelevantFields($set, $state, $type);
                        }),
                    Select::make('transfer_type')
                        ->label('Type')
                        ->options(fn (Get $get): array => static::allowedTypes($get('direction')))
                        ->default(fn (Get $get): ?string => array_key_first(static::allowedTypes($get('direction'))))
                        ->selectablePlaceholder(false)
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (Set $set, Get $get, ?string $state) use ($clearIrrelevantFields): void {
                            $clearIrrelevantFields($set, $get('direction'), $state);
                        }),
                    RelationSelect::make(
                        name: 'from_branch_id',
                        relationship: 'fromBranch',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query->where('is_active', true),
                    )
                        ->label('From Branch')
                        ->required(fn (Get $get) => $is($get, 'outward', 'internal') || $is($get, 'inward', 'internal') || $is($get, 'outward', 'external'))
                        ->visible(fn (Get $get) => $is($get, 'outward', 'internal') || $is($get, 'inward', 'internal') || ($is($get, 'outward', 'external') && app(CurrentContext::class)->branches()->count() > 1))
                        ->default(fn (Get $get) => $is($get, 'outward', 'external') && app(CurrentContext::class)->branches()->count() === 1 ? app(CurrentContext::class)->branches()->first()->id : null),
                    RelationSelect::make(
                        name: 'to_branch_id',
                        relationship: 'toBranch',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query
                            ->withoutGlobalScope(AccessibleBranchScope::class)
                            ->where('is_active', true),
                    )
                        ->label('To Branch')
                        ->required(fn (Get $get) => $is($get, 'outward', 'internal') || $is($get, 'inward', 'internal') || $is($get, 'inward', 'external'))
                        ->visible(fn (Get $get) => $is($get, 'outward', 'internal') || $is($get, 'inward', 'internal') || ($is($get, 'inward', 'external') && app(CurrentContext::class)->branches()->count() > 1))
                        ->different('from_branch_id'),
                    TextInput::make('to_external_name')
                        ->label('External Entity Name')
                        ->required(fn (Get $get) => $is($get, 'outward', 'external'))
                        ->visible(fn (Get $get) => $is($get, 'outward', 'external')),
                    TextInput::make('from_external_name')
                        ->label('External Source Name')
                        ->required(fn (Get $get) => $is($get, 'inward', 'external'))
                        ->visible(fn (Get $get) => $is($get, 'inward', 'external')),
                    RelationSelect::make(
                        name: 'reason_id',
                        relationship: 'reason',
                        titleAttribute: 'name',
                    )
                        ->label('Reason')
                        ->required()
                        ->live(),
                    Repeater::make('items')
                        ->view('filament.forms.stock-transfer-items-editor')
                        ->hiddenLabel()
                        ->schema([
                            Hidden::make('product_id'),
                            Hidden::make('stock_batch_id'),
                            Hidden::make('serial_ids'),
                            Hidden::make('serial_numbers'),
                            Hidden::make('quantity')->default(1),
                        ])
                        ->defaultItems(0)
                        ->minItems(1)
                        ->maxItems(200)
                        ->reorderable(false)
                        ->validationMessages(['min' => 'Add at least one product to the stock transfer.'])
                        ->columnSpanFull(),
                    Textarea::make('note')
                        ->maxLength(500)
                        ->columnSpanFull()
                        ->label(fn (Get $get): string => static::reasonNeedsNote($get('reason_id')) ? 'Describe the reason (required)' : 'Note')
                        ->required(fn (Get $get): bool => static::reasonNeedsNote($get('reason_id'))),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('No transfers yet')
            ->emptyStateDescription('Stock moved between branches will appear here.')
            ->description(static::tableInfoBox('Every transfer between branches is listed here — which product and lot moved, in what quantity, for what reason. Delete a transfer and both branches are put back exactly as before. Filter by source branch, search by product, or export.'))
            // Rows are visible when EITHER endpoint is accessible (see
            // DualBranchScoped), so the label loads must see both endpoints —
            // an inbound row's source branch and an outbound row's
            // destination routinely sit outside the acting user's own list.
            // The rows themselves stay visibility-scoped; this only keeps
            // the two name columns from rendering blank.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'fromBranch' => fn ($q) => $q->withoutGlobalScope(AccessibleBranchScope::class),
                'toBranch' => fn ($q) => $q->withoutGlobalScope(AccessibleBranchScope::class),
            ]))
            ->columns([
                TextColumn::make('direction')
                    ->label('Direction')
                    ->badge()
                    ->color(fn (StockTransfer $record): string => $record->isInward() ? 'success' : 'warning')
                    ->formatStateUsing(fn (string $state): string => ucfirst($state)),
                TextColumn::make('transfer_type')
                    ->label('Type')
                    ->badge()
                    ->color(fn (StockTransfer $record): string => $record->isExternal() ? 'danger' : 'info')
                    ->formatStateUsing(fn (string $state): string => ucfirst($state)),
                TextColumn::make('source_name')->label('From')->searchable(),
                TextColumn::make('destination_name')->label('To')->searchable(),
                TextColumn::make('product.name')->searchable(),
                TextColumn::make('quantity')
                    ->formatStateUsing(fn ($state, StockTransfer $record): string => Quantity::format($state, $record->unit)),
                TextColumn::make('reason.name'),
                TextColumn::make('received_at')
                    ->label('Received')
                    ->dateTime()
                    ->placeholder('—')
                    ->visible(fn ($record): bool => $record && $record->isInward()),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                TableFilters::date('created_at', 'Date'),
                SelectFilter::make('direction')
                    ->label('Direction')
                    ->options([
                        'outward' => 'Outward',
                        'inward' => 'Inward',
                    ]),
                SelectFilter::make('transfer_type')
                    ->label('Transfer Type')
                    ->options([
                        'internal' => 'Internal',
                        'external' => 'External',
                    ]),
                SelectFilter::make('from_branch_id')->label('From Branch')->relationship('fromBranch', 'name'),
                SelectFilter::make('to_branch_id')->label('To branch')->relationship('toBranch', 'name')->searchable()->preload(),
                TableFilters::product(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Create New Stock Transfer')
                    ->authorize(fn () => static::hasModulePermission('isms_stock_transfer.outward_internal') ||
                        static::hasModulePermission('isms_stock_transfer.outward_external') ||
                        static::hasModulePermission('isms_stock_transfer.inward_internal') ||
                        static::hasModulePermission('isms_stock_transfer.inward_external')),
            ])
            ->toolbarActions([])
            ->recordActions([
                DeleteAction::make()
                    ->before(function (StockTransfer $record, DeleteAction $action): void {
                        try {
                            static::reverse($record);
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                            $action->cancel();
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockTransfers::route('/'),
            'create' => CreateStockTransfer::route('/create'),
        ];
    }

    public static function assertSourceBranchAccessible(int $branchId): void
    {
        abort_unless(
            app(CurrentContext::class)->canAccessBranch($branchId),
            403,
            'You do not have access to the source branch.',
        );
    }

    /**
     * Whether the picked transfer reason is "Other" — in which case the
     * note box becomes the mandatory free-text detail.
     */
    protected static function reasonNeedsNote(mixed $reasonId): bool
    {
        if (blank($reasonId)) {
            return false;
        }

        return StockTransferReason::whereKey($reasonId)
            ->where('code', StockTransferReason::OTHER)
            ->exists();
    }

    /**
     * Ported verbatim from StockTransferController::store().
     *
     * @param  array<string, mixed>  $data
     */
    public static function apply(array $data): StockTransfer
    {
        $serialIds = SerialInput::ids($data['serial_ids'] ?? []);

        $quantity = $serialIds !== [] ? (float) count($serialIds) : (float) $data['quantity'];
        $isExternal = ($data['transfer_type'] ?? 'internal') === 'external';

        return DB::transaction(function () use ($data, $serialIds, $quantity, $isExternal) {
            $stockBatchId = isset($data['stock_batch_id']) ? (int) $data['stock_batch_id'] : null;

            $transfer = StockTransfer::create([
                'direction' => 'outward',
                'transfer_type' => $data['transfer_type'] ?? 'internal',
                'from_branch_id' => (int) $data['from_branch_id'],
                'to_branch_id' => $isExternal ? null : (int) $data['to_branch_id'],
                'to_external_name' => $isExternal ? $data['to_external_name'] : null,
                'product_id' => (int) $data['product_id'],
                'unit_id' => isset($data['unit_id']) ? (int) $data['unit_id'] : null,
                'reason_id' => $data['reason_id'],
                'quantity' => $quantity,
                'stock_batch_id' => $stockBatchId,
                'serial_ids' => $serialIds ?: null,
                'note' => $data['note'] ?? null,
            ]);

            $transferNumber = 'TRF-'.date('Y').'-'.str_pad((string) $transfer->id, 5, '0', STR_PAD_LEFT);

            // Always record TRANSFER_OUT from source branch
            app(StockMovementService::class)->record(
                branchId: (int) $data['from_branch_id'],
                productId: (int) $data['product_id'],
                movementTypeCode: MovementType::TRANSFER_OUT,
                quantityChange: -$quantity,
                referenceType: $transfer,
                referenceNumber: $transferNumber,
                note: $data['note'] ?? null,
                stockBatchId: $stockBatchId,
            );

            // Only record TRANSFER_IN for internal transfers
            if (! $isExternal) {
                app(StockMovementService::class)->record(
                    branchId: (int) $data['to_branch_id'],
                    productId: (int) $data['product_id'],
                    movementTypeCode: MovementType::TRANSFER_IN,
                    quantityChange: $quantity,
                    referenceType: $transfer,
                    referenceNumber: $transferNumber,
                    note: $data['note'] ?? null,
                    stockBatchId: $stockBatchId,
                );

                if ($stockBatchId) {
                    app(BatchService::class)->transferPortion(StockBatch::findOrFail($stockBatchId), $quantity, (int) $data['to_branch_id']);
                }

                if ($serialIds) {
                    app(SerialService::class)->transfer($serialIds, (int) $data['to_branch_id']);
                }
            }

            return $transfer;
        });
    }

    /**
     * Create one stock-transfer record per product line in a single
     * transaction. Shared transfer details come from the form header.
     *
     * @param  array<string, mixed>  $data
     * @return list<StockTransfer>
     */
    public static function applyMany(array $data): array
    {
        $items = array_values((array) ($data['items'] ?? []));

        return DB::transaction(function () use ($data, $items): array {
            $transfers = [];
            foreach ($items as $item) {
                $transfers[] = static::apply([
                    ...$data,
                    'product_id' => $item['product_id'] ?? null,
                    'stock_batch_id' => $item['stock_batch_id'] ?? null,
                    'serial_ids' => $item['serial_ids'] ?? [],
                    'quantity' => $item['quantity'] ?? null,
                    'unit_id' => null,
                ]);
            }

            return $transfers;
        });
    }

    /**
     * Apply inward external transfer (receive from external source).
     *
     * @param  array<string, mixed>  $data
     * @return list<StockTransfer>
     */
    public static function applyInwardExternal(array $data): array
    {
        $items = array_values((array) ($data['items'] ?? []));

        return DB::transaction(function () use ($data, $items): array {
            $transfers = [];
            foreach ($items as $item) {
                $stockBatchId = isset($item['stock_batch_id']) ? (int) $item['stock_batch_id'] : null;

                $toBranchId = (int) ($data['to_branch_id'] ?? app(CurrentContext::class)->branchId());
                $serialNumbers = collect(preg_split('/[\r\n,]+/', (string) ($item['serial_numbers'] ?? '')) ?: [])
                    ->map(fn ($number) => trim($number))->filter()->values();
                if (($item['serial_ids'] ?? []) !== []) {
                    throw new \InvalidArgumentException('For an external serial receipt, enter serial numbers instead of selecting existing serials.');
                }
                $serialIds = [];
                foreach ($serialNumbers as $serialNumber) {
                    $serial = ProductSerial::create([
                        'product_id' => (int) ($item['product_id'] ?? 0),
                        'branch_id' => $toBranchId,
                        'serial_number' => $serialNumber,
                        'status_id' => \App\Models\Lookups\Status::idOf(\App\Models\Lookups\Status::CTX_PRODUCT_SERIAL, \App\Models\Lookups\Status::SERIAL_AVAILABLE),
                        'created_by' => Auth::id(),
                    ]);
                    $serialIds[] = $serial->id;
                }
                $quantity = $serialIds !== [] ? (float) count($serialIds) : (float) ($item['quantity'] ?? 0);

                $transfer = StockTransfer::create([
                    'direction' => 'inward',
                    'transfer_type' => 'external',
                    'from_branch_id' => null,
                    'to_branch_id' => $toBranchId,
                    'to_external_name' => null,
                    'from_external_name' => $data['from_external_name'] ?? null,
                    'product_id' => (int) ($item['product_id'] ?? 0),
                    'unit_id' => null,
                    'reason_id' => $data['reason_id'] ?? null,
                    'quantity' => $quantity,
                    'stock_batch_id' => $stockBatchId,
                    'serial_ids' => $serialIds ?: null,
                    'note' => $data['note'] ?? null,
                    'received_at' => now(),
                    'received_by' => auth()->id(),
                ]);

                $transferNumber = 'TRF-'.date('Y').'-'.str_pad((string) $transfer->id, 5, '0', STR_PAD_LEFT);

                // Create new lot if batch specified
                $newBatchId = null;
                if ($stockBatchId) {
                    $sourceBatch = StockBatch::query()->find($stockBatchId);
                    if ($sourceBatch) {
                        // For inward external, don't reduce source (external), just create new lot at destination
                        $newBatch = StockBatch::create([
                            'branch_id' => $toBranchId,
                            'product_id' => $sourceBatch->product_id,
                            'internal_batch_number' => app(DocumentNumberService::class)->next('batch'),
                            'manufacture_date' => $sourceBatch->manufacture_date,
                            'expiry_date' => $sourceBatch->expiry_date,
                            'received_quantity' => $quantity,
                            'available_quantity' => $quantity,
                            'reserved_quantity' => 0,
                            'damaged_quantity' => 0,
                            'batch_cost' => $sourceBatch->batch_cost,
                            'sale_price' => $sourceBatch->sale_price,
                            'discount_limit_price' => $sourceBatch->discount_limit_price,
                            'min_sale_price' => $sourceBatch->min_sale_price,
                            'grn_item_id' => $sourceBatch->grn_item_id,
                            'grn_id' => $sourceBatch->grn_id,
                            'status_id' => $sourceBatch->status_id,
                            'notes' => 'Received via inward external transfer',
                            'created_by' => auth()->id(),
                        ]);
                        $newBatchId = $newBatch->id;
                    }
                }
                $transfer->update(['destination_stock_batch_id' => $newBatchId]);

                // Record TRANSFER_IN at current branch
                app(StockMovementService::class)->record(
                    branchId: $toBranchId,
                    productId: (int) ($item['product_id'] ?? 0),
                    movementTypeCode: MovementType::TRANSFER_IN,
                    quantityChange: $quantity,
                    referenceType: $transfer,
                    referenceNumber: $transferNumber,
                    note: $data['note'] ?? null,
                    stockBatchId: $newBatchId ?? $stockBatchId,
                );

                // Add serials to current branch if any
                $transfers[] = $transfer;
            }

            return $transfers;
        });
    }

    /**
     * Ported verbatim from StockTransferController::destroy().
     */
    public static function reverse(StockTransfer $transfer): void
    {
        DB::transaction(function () use ($transfer): void {
            $transferNumber = 'TRF-'.date('Y', strtotime((string) $transfer->created_at)).'-'.str_pad((string) $transfer->id, 5, '0', STR_PAD_LEFT);
            $qty = (float) $transfer->quantity;
            $isExternal = $transfer->isExternal();

            if ($transfer->isInward() && $isExternal) {
                app(StockMovementService::class)->record(
                    branchId: (int) $transfer->to_branch_id,
                    productId: (int) $transfer->product_id,
                    movementTypeCode: MovementType::TRANSFER_REVERSAL,
                    quantityChange: -$qty,
                    referenceType: $transfer,
                    referenceNumber: $transferNumber,
                    note: 'Transfer deletion reversal',
                    stockBatchId: $transfer->destination_stock_batch_id ?? $transfer->stock_batch_id,
                );

                if ($transfer->destination_stock_batch_id) {
                    $batch = StockBatch::query()->withoutGlobalScope(BranchScope::class)->find($transfer->destination_stock_batch_id);
                    if ($batch) app(BatchService::class)->consume($batch, $qty);
                }
                if ($transfer->serial_ids) {
                    ProductSerial::withoutGlobalScope(BranchScope::class)
                        ->whereIn('id', $transfer->serial_ids)
                        ->where('branch_id', $transfer->to_branch_id)
                        ->update(['branch_id' => null, 'updated_by' => Auth::id()]);
                }
            } else {
                // Outward transfers restore source stock; internal receipts also
                // reverse the recorded source and destination movements.
                if ($transfer->from_branch_id) {
                    app(StockMovementService::class)->record(
                        branchId: (int) $transfer->from_branch_id,
                        productId: (int) $transfer->product_id,
                        movementTypeCode: MovementType::TRANSFER_REVERSAL,
                        quantityChange: $qty,
                        referenceType: $transfer,
                        referenceNumber: $transferNumber,
                        note: 'Transfer deletion reversal',
                        stockBatchId: $transfer->stock_batch_id,
                    );
                }
            }

            if (! $isExternal) {
                app(StockMovementService::class)->record(
                    branchId: (int) $transfer->to_branch_id,
                    productId: (int) $transfer->product_id,
                    movementTypeCode: MovementType::TRANSFER_REVERSAL,
                    quantityChange: -$qty,
                    referenceType: $transfer,
                    referenceNumber: $transferNumber,
                    note: 'Transfer deletion reversal',
                    stockBatchId: $transfer->isInward()
                        ? ($transfer->destination_stock_batch_id ?? $transfer->stock_batch_id)
                        : $transfer->stock_batch_id,
                );

                if ($transfer->stock_batch_id) {
                    // Same BranchScope bypass as the source-side picker: the
                    // acting user is usually scoped to only one of the two
                    // branches, and BOTH lots can sit outside it — the source on
                    // the from-branch, its counterpart on the to-branch.
                    // findCounterpart() bypasses the scope on its own side.
                    $sourceBatch = StockBatch::query()
                        ->withoutGlobalScope(BranchScope::class)
                        ->find($transfer->stock_batch_id);

                    $destinationBatch = $transfer->destination_stock_batch_id
                        ? StockBatch::query()->withoutGlobalScope(BranchScope::class)->find($transfer->destination_stock_batch_id)
                        : ($sourceBatch
                        ? app(BatchService::class)->findCounterpart($sourceBatch, (int) $transfer->to_branch_id)
                        : null);

                    if ($destinationBatch) {
                        app(BatchService::class)->transferPortion($destinationBatch, $qty, (int) $transfer->from_branch_id);
                    }
                }

                if ($transfer->serial_ids) {
                    app(SerialService::class)->transfer($transfer->serial_ids, (int) $transfer->from_branch_id);
                }
            } elseif ($transfer->isOutward()) {
                if ($transfer->stock_batch_id) {
                    $sourceBatch = StockBatch::query()->withoutGlobalScope(BranchScope::class)->find($transfer->stock_batch_id);
                    if ($sourceBatch) $sourceBatch->increment('available_quantity', $qty);
                }
                if ($transfer->serial_ids && $transfer->from_branch_id) {
                    app(SerialService::class)->transfer($transfer->serial_ids, (int) $transfer->from_branch_id);
                }
            }

            AuditLog::record('stock_transfer.deleted', $transfer, [
                'transfer_type' => $transfer->transfer_type,
                'from_branch_id' => $transfer->from_branch_id,
                'to_branch_id' => $transfer->to_branch_id,
                'to_external_name' => $transfer->to_external_name,
                'product_id' => $transfer->product_id,
                'quantity_reversed' => (string) $qty,
            ]);
        });
    }
}
