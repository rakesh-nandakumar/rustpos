<?php

namespace App\Filament\Central\Resources\TenantResource\Pages;

use App\Filament\Central\Resources\TenantResource;
use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\Central\TenantDataPurge;
use App\Services\Tenancy\DataPurge\DataPurgeService;
use App\Services\Tenancy\DataPurge\DataRestoreService;
use App\Services\Tenancy\DataPurge\PurgeAbortedException;
use App\Services\Tenancy\DataPurge\PurgeCatalog;
use App\Services\Tenancy\DataPurge\PurgeConflictException;
use App\Services\Tenancy\DataPurge\PurgeGraph;
use App\Services\Tenancy\DataPurge\PurgePlanner;
use App\Services\Tenancy\DataPurge\PurgeToken;
use App\Services\Tenancy\DataPurge\TenantStateReconciler;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * Master Control → tenant → Data: bulk-delete whole categories of one tenant's
 * data behind a preview, the operator's password, a server-enforced delay and
 * a mandatory restorable backup; then browse, download and restore those
 * backups from History.
 *
 * Replaces the old "Reset data…" action on the edit page. The engine lives in
 * App\Services\Tenancy\DataPurge\* and the catalog in config/tenancy-purge.php;
 * this page only collects a selection and hands it over. The token a preview
 * issues pins the exact plan the operator saw, so what is deleted can never
 * differ from what was shown — a changed tenant is refused, not guessed at.
 */
