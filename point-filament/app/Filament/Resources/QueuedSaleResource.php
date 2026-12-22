<?php

namespace App\Filament\Resources;

use App\Exceptions\CheckoutRejected;
use App\Filament\Resources\Concerns\HasModulePermissions;
use App\Filament\Resources\Concerns\HasStandardTableFeatures;
use App\Filament\Resources\QueuedSaleResource\Pages\ListQueuedSales;
use App\Filament\Resources\QueuedSaleResource\Pages\ViewQueuedSale;
use App\Models\Inventory\ProductSerial;
use App\Models\People\Employee;
use App\Models\Sales\QueuedSale;
use App\Services\CurrentContext;
use App\Services\Pos\QueuedSaleDiagnoser;
use App\Services\Pos\QueuedSaleResolver;
use App\Services\PosSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Sale Sync Issues: the till sales the server could not post by itself.
 *
 * A till can ring a sale up instantly and send it a moment later. The server
 * stores every such sale before trying to post it, so none is ever lost; one it
 * cannot post (another till sold the last unit, a price moved, the shift was
 * closed, a discount needed a permission) waits here. The customer has already
 * left with the goods and a receipt, so a manager's job is to make the books
 * say what happened at the till — never to ask the customer to come back.
 *
 * Read-only apart from the three actions (retry, resolve & post, void), which
 * are the only way a row changes and are each audit-logged against the
 * manager. Rows follow the branch switcher like every branch-scoped list.
 */
class QueuedSaleResource extends Resource
{
    use HasModulePermissions;
    use HasStandardTableFeatures;

    protected static ?string $model = QueuedSale::class;

    protected static ?string $slug = 'sale-sync-issues';

    protected static string $permissionModuleKey = 'pos_sync_issues';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static string|\UnitEnum|null $navigationGroup = 'Point of Sale';

    protected static ?string $navigationLabel = 'Sale Sync Issues';

    protected static ?string $modelLabel = 'sale sync issue';

    protected static ?string $pluralModelLabel = 'sale sync issues';

