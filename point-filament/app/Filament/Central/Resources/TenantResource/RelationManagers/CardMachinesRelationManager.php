<?php

namespace App\Filament\Central\Resources\TenantResource\RelationManagers;

use App\Models\Branch;
use App\Models\Central\Tenant;
use App\Models\Sales\CardMachine;
use App\Models\Sales\CardMachineMovement;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use App\Services\DocumentNumberService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Card machine (bank card terminal) management for a tenant, from the landlord
 * panel — the card-terminal counterpart of {@see TillsRelationManager}.
 *
 * It lists every machine of the tenant with its set-up (branch, bank, terminal
 * and merchant IDs, archive-machine switch) and the balance each one is
 * expected to hold: its ledger of card sales, reversals, refunds, adjustments
 * and settlements (docs/card-machines.md). The ledger itself is never edited
 * from here — settling and adjusting stay with the tenant's own users, who
 * hold the settlement slips.
 */
class CardMachinesRelationManager extends RelationManager
{
    protected static string $relationship = 'cardMachines';

    protected static ?string $title = 'Card Machines';

    protected static ?string $recordTitleAttribute = 'name';

    /** Landlord panel — no per-model policy, see BranchesRelationManager. */
    protected static bool $shouldSkipAuthorization = true;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('identifier')
                ->label('Identifier')
                ->disabled()
                ->dehydrated(false)
                ->placeholder('Generated automatically')
                ->helperText('Assigned automatically when the card machine is created.'),
            TextInput::make('name')
                ->required()
                ->maxLength(100)
                ->placeholder('Front counter')
                ->helperText('What the cashier sees when asked which machine a card was paid on.'),
            Select::make('branch_id')
                ->label('Branch')
                ->required()
                // Only this tenant's ACTIVE branches — the picker must never
                // leak another tenant's rows into a landlord screen, and an
                // inactive branch must not accept new machines.
                ->options(fn (): array => Branch::query()
                    ->where('tenant_id', $this->getOwnerRecord()->getKey())
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->all())
                ->helperText('The branch whose tills use this machine. Only active branches are listed.')
                ->searchable(),
            TextInput::make('provider')
                ->label('Bank / provider')
                ->maxLength(100)
                ->placeholder('Commercial Bank'),
            TextInput::make('terminal_id')
                ->label('Terminal ID (TID)')
                ->maxLength(50)
                ->helperText('Printed on every slip — matches a settlement to this machine.'),
            TextInput::make('merchant_id')
                ->label('Merchant ID (MID)')
                ->maxLength(50),
            Textarea::make('notes')->maxLength(500)->rows(2)->columnSpanFull(),
            Toggle::make('is_active')
                ->label('Active')
                ->default(true)
                ->helperText('ON: cashiers can pick this machine for a card payment. OFF: it is no longer offered; its balance and history stay.'),
            Toggle::make('is_ta_machine')
                ->label('Archive machine')
                ->default(false)
                ->helperText('ON: a POS sale paid on this machine is automatically added to Archived Invoices and left out of normal invoice lists and reports.'),
        ])->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->description('The bank card terminals of this tenant and what each is expected to hold: card payments taken on it, less reversals, card refunds and what has been settled to the bank. Settlements and balance adjustments are recorded by the tenant\'s own users.')
            // The balance and last settlement are worked out in the same query
            // as the list, one subquery each — the figures CardMachineResource
            // shows on the tenant's own Card Machines page.
            ->modifyQueryUsing(function (Builder $query): Builder {
                $balance = DB::table('card_machine_movements')
                    ->selectRaw("COALESCE(SUM(CASE WHEN type = '".CardMachineMovement::IN."' THEN amount ELSE -amount END), 0)")
                    ->whereColumn('card_machine_movements.card_machine_id', 'card_machines.id');

                $lastSettled = DB::table('card_machine_settlements')
                    ->selectRaw('MAX(settled_at)')
                    ->whereColumn('card_machine_settlements.card_machine_id', 'card_machines.id');

                return $query
                    ->select('card_machines.*')
                    ->selectSub($balance, 'expected_balance')
                    ->selectSub($lastSettled, 'last_settled_at');
            })
            ->columns([
                TextColumn::make('identifier')->searchable()->sortable(),
                TextColumn::make('name')
                    ->searchable()
                    ->description(fn (CardMachine $record): ?string => $record->provider),
                TextColumn::make('branch.name')->label('Branch')->placeholder('—'),
                TextColumn::make('terminal_id')->label('TID')->placeholder('—')->searchable(),
                TextColumn::make('merchant_id')->label('MID')->placeholder('—')->toggleable(),
                TextColumn::make('expected_balance')
                    ->label('Expected balance')
                    ->money(fn (): string => $this->currency())
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('last_settled_at')
                    ->label('Last settled')
                    ->dateTime('d M Y, H:i')
                    ->placeholder('Never')
                    ->sortable(),
                IconColumn::make('is_ta_machine')->label('Archive')->boolean()->toggleable(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->filters([
                SelectFilter::make('branch_id')->label('Branch')->relationship('branch', 'name')->searchable()->preload(),
                TernaryFilter::make('is_active')->label('Active'),
                TernaryFilter::make('is_ta_machine')->label('Archived-invoice machine'),
            ])
            ->defaultSort('name')
            ->headerActions([
                CreateAction::make()
                    // Central has no tenant bound to the request (landlord
                    // panel, `central` guard) — DocumentNumberService's
                    // per-tenant counter needs one explicitly, the same idiom
                    // TillsRelationManager uses.
                    ->mutateFormDataUsing(function (array $data): array {
                        $data['identifier'] = app(CurrentContext::class)->runForTenant(
                            $this->getOwnerRecord(),
                            fn () => app(DocumentNumberService::class)->next('card_machine'),
                        );

                        return $data;
                    })
                    ->after(fn (CardMachine $record) => static::auditMachine($record, 'card_machine.created')),
            ])
            ->recordActions([
                EditAction::make()
                    ->after(fn (CardMachine $record) => static::auditMachine($record, 'card_machine.updated')),
                DeleteAction::make()
                    ->before(function (CardMachine $record, Action $action): void {
                        // A machine still holding money the bank has not
                        // settled cannot simply disappear from the books.
                        if (abs(static::expectedBalance($record)) <= 0.001) {
                            return;
                        }

                        Notification::make()
                            ->title('This card machine still has an expected balance.')
                            ->body('It must be settled (or adjusted to nothing) in the tenant\'s Card Machines before it is deleted — or switch it off instead.')
                            ->danger()
                            ->send();
                        $action->halt();
                    })
                    ->after(fn (CardMachine $record) => static::auditMachine($record, 'card_machine.deleted')),
            ]);
    }

    /** The tenant's currency, for the balance column (the landlord has none bound). */
    protected function currency(): string
    {
        /** @var Tenant $tenant */
        $tenant = $this->getOwnerRecord();
        $code = $tenant->setting('locale.currency');

        return is_string($code) && trim($code) !== '' ? strtoupper(trim($code)) : 'LKR';
    }

    /** What the machine's ledger says it should hold: everything booked on, less everything taken off. */
    protected static function expectedBalance(CardMachine $machine): float
    {
        return round((float) DB::table('card_machine_movements')
            ->where('card_machine_id', $machine->getKey())
            ->selectRaw("COALESCE(SUM(CASE WHEN type = '".CardMachineMovement::IN."' THEN amount ELSE -amount END), 0) as balance")
            ->value('balance'), 2);
    }

    /**
     * Landlord card machine operations land in the tenant's audit trail with
     * the central operator's identity in the context (actor_id stays null —
     * they are not a tenant user), mirroring TillsRelationManager::auditTill().
     */
    protected static function auditMachine(CardMachine $machine, string $action): void
    {
        $tenant = $machine->tenant_id ? Tenant::query()->find($machine->tenant_id) : null;

        if ($tenant === null) {
            return;
        }

        $verb = match ($action) {
            'card_machine.created' => 'Created',
            'card_machine.deleted' => 'Deleted',
            default => 'Updated',
        };

        $context = [
            'name' => $machine->name,
            'identifier' => $machine->identifier,
            'branch' => $machine->branch?->name,
            'description' => $verb.' card machine "'.$machine->name.'".',
            'central_admin' => Auth::guard('central')->user()?->email,
        ];

        app(CurrentContext::class)->runForTenant($tenant, fn () => AuditLog::record($action, $machine, $context));
    }
}