class ManageTenantData extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;

    protected static string $resource = TenantResource::class;

    protected string $view = 'filament.central.tenant.data.page';

    protected static ?string $navigationLabel = 'Data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    /** select | preview | history */
    public string $tab = 'select';

    /** @var array<string, bool> category key => ticked */
    public array $selected = [];

    /** @var array<string, array<string, mixed>> category key => filter key => value */
    public array $filters = [];

    /** @var array<string, mixed>|null the previewed plan, as {@see PurgePlan::toSummary()} plus repairs */
    public ?array $plan = null;

    public ?string $planToken = null;

    public ?string $previewError = null;

    /** @var array<string, mixed>|null */
    public ?array $restoreReport = null;

    public ?string $restoreToken = null;

    public ?string $restoreError = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        $this->resetSelection();
    }

    public function getTitle(): string|Htmlable
    {
        return 'Data — '.$this->tenant()->name;
    }

    public function getHeading(): string|Htmlable
    {
        return $this->tenant()->name;
    }

    public function getSubheading(): ?string
    {
        return 'Bulk-delete this tenant\'s data by category. Every purge keeps a restorable backup for '.$this->retentionDays().' days.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToTenants')
                ->label('Back to Tenants')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(TenantResource::getUrl('index')),
        ];
    }

    /**
     * Every category grouped by module, with live row counts and the options
     * its filters offer.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function catalog(): array
    {
        return app(PurgeCatalog::class)->describe($this->tenant()->id);
    }

    public function retentionDays(): int
    {
        return (int) config('tenancy-purge.retention_days');
    }

    public function selectedCount(): int
    {
        return count(array_filter($this->selected));
    }

    /**
     * Ticks every transactional category (catalogue data and the stock
     * operations stay as they are), across the tenant or for one module.
     */
    public function quickSelect(?string $module = null): void
    {
        foreach ($this->catalog as $group) {
            if ($module !== null && $group['key'] !== $module) {
                continue;
            }

            foreach ($group['categories'] as $category) {
                if ($category['quick_select']) {
                    $this->selected[$category['key']] = true;
                }
            }
        }
    }

    public function clearSelection(): void
    {
        $this->resetSelection();
    }

    /**
     * Leaving a preview discards it: the selection may change, and the purge
     * button only ever confirms the plan that is on screen.
     */
    public function showTab(string $tab): void
    {
        $this->tab = $tab === 'history' ? 'history' : 'select';
        $this->plan = null;
        $this->planToken = null;
    }

    /**
     * Dry run: works out exactly what the selection would delete, and issues
     * the token the confirmed purge must present.
     */
    public function preview(): void
    {
        $this->previewError = null;
        $tenant = $this->tenant();

        try {
            $selections = app(PurgeCatalog::class)->normalize($this->selectionPayload(), $tenant->id);
            $plan = app(PurgePlanner::class)->plan($tenant->id, $selections);
        } catch (ValidationException $e) {
            $this->previewError = collect($e->errors())->flatten()->first();

            return;
        } catch (PurgeAbortedException $e) {
            $this->previewError = $e->getMessage();

            return;
        }

        if ($plan->isEmpty()) {
            $this->previewError = 'Nothing matches this selection, so there is no data to delete.';

            return;
        }

        $this->plan = [
            ...$plan->toSummary(app(PurgeGraph::class)),
            'reconcile' => app(TenantStateReconciler::class)->preview($plan),
        ];

        $this->planToken = PurgeToken::issue(PurgeToken::PURGE, [
            'tenant' => $tenant->id,
            'admin' => $this->admin()->id,
            'selections' => $selections,
            'fingerprint' => $plan->fingerprint,
        ]);

        $this->tab = 'preview';
    }

    public function purgeAction(): Action
    {
        return Action::make('purge')
            ->label(fn (): string => $this->confirmLabel().'…')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (): bool => $this->plan !== null)
            ->modalIcon(Heroicon::OutlinedShieldExclamation)
            ->modalIconColor('danger')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (): string => $this->confirmLabel().' in '.$this->tenant()->name.'?')
            ->modalDescription(fn (): string => 'This permanently applies the preview. A backup is kept for '.$this->retentionDays().' days and can be restored from History.')
            ->modalContent(fn () => view('filament.central.tenant.data.confirm-countdown', ['seconds' => $this->minConfirmSeconds()]))
            ->schema([
                TextInput::make('password')
                    ->label('Your password')
                    ->password()
                    ->required()
                    ->currentPassword(guard: 'central')
                    ->autocomplete('new-password'),
                Toggle::make('continue_numbering')
                    ->label('Continue numbering')
                    ->default(false)
                    ->helperText('On: the next invoice, order, GRN… numbers carry on after the deleted ones. Off (default): each series restarts from the highest number left — from 1 after a full wipe.'),
                Textarea::make('note')
                    ->label('Note for the audit log')
                    ->rows(2)
                    ->maxLength(500)
                    ->placeholder('e.g. Clearing the training data before go-live'),
            ])
            ->modalSubmitActionLabel(fn (): string => $this->confirmLabel())
            ->modalSubmitAction(fn (Action $action) => $action->extraAttributes($this->countdownAttributes()))
            ->action(function (array $data): void {
                $tenant = $this->tenant();
                $admin = $this->admin();

                try {
                    $claims = PurgeToken::read((string) $this->planToken, PurgeToken::PURGE);
                    $this->assertIssuedFor($claims, $admin);

                    $purge = app(DataPurgeService::class)->execute(
                        $tenant,
                        $claims['selections'],
                        $claims['fingerprint'],
                        $admin,
                        (bool) ($data['continue_numbering'] ?? false),
                        filled($data['note'] ?? null) ? (string) $data['note'] : null,
                    );
                } catch (ValidationException $e) {
                    $this->refusePurge('This confirmation can no longer be used', (string) collect($e->errors())->flatten()->first());

                    return;
                } catch (PurgeConflictException $e) {
                    $this->refusePurge('The tenant\'s data changed', $e->getMessage());

                    return;
                } catch (PurgeAbortedException $e) {
                    Notification::make()->title('The purge was refused')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                Notification::make()
                    ->title('Deleted '.number_format($purge->total_rows).' record(s)')
                    ->body('A backup is kept until '.$purge->expires_at->toFormattedDateString().' and can be restored from History.')
                    ->success()
                    ->persistent()
                    ->send();

                $this->resetSelection();
                $this->tab = 'history';
                unset($this->catalog);
            });
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => TenantDataPurge::query()
                ->where('tenant_id', $this->tenant()->id)
                ->with(['centralAdmin:id,name,email', 'restoredBy:id,name,email']))
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('No purges yet for this tenant')
            ->emptyStateIcon(Heroicon::OutlinedCircleStack)
            ->columns([
                TextColumn::make('created_at')
                    ->label('Date')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('centralAdmin.name')
                    ->label('Operator')
                    ->placeholder('—'),
                TextColumn::make('categories')
                    ->label('What')
                    ->state(fn (TenantDataPurge $record): string => $record->categoryLabels() ?: '—')
                    ->description(fn (TenantDataPurge $record): ?string => $record->note)
                    ->wrap(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->color(fn (string $state): string => match ($state) {
                        TenantDataPurge::STATUS_COMPLETED => 'success',
                        TenantDataPurge::STATUS_RESTORED => 'info',
                        default => 'gray',
                    })
                    ->description(fn (TenantDataPurge $record): ?string => $record->restored_at === null ? null
                        : 'by '.($record->restoredBy?->name ?? '—').' · '.$record->restored_at->toDayDateTimeString()),
                TextColumn::make('total_rows')
                    ->label('Rows')
                    ->numeric()
                    ->alignEnd(),
                TextColumn::make('backup_bytes')
                    ->label('Backup')
                    ->formatStateUsing(fn (TenantDataPurge $record): string => $record->backup_path === null ? '—' : TenantResource::formatBytes((int) $record->backup_bytes)),
                TextColumn::make('expires_at')
                    ->label('Expires')
                    ->date()
                    ->placeholder('—'),
            ])
            ->recordActions([
                Action::make('download')
                    ->label('Download')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('gray')
                    ->visible(fn (TenantDataPurge $record): bool => $record->backup_path !== null)
                    ->url(fn (TenantDataPurge $record): string => route('filament.central.tenants.data-backup.download', [
                        'tenant' => $this->tenant(),
                        'purge' => $record,
                    ])),
                $this->restoreAction(),
            ]);
    }

    /**
     * Dry-runs the restore when the modal opens (what would come back, what
     * would be renumbered, what cannot be restored and why), then restores on
     * confirmation. Anything the tenant entered since the purge is left alone.
     */
    protected function restoreAction(): Action
    {
        return Action::make('restore')
            ->label('Restore…')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->visible(fn (TenantDataPurge $record): bool => $record->isRestorable())
            ->modalHeading(fn (TenantDataPurge $record): string => 'Restore the backup of '.$record->created_at->toDayDateTimeString().'?')
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->modalIconColor('warning')
            ->modalWidth(Width::ThreeExtraLarge)
            ->mountUsing(function (TenantDataPurge $record, ?Schema $schema): void {
                $this->restoreReport = null;
                $this->restoreToken = null;
                $this->restoreError = null;

                try {
                    $this->restoreReport = app(DataRestoreService::class)->check($record);
                    $this->restoreToken = PurgeToken::issue(PurgeToken::RESTORE, [
                        'tenant' => $this->tenant()->id,
                        'admin' => $this->admin()->id,
                        'purge' => $record->id,
                    ]);
                } catch (PurgeAbortedException|PurgeConflictException $e) {
                    $this->restoreError = $e->getMessage();
                }

                $schema?->fill();
            })
            ->modalContent(fn () => view('filament.central.tenant.data.restore-report', [
                'report' => $this->restoreReport,
                'error' => $this->restoreError,
                'seconds' => $this->minConfirmSeconds(),
            ]))
            ->schema([
                TextInput::make('password')
                    ->label('Your password')
                    ->password()
                    ->required()
                    ->currentPassword(guard: 'central')
                    ->autocomplete('new-password')
                    ->visible(fn (): bool => $this->restoreError === null),
            ])
            ->modalSubmitActionLabel('Restore backup')
            ->modalSubmitAction(fn (Action $action) => $this->restoreError !== null
                ? false
                : $action->extraAttributes($this->countdownAttributes()))
            ->action(function (TenantDataPurge $record): void {
                $admin = $this->admin();

                try {
                    abort_unless($record->tenant_id === $this->tenant()->id, 404);

                    $claims = PurgeToken::read((string) $this->restoreToken, PurgeToken::RESTORE);
                    $this->assertIssuedFor($claims, $admin);

                    if ((int) ($claims['purge'] ?? 0) !== $record->id) {
                        throw ValidationException::withMessages(['token' => 'This confirmation was issued for a different purge. Open the restore again.']);
                    }

                    $report = app(DataRestoreService::class)->restore($record, $admin);
                } catch (ValidationException $e) {
                    Notification::make()->title('This confirmation can no longer be used')->body((string) collect($e->errors())->flatten()->first())->danger()->send();

                    return;
                } catch (PurgeAbortedException|PurgeConflictException $e) {
                    Notification::make()->title('The restore was refused')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                Notification::make()
                    ->title('Restored '.number_format($report['total_restored']).' record(s)')
                    ->body($report['skipped']['total'] > 0 ? number_format($report['skipped']['total']).' record(s) could not be restored.' : null)
                    ->success()
                    ->persistent()
                    ->send();

                $this->restoreReport = null;
                $this->restoreToken = null;
                unset($this->catalog);
            });
    }

    /**
     * "Delete 1,234 records", or — for a preview that only zeroes stock —
     * "Zero 56 stock figures".
     */
    protected function confirmLabel(): string
    {
        $rows = (int) ($this->plan['total_rows'] ?? 0);

        return $rows > 0
            ? 'Delete '.number_format($rows).' '.Str::plural('record', $rows)
            : 'Zero '.number_format((int) ($this->plan['zero_stock']['rows'] ?? 0)).' stock figures';
    }

    /**
     * The selection in the shape {@see PurgeCatalog::normalize()} validates.
     *
     * @return list<array{key: string, filters: array<string, mixed>}>
     */
    protected function selectionPayload(): array
    {
        $payload = [];

        foreach (array_keys(array_filter($this->selected)) as $key) {
            $payload[] = ['key' => (string) $key, 'filters' => $this->filters[$key] ?? []];
        }

        return $payload;
    }

    /**
     * Unticks everything and gives every filter its empty value — a list for
     * the branch/status chips (Livewire binds a checkbox group to an array
     * only when the property already is one), a from/to pair for dates.
     */
    protected function resetSelection(): void
    {
        $this->selected = [];
        $this->filters = [];
        $this->plan = null;
        $this->planToken = null;
        $this->previewError = null;

        foreach (config('tenancy-purge.categories') as $key => $category) {
            foreach ($category['filters'] as $spec) {
                $this->filters[$key][$spec['key']] = $spec['type'] === 'date' ? ['from' => '', 'to' => ''] : [];
            }
        }
    }

    protected function refusePurge(string $title, string $message): void
    {
        Notification::make()->title($title)->body($message.' Preview again to continue.')->warning()->persistent()->send();

        $this->plan = null;
        $this->planToken = null;
        $this->tab = 'select';
        unset($this->catalog);
    }

    /**
     * The confirm button stays disabled for the server's minimum confirmation
     * delay. The countdown itself runs in the modal content
     * (data/confirm-countdown) and publishes the seconds left to an Alpine
     * store: the button already carries Filament's own x-data, so it can only
     * bind to state that lives outside it. The server enforces the same delay
     * on the token ({@see PurgeToken::read()}), so this is only the visible
     * half of the rule.
     *
     * @return array<string, string>
     */
    protected function countdownAttributes(): array
    {
        return [
            'x-bind:disabled' => '($store.confirmCountdown ?? 0) > 0',
        ];
    }

    protected function minConfirmSeconds(): int
    {
        return (int) config('tenancy-purge.min_confirm_seconds');
    }

    /**
     * @param  array<string, mixed>  $claims
     *
     * @throws ValidationException
     */
    protected function assertIssuedFor(array $claims, CentralAdmin $admin): void
    {
        if ((int) ($claims['tenant'] ?? 0) !== $this->tenant()->id || (int) ($claims['admin'] ?? 0) !== $admin->id) {
            throw ValidationException::withMessages(['token' => 'This confirmation was issued for a different tenant or operator.']);
        }
    }

    protected function tenant(): Tenant
    {
        /** @var Tenant */
        return $this->getRecord();
    }

    protected function admin(): CentralAdmin
    {
        /** @var CentralAdmin */
        return Auth::guard('central')->user();
    }
}