    protected static ?int $navigationSort = 12;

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
        return static::hasModulePermission('access');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['cashier:id,name', 'branch:id,name', 'till:id,name', 'invoice:id,invoice_number']);
    }

    /** The number of sales waiting for a manager — the sidebar's reason to look here. */
    public static function getNavigationBadge(): ?string
    {
        if (! static::canViewAny()) {
            return null;
        }

        $count = QueuedSale::query()->needingReview()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Till sales waiting for a manager';
    }

    public static function table(Table $table): Table
    {
        $money = fn () => app(CurrentContext::class)->currencyCode();

        return static::standardTableDefaults($table)
            ->recordUrl(static::standardRecordUrl())
            ->emptyStateHeading('Nothing needs review')
            ->emptyStateDescription('Every till sale that reached the server was posted. A sale the server cannot post waits here for a manager.')
            ->description(static::tableInfoBox('A till can ring a sale up and send it to the server a moment later, for example while the connection is down. The server stores every such sale first, so none is ever lost, then tries to post it. A sale it cannot post (another till sold the last unit, a price changed, the shift was closed) waits here. The customer has already left with the goods and receipt, so open the sale and fix the books to match what happened at the till: pick the lot it really came from, add missing stock, honour the price the customer paid, or cancel it with a reason.'))
            ->columns([
                TextColumn::make('reference')
                    ->label('Receipt ref')
                    ->state(fn (QueuedSale $record): string => $record->reference ?: substr($record->uuid, -8))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->where(fn (Builder $q): Builder => $q->where('reference', 'like', "%{$search}%")->orWhere('uuid', 'like', "%{$search}%")))
                    ->weight('bold'),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst(str_replace('_', ' ', $state)))
                    ->color(fn (string $state): string => match ($state) {
                        QueuedSale::NEEDS_REVIEW => 'danger',
                        QueuedSale::RESOLVED, QueuedSale::POSTED => 'success',
                        QueuedSale::VOIDED => 'gray',
                        default => 'warning',
                    }),
                TextColumn::make('reason_code')
                    ->label('Why')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (?string $state): string => static::reasonLabel($state))
                    ->placeholder('—'),
                TextColumn::make('expected_total')->label('Total quoted')->money($money)->sortable(),
                TextColumn::make('cashier.name')->label('Cashier')->placeholder('—')->searchable(),
                TextColumn::make('till.name')->label('Till')->description(fn (QueuedSale $record): ?string => $record->branch?->name)->placeholder('—'),
                TextColumn::make('sold_at')->label('Sold')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('error')->label('What happened')->limit(70)->tooltip(fn (QueuedSale $record): ?string => $record->error)->wrap()->placeholder('—'),
                TextColumn::make('invoice.invoice_number')->label('Invoice')->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('attempts')->numeric()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('sold_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        QueuedSale::NEEDS_REVIEW => 'Needs review',
                        QueuedSale::RESOLVED => 'Resolved',
                        QueuedSale::VOIDED => 'Cancelled',
                        QueuedSale::POSTED => 'Posted on its own',
                        QueuedSale::RECEIVED => 'Waiting to post',
                    ])
                    ->default(QueuedSale::NEEDS_REVIEW),
                SelectFilter::make('cashier_id')
                    ->label('Cashier')
                    ->relationship('cashier', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('till_id')
                    ->label('Till')
                    ->relationship('till', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('branch_id')
                    ->label('Branch')
                    ->relationship('branch', 'name')
                    ->searchable()
                    ->preload(),
                Filter::make('sold_at')
                    ->label('Sold date')
                    ->schema([
                        DatePicker::make('from')->label('From')->inlineLabel(false),
                        DatePicker::make('to')->label('To')->inlineLabel(false),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('sold_at', '>=', $d))
                        ->when($data['to'] ?? null, fn (Builder $q, $d) => $q->whereDate('sold_at', '<=', $d))),
            ])
            ->headerActions(static::standardExportActions())
            ->toolbarActions(static::standardExportBulkActions())
            ->recordActions([
                static::retryAction()->iconButton(),
                static::resolveAction(),
                static::voidAction()->iconButton(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQueuedSales::route('/'),
            'view' => ViewQueuedSale::route('/{record}'),
        ];
    }

    /** The heading a reason code goes by on screen. */
    public static function reasonLabel(?string $reason): string
    {
        return match ($reason) {
            CheckoutRejected::STOCK => 'Not enough stock',
            CheckoutRejected::LOT => 'Lot unavailable',
            CheckoutRejected::SERIAL => 'Serial unavailable',
            CheckoutRejected::PRICE_CHANGED => 'Price changed',
            CheckoutRejected::SESSION => 'Shift closed',
            CheckoutRejected::PERMISSION => 'Permission',
            CheckoutRejected::VALIDATION => 'Invalid sale',
            CheckoutRejected::DISCOUNT_LIMIT => 'Below discount limit',
            null => '—',
            default => 'Other',
        };
    }

    // ── Actions ─────────────────────────────────────────────────────────────

    /**
     * Whether a row still waits for a manager — the only state any of the
     * actions below apply to.
     */
    private static function waiting(QueuedSale $record): bool
    {
        return $record->status === QueuedSale::NEEDS_REVIEW;
    }

    public static function retryAction(): Action
    {
        return Action::make('retry')
            ->label('Try again')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->visible(fn (QueuedSale $record): bool => static::waiting($record) && static::userCan('resolve'))
            ->requiresConfirmation()
            ->modalHeading('Try to post this sale again?')
            ->modalDescription('Use this after the cause was fixed elsewhere: stock was received, a product was switched back on. If it is still refused it stays in the queue.')
            ->action(function (QueuedSale $record): void {
                try {
                    $result = app(QueuedSaleResolver::class)->retry($record, Auth::user());
                } catch (RuntimeException $e) {
                    Notification::make()->title('Could not retry')->body($e->getMessage())->danger()->send();

                    return;
                }

                $result->status === QueuedSale::POSTED
                    ? Notification::make()->title('Sale posted')->body('It is now on the books as an invoice.')->success()->send()
                    : Notification::make()->title('Still cannot be posted')->body($result->error ?: 'It is still waiting for review.')->warning()->send();
            });
    }

    public static function voidAction(): Action
    {
        return Action::make('void')
            ->label('Cancel sale')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (QueuedSale $record): bool => static::waiting($record) && static::userCan('void'))
            ->modalHeading('Cancel this till sale?')
            ->modalDescription('Nothing is posted: no invoice, no stock out, no cash into the drawer. The sale stays here, marked cancelled, with your reason. Use it when the goods came back, it was rung up twice, or it was a test.')
            ->modalSubmitActionLabel('Cancel the sale')
            ->schema([
                Textarea::make('reason')->label('Why is it being cancelled?')->required()->minLength(3)->maxLength(500)->rows(3),
            ])
            ->action(function (array $data, QueuedSale $record): void {
                try {
                    app(QueuedSaleResolver::class)->void($record, Auth::user(), $data['reason']);
                } catch (RuntimeException $e) {
                    Notification::make()->title('Could not cancel')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Sale cancelled')->success()->send();
            });
    }

    /**
     * "Resolve & post": the form is built from what is actually wrong with
     * THIS sale right now (QueuedSaleDiagnoser), so a manager is only offered
     * fixes that apply, each with the facts needed to choose.
     */
    public static function resolveAction(): Action
    {
        return Action::make('resolve')
            ->label('Resolve & post')
            ->icon(Heroicon::OutlinedWrenchScrewdriver)
            ->color('primary')
            ->visible(fn (QueuedSale $record): bool => static::waiting($record) && static::userCan('resolve'))
            ->modalHeading(fn (QueuedSale $record): string => 'Post sale '.($record->reference ?: substr($record->uuid, -8)))
            ->modalWidth('3xl')
            ->modalSubmitActionLabel('Post the sale')
            ->schema(fn (QueuedSale $record): array => static::resolveForm($record))
            ->action(function (array $data, QueuedSale $record, Action $action): void {
                try {
                    $invoice = app(QueuedSaleResolver::class)->resolve($record, Auth::user(), $data);
                } catch (CheckoutRejected $e) {
                    Notification::make()->title('Still cannot be posted')->body(implode(' ', $e->errors))->danger()->persistent()->send();
                    $action->halt();

                    return;
                } catch (RuntimeException $e) {
                    Notification::make()->title('Could not post')->body($e->getMessage())->danger()->persistent()->send();
                    $action->halt();

                    return;
                }

                Notification::make()->title('Sale posted')->body("It is now invoice {$invoice->invoice_number}.")->success()->send();
            });
    }

    /**
     * @return array<int, Component>
     */
    private static function resolveForm(QueuedSale $record): array
    {
        $diagnosis = app(QueuedSaleDiagnoser::class)->diagnose($record);
        $fields = [];

        $fields[] = Callout::make('Why it was held')
            ->description($record->error ?: 'The server could not post this sale.')
            ->warning();

        if (app(PosSettings::class)->employeeCommissionEnabled() && empty($record->payload['employee_ids'])) {
            $fields[] = Select::make('employee_ids')
                ->label('Employee IDs who made this sale')
                ->multiple()
                ->options(fn (): array => Employee::query()->orderBy('employee_id')->get()
                    ->mapWithKeys(fn (Employee $employee): array => [
                        $employee->employee_id => $employee->employee_id.' — '.$employee->full_name,
                    ])->all())
                ->helperText('Optional. Select employees to share the sale point; leave blank to post without attribution.');
        }

        if ($diagnosis['session']['state'] !== 'open') {
            $fields[] = Callout::make('The till shift is closed')
                ->description('The drawer for this shift has already been counted, so this sale will be posted without adding its cash to that drawer.')
                ->info();
        }

        $hasShortfall = $diagnosis['shortfalls'] !== [];
        $hasPriceIssue = collect($diagnosis['lines'])->contains(fn (array $l): bool => collect($l['issues'])->contains('code', 'price_changed'))
            || $record->reason_code === CheckoutRejected::PRICE_CHANGED;
        $hasPermissionIssue = collect($diagnosis['sale_issues'])->contains('code', 'permission');
        $saleIssue = fn (string $code): ?string => collect($diagnosis['sale_issues'])->where('code', $code)->pluck('message')->implode(' ') ?: null;

        foreach ($diagnosis['lines'] as $index => $line) {
            if ($line['kind'] !== 'product' || $line['issues'] === []) {
                continue;
            }

            $section = [Text::make(collect($line['issues'])->pluck('message')->implode(' '))];

            if ($line['batch_tracked'] && $line['lots'] !== []) {
                $section[] = Select::make("lots.{$index}")
                    ->label('Sell it from lot')
                    ->options(collect($line['lots'])->mapWithKeys(fn (array $lot): array => [
                        $lot['id'] => $lot['label'].' — '.rtrim(rtrim(number_format($lot['available'], 3, '.', ''), '0'), '.').' left @ '.number_format($lot['price'], 2),
                    ])->all())
                    ->default($line['chosen_lot_id'] && collect($line['lots'])->contains('id', $line['chosen_lot_id']) ? $line['chosen_lot_id'] : $line['front_lot_id'])
                    ->helperText('The lot the goods really came from. Any lot is allowed here: you are approving the sale.');
            }

            if ($line['batch_tracked'] && $line['shortfall'] > 0.0001 && $line['lots'] === []) {
                $section[] = DatePicker::make("new_lot_expiry_dates.{$index}")
                    ->label('Expiry date for the new lot')
                    ->helperText('This product has no active lot here. With a date, “Add the missing stock first” puts the missing quantity in a new lot. Without one, a lot is opened only if the product never had one at this branch.');
            }

            if (collect($line['serials'])->contains('available', false)) {
                $section[] = Select::make("serials.{$index}")
                    ->label('Serial numbers')
                    ->multiple()
                    ->options(fn (): array => ProductSerial::query()->available()->inBranch((int) $record->branch_id)
                        ->where('product_id', $line['product_id'])->orderBy('serial_number')->limit(200)
                        ->pluck('serial_number', 'id')->all())
                    ->default(collect($line['serials'])->where('available', true)->pluck('id')->all())
                    ->helperText('Pick the serial numbers that were actually sold.');
            }

            $fields[] = Section::make($line['name'].' × '.rtrim(rtrim(number_format($line['quantity'], 3, '.', ''), '0'), '.'))
                ->schema($section)
                ->compact();
        }

        if ($hasShortfall) {
            $fields[] = Toggle::make('fix_stock')
                ->label('Add the missing stock first')
                ->helperText('The goods already left the shop, so the stock count was wrong. This records a stock adjustment for exactly the missing quantity ("Offline sale sync correction"), creating a new lot if this branch has none, then posts the sale. Stock never goes negative.')
                ->default(true);
        }

        if ($hasPriceIssue) {
            $fields[] = Toggle::make('honour_receipt_total')
                ->label('Honour the price the customer paid')
                ->helperText('The invoice comes to exactly the total on the receipt. If the system is dearer, the difference is given as a discount; if it is cheaper, the extra cash is put into the drawer and noted for refund.')
                ->default(true);
        }

        if ($hasPermissionIssue) {
            $fields[] = Toggle::make('skip_discount_permissions')
                ->label('I approve the discount the cashier gave')
                ->helperText(collect($diagnosis['sale_issues'])->where('code', 'permission')->pluck('message')->implode(' '))
                ->accepted()
                ->default(false);
        }

        // The tenders the server re-checks after the till has already
        // completed the sale. The customer paid what the receipt says, so each
        // fix keeps that true rather than charging them again.
        if ($message = $saleIssue('voucher_invalid')) {
            $fields[] = Toggle::make('drop_vouchers')
                ->label('Post it without the voucher, at the price the customer paid')
                ->helperText($message.' The voucher is not redeemed; the amount it took off is given as a discount instead, so the invoice matches the receipt.')
                ->default(true);
        }

        if ($message = $saleIssue('points_short')) {
            $fields[] = Toggle::make('drop_points')
                ->label('Post it without redeeming the points, at the price the customer paid')
                ->helperText($message.' No points are taken; the amount they covered is given as a discount instead, so the invoice matches the receipt.')
                ->default(true);
        }

        if ($message = $saleIssue('credit_short')) {
            $fields[] = Toggle::make('leave_balance_on_account')
                ->label('Leave the difference owing on the customer\'s account')
                ->helperText($message.' The credit notes are drawn down by what they still hold, and the rest is left as a balance on this invoice for the customer to settle.')
                ->default(true);
        }

        if ($message = $saleIssue('credit_limit')) {
            $fields[] = Toggle::make('allow_over_credit_limit')
                ->label('I approve this customer going over their credit limit')
                ->helperText($message)
                ->accepted()
                ->default(false);
        }

        $fields[] = Textarea::make('note')
            ->label('Why is it being posted this way?')
            ->helperText('Kept with the sale and in the audit log.')
            ->required()
            ->minLength(3)
            ->maxLength(500)
            ->rows(2);

        return $fields;
    }

    private static function userCan(string $action): bool
    {
        return Auth::user()?->hasPermissionTo("pos_sync_issues.{$action}") ?? false;
    }
}
