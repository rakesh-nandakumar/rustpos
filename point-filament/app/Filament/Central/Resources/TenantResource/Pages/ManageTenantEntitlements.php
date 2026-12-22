<?php

namespace App\Filament\Central\Resources\TenantResource\Pages;

use App\Filament\Central\Resources\TenantResource;
use App\Filament\Support\PermissionMatrix;
use App\Models\Central\Tenant;
use App\Services\TenantSettingsWriter;
use App\Support\TenantFeatures;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Master Control → tenant → Entitlements: everything this tenant may use.
 *
 * Features are the per-tenant on/off switches that used to sit in the POS and
 * Vellix AI tabs of Settings. They are saved into the same `tenant_settings`
 * columns as before ({@see TenantFeatures}). Modules & permissions is the
 * entitlement ceiling that used to be a modal on Settings. The two save
 * separately, so ticking a module never rewrites a feature and the other way
 * round.
 */
class ManageTenantEntitlements extends Page
{
    use InteractsWithRecord;

    protected static string $resource = TenantResource::class;

    protected string $view = 'filament.central.tenant.entitlements';

    protected static ?string $navigationLabel = 'Entitlements';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        $this->form->fill([
            'features' => TenantFeatures::valuesFor($this->tenant()->settingsRow),
            'permissions' => $this->tenant()->entitledPermissionNames(),
        ]);
    }

    public function getTitle(): string|Htmlable
    {
        return 'Entitlements — '.$this->tenant()->name;
    }

    public function getHeading(): string|Htmlable
    {
        return $this->tenant()->name;
    }

    public function getSubheading(): ?string
    {
        return 'What this business may use. The business sets its own day-to-day preferences in its app, under Administration → Business Settings.';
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

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Features')
                    ->description('Switch whole features on or off for this business. Who may use a feature inside the business is still decided by its roles.')
                    ->schema([
                        ...$this->featureToggles(),
                        Actions::make([
                            Action::make('saveFeatures')
                                ->label('Save features')
                                ->action(fn () => $this->saveFeatures()),
                        ])->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make('Modules & permissions')
                    ->description('The outer ceiling: the business\'s own roles can never grant beyond what is ticked here, and unticking a module hides it for the whole business.')
                    ->schema([
                        PermissionMatrix::checkboxList('permissions')
                            ->label('Permissions this tenant may use'),
                        Actions::make([
                            Action::make('saveModules')
                                ->label('Save modules')
                                ->action(fn () => $this->saveModules()),
                        ]),
                    ]),
            ]);
    }

    /**
     * @return list<Toggle>
     */
    protected function featureToggles(): array
    {
        $toggles = [];

        foreach (TenantFeatures::all() as $key => $feature) {
            $toggle = Toggle::make("features.{$key}")
                ->label($feature['label'])
                ->helperText($feature['hint']);

            $needs = $feature['needs'] ?? [];
            if ($needs !== []) {
                $toggle->disabled(fn (Get $get): bool => collect($needs)->contains(fn (string $need): bool => ! $get("features.{$need}")))
                    ->dehydrated();
            }

            if ($key === 'credit_sales') {
                $toggle->disabled(fn (Get $get): bool => (bool) $get('features.walkin_only'))->dehydrated();
            }

            // What the others depend on repaints them as it changes.
            if (in_array($key, ['loyalty', 'customer_display', 'walkin_only'], true)) {
                $toggle->live();
            }

            $toggles[] = $toggle;
        }

        return $toggles;
    }

    public function saveFeatures(): void
    {
        $tenant = $this->tenant();
        $before = TenantFeatures::valuesFor($tenant->settingsRow);
        $values = (array) data_get($this->form->getRawState(), 'features', []);

        $writer = app(TenantSettingsWriter::class);
        foreach (TenantFeatures::toSections($values) as $section => $settings) {
            $writer->write($tenant, $section, $settings);
        }

        $after = TenantFeatures::valuesFor($tenant->refresh()->settingsRow);
        $changes = [];
        foreach ($after as $key => $on) {
            if ($before[$key] !== $on) {
                $changes[$key] = ['from' => $before[$key], 'to' => $on];
            }
        }

        if ($changes !== []) {
            TenantResource::audit($tenant, 'tenant.features_updated', ['changes' => $changes]);
        }

        Notification::make()->title('Features saved.')->success()->send();
    }

    public function saveModules(): void
    {
        $permissions = data_get($this->form->getRawState(), 'permissions', []);

        TenantResource::updateEntitlements($this->tenant(), is_array($permissions) ? $permissions : []);
    }

    protected function tenant(): Tenant
    {
        /** @var Tenant */
        return $this->record;
    }
}
