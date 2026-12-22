<?php

namespace App\Filament\Central\Resources\TenantResource\Pages;

use App\Exceptions\StorageQuotaExceededException;
use App\Filament\Central\Resources\TenantResource;
use App\Filament\Support\TaQuarantineActions;
use App\Models\Central\CustomInvoiceTemplate;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Models\Reference\Currency;
use App\Models\Reference\Locale;
use App\Services\CurrentContext;
use App\Services\PriceSettings;
use App\Services\ProductTrackingSettings;
use App\Services\StockSeederService;
use App\Services\Storage\TenantStorage;
use App\Services\TenantSettingsWriter;
use App\Support\Invoice\InvoiceBusiness;
use App\Support\Invoice\SampleInvoice;
use App\Support\Locale\TimezoneOptions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Master Control → tenant → Settings: only what the platform decides for a
 * business. That is who it is, its archived invoices, its tax registration and
 * invoice template, and its setup (currency, timezone, how stock and costs are
 * tracked).
 *
 * The rest moved off this page:
 *  - feature on/off switches (loyalty, vouchers, customer display, ...) →
 *    the Entitlements tab ({@see ManageTenantEntitlements});
 *  - day-to-day preferences (till behaviour, sales orders, purchasing, theme,
 *    business details) → the business's own Administration → Business Settings
 *    ({@see \App\Filament\Pages\SiteSettings}), behind a permission each.
 * Every setting is still stored where it always was; only its screen moved.
 *
 * Each tab saves only the settings it shows ({@see self::OWNED}), so a stale
 * copy of this page can never overwrite what the business changed on its own.
 */
class EditTenant extends EditRecord
{
    protected static string $resource = TenantResource::class;

    protected static ?string $navigationLabel = 'Settings';

    /**
     * The settings this page writes, by section. Anything else in a section
     * belongs to another screen and is left alone.
     */
    public const OWNED = [
        'invoice' => ['tin', 'business_registration_no', 'vat_enabled', 'tax_registration_no', 'template'],
        'locale' => ['currency', 'locale', 'timezone'],
        'inventory' => ['cost_tracking_mode', 'cost_price_mode', 'tracking_mode', 'allowed_modes'],
    ];

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Tenant')
                    ->description(sprintf('The tenant\'s identity on the platform. %s changes are lower-cased on save.', TenantResource::slugLabel()))
                    ->schema([
                        TextInput::make('name')->label('Company Name')->required()->maxLength(255),
                        TextInput::make('slug')
                            ->label(TenantResource::slugLabel())
                            ->required()->maxLength(63)->alphaDash()
                            ->rules([
                                fn (?Tenant $record) => Rule::unique('tenants', 'slug')->ignore($record?->id),
                                Rule::notIn(config('tenancy.reserved_slugs', [])),
                            ])
                            ->suffix(TenantResource::slugSuffix())
                            ->helperText(fn (): string => TenantResource::slugHelperText())
                            ->dehydrateStateUsing(fn (?string $state): string => Str::lower((string) $state)),
                        View::make('filament.central.tenant.logo-preview')
                            ->viewData(fn (Get $get): array => ['url' => $this->resolveStored($get('settings.branding.logo_url'))])
                            ->columnSpanFull(),
                        FileUpload::make('branding_logo_upload')
                            ->label('Logo')
                            ->image()
                            ->maxSize(5120)
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp'])
                            ->storeFiles(false)
                            ->helperText('JPEG, PNG, GIF or WEBP, up to 5MB. Replaces the current logo shown above. Shown on the tenant\'s login page, panel and POS terminal.')
                            ->columnSpanFull(),
                    ])->columns(1),

                TenantResource::taSettingsSection(),

                Tabs::make('Settings')->tabs([
                    Tab::make('Invoice & tax')
                        ->schema([
                            Section::make('Tax registration')
                                ->description('Business name, address, phone, email, website and logo are kept up to date by the business itself, in Administration → Business Settings.')
                                ->schema([
                                    TextInput::make('settings.invoice.tin')
                                        ->label('TIN (Taxpayer Identification Number)')
                                        ->maxLength(100)
                                        ->helperText('Printed on every invoice and receipt when filled in, whether or not the business is VAT-registered.'),

                                    TextInput::make('settings.invoice.business_registration_no')
                                        ->label('Business registration no.')
                                        ->maxLength(100),

                                    Toggle::make('settings.invoice.vat_enabled')
                                        ->label('VAT registered')
                                        ->live()
                                        ->default(false)
                                        ->helperText('Off by default. Off hides VAT everywhere for this tenant: no VAT rate on products or invoices, no VAT at checkout, no VAT figure or "Tax Invoice" heading on any print.'),

                                    TextInput::make('settings.invoice.tax_registration_no')
                                        ->label('VAT registration no.')
                                        ->maxLength(100)
                                        ->visible(fn (Get $get): bool => (bool) $get('settings.invoice.vat_enabled'))
                                        // A VAT-registered seller must head the
                                        // document "Tax Invoice"; leaving this
                                        // blank prints a plain "Invoice".
                                        ->helperText('Filling this in changes the document title to "Tax Invoice".'),
                                ])->columns(2),

                            Section::make('Invoice template')
                                ->schema([
                                    Select::make('settings.invoice.template')
                                        ->label('Template')
                                        ->options(fn (): array => [
                                            'default' => 'Default (Classic)',
                                            'template2' => 'Template 2 (Modern)',
                                            'template3' => 'Template 3 (Card Style)',
                                            ...CustomInvoiceTemplate::where('is_active', true)
                                                ->pluck('name', 'id')
                                                ->map(fn ($name, $id) => "Custom: $name")
                                                ->toArray(),
                                        ])
                                        ->default('default')
                                        ->live()
                                        ->helperText('Used for every invoice this tenant prints.'),
                                ]),

                            View::make('filament.central.tenant.invoice-preview')
                                ->viewData(fn (Get $get): array => $this->invoicePreviewData($get))
                                ->columnSpanFull(),

                            $this->tabSaveAction('invoice', 'Save invoice & tax', ['invoice']),
                        ])->columns(1),

                    Tab::make('Setup')
                        ->schema([
                            Section::make('Locale')
                                ->schema([
                                    Select::make('settings.locale.currency')
                                        ->label('Currency')
                                        ->native(false)
                                        ->searchable()
                                        ->options(fn (): array => Currency::selectOptions())
                                        ->helperText('Drives the symbol on invoices and every money figure in the app.')
                                        ->extraAlpineAttributes(static::previewSelectAttributes('locale.currency')),

                                    Select::make('settings.locale.locale')
                                        ->label('Locale')
                                        ->native(false)
                                        ->searchable()
                                        ->options(fn (): array => Locale::selectOptions())
                                        ->helperText('Number and date formatting throughout the tenant\'s app.'),

                                    Select::make('settings.locale.timezone')
                                        ->label('Timezone')
                                        ->native(false)
                                        ->searchable()
                                        ->options(fn (): array => TimezoneOptions::grouped())
                                        ->helperText('Drives the header clock and every date/time shown to this tenant.'),
                                ])->columns(3),

                            Section::make('Costs')
                                ->schema([
                                    Radio::make('settings.inventory.cost_tracking_mode')
                                        ->label('Cost tracking')
                                        ->options(['disabled' => 'Disabled', 'optional' => 'Optional', 'required' => 'Required'])
                                        ->descriptions([
                                            'disabled' => 'Hide purchase costs and Gross Profit. Existing costs are preserved.',
                                            'optional' => 'Allow unknown costs. Gross Profit is marked Estimated when costs are missing.',
                                            'required' => 'Require purchase costs on new GRNs and opening stock. Enter 0 for verified zero cost. Historical missing costs never block sales.',
                                        ])
                                        ->default('optional')->required(),
                                    Radio::make('settings.inventory.cost_price_mode')
                                        ->label('Cost Price on GRNs')
                                        ->options([
                                            PriceSettings::COST_ENTERED => 'Entered (default)',
                                            PriceSettings::COST_CALCULATED => 'Calculated',
                                        ])
                                        ->descriptions([
                                            PriceSettings::COST_ENTERED => 'The cost is entered on the GRN. The till is held only to the discount permissions on the role.',
                                            PriceSettings::COST_CALCULATED => 'Worked out on the GRN from the Supplier Price, less discounts, with free goods spread last. Brings supplier price lists, the Minimum Selling Price, the Cashier Discount Limit and discount authorization codes.',
                                        ])
                                        ->default(TenantSetting::INVENTORY_DEFAULTS['cost_price_mode'])
                                        ->required(),
                                ])->columns(2),

                            Section::make('Product tracking')
                                ->description('Pick one fixed shape to remove the tracking choice from the product form, or "Custom" and tick the shapes this business uses. Products keep their own tracking underneath and go back to it under "Custom".')
                                ->schema([
                                    Radio::make('settings.inventory.tracking_mode')
                                        ->hiddenLabel()
                                        ->options(array_map(fn (array $option): string => $option['label'], ProductTrackingSettings::OPTIONS))
                                        ->descriptions(array_map(fn (array $option): string => $option['description'], ProductTrackingSettings::OPTIONS))
                                        ->default(TenantSetting::INVENTORY_DEFAULTS['tracking_mode'])
                                        ->required()
                                        ->live()
                                        ->columnSpanFull(),
                                    // Only meaningful for "Custom": a locked mode is
                                    // one shape by definition. Hidden fields are not
                                    // validated, so a locked tenant is never blocked
                                    // by an empty list here.
                                    CheckboxList::make('settings.inventory.allowed_modes')
                                        ->label('Tracking types to offer')
                                        ->options(ProductTrackingSettings::profileLabels())
                                        ->descriptions(ProductTrackingSettings::CHOICE_HINTS)
                                        ->default(TenantSetting::INVENTORY_DEFAULTS['allowed_modes'])
                                        ->helperText('Tick two or more and the product form offers just those; tick exactly one and every product is simply that.')
                                        ->visible(fn (Get $get): bool => $get('settings.inventory.tracking_mode') === ProductTrackingSettings::MODE_FLEXIBLE)
                                        ->required()
                                        ->minItems(1)
                                        ->columnSpanFull(),
                                ]),

                            $this->tabSaveAction('setup', 'Save setup', ['locale', 'inventory']),
                        ])->columns(1),
                ])->columnSpanFull(),

                // The invoice preview is repainted client-side by this script
                // as the currency changes, without a ->live() round-trip.
                View::make('filament.central.tenant.partials.preview-bridge')
                    // The stored currency is the bridge's baseline until the
                    // Setup-tab select boots; without it an early repaint
                    // would reformat every amount with the default symbol.
                    ->viewData(fn (Get $get): array => ['currency' => $get('settings.locale.currency')])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Attributes for the currency Select that drives the live preview: picking
     * an option announces that the value may have changed, and the preview
     * bridge repaints from the current state.
     *
     * @return array<string, string>
     */
    protected static function previewSelectAttributes(string $bind): array
    {
        return [
            'data-preview-bind' => $bind,
            'data-preview-value' => 'select.state',
            'x-on:click' => '$nextTick(() => window.dispatchEvent(new CustomEvent(\'preview:change\')))',
            'x-on:keyup' => '$nextTick(() => window.dispatchEvent(new CustomEvent(\'preview:change\')))',
        ];
    }

    /**
     * The invoice preview renders the real print layouts against a worst-case
     * sample sale, so a landlord approves the actual document rather than a
     * mock-up of one. The business details on it are the ones the business
     * keeps in its own Business Settings.
     *
     * @return array<string, mixed>
     */
    protected function invoicePreviewData(Get $get): array
    {
        $invoice = (array) ($get('settings.invoice') ?? []);
        $invoice['business_logo'] = $this->resolveStored($invoice['business_logo'] ?? null);

        $branding = (array) ($get('settings.branding') ?? []);
        $branding['logo_url'] = static::previewImageUrl($get('branding_logo_upload'))
            ?? $this->resolveStored($branding['logo_url'] ?? null);

        $business = InvoiceBusiness::fromSettings([
            'invoice' => $invoice,
            'branding' => $branding,
        ]);

        $symbol = TenantSettingsWriter::currencySymbolFor($get('settings.locale.currency'));
        $template = $get('settings.invoice.template') ?? 'default';

        return [
            'doc' => SampleInvoice::build($business, $symbol ?? 'Rs.'),
            'template' => $template,
            'customTemplate' => is_numeric($template) ? CustomInvoiceTemplate::find($template) : null,
        ];
    }

    /**
     * A saved logo is a storage path on the tenant's source, so it has to be
     * resolved before a preview can show it. The central domain binds no tenant
     * to the request, hence the explicit record.
     */
    protected function resolveStored(mixed $value): ?string
    {
        return app(TenantStorage::class)->resolveUrl(
            is_string($value) ? $value : null,
            $this->record instanceof Tenant ? $this->record : null,
        );
    }

    /**
     * A pending FileUpload holds a TemporaryUploadedFile (nothing is written
     * until the page is saved). Livewire can serve it a preview URL; anything
     * unexpected degrades to null rather than breaking the preview.
     */
    protected static function previewImageUrl(mixed $state): ?string
    {
        if (is_array($state)) {
            $state = reset($state);
        }

        if (! $state instanceof TemporaryUploadedFile) {
            return null;
        }

        try {
            return $state->temporaryUrl();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Features and entitlements have their own tab now (see the sub-navigation),
     * so the header keeps only support actions. The destructive one-offs sit in
     * a single Danger zone group, a deliberate extra click away.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToTenants')
                ->label('Back to Tenants')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(TenantResource::getUrl('index')),

            Action::make('impersonate')
                ->label('Impersonate')
                ->icon(Heroicon::OutlinedUserCircle)
                ->requiresConfirmation()
                ->modalDescription('Opens a support session as this tenant\'s administrator. The hand-off is written to their audit trail.')
                ->action(fn (Tenant $record) => TenantResource::startImpersonation($record)),

            TaQuarantineActions::quarantine(),
            TaQuarantineActions::release(),

            ActionGroup::make([
                Action::make('resetAdminPassword')
                    ->label('Reset admin password')
                    ->icon(Heroicon::OutlinedLockClosed)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('Resets the tenant administrator to the default password and forces a change at next login.')
                    ->action(fn () => TenantResource::resetAdminPassword($this->record)),

                Action::make('seedStockUnits')
                    ->label('Seed Stock Units')
                    ->icon(Heroicon::OutlinedCube)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Seed stock units on this LIVE tenant?')
                    ->modalIcon(Heroicon::OutlinedExclamationTriangle)
                    ->modalIconColor('warning')
                    ->modalDescription('This writes stock into a live, trading tenant. For every product with at least one active, priced lot, adds 100 stock units to that lot at its existing selling price. Existing stock is not removed or changed, but the added quantity is real and will appear as sellable stock immediately.')
                    ->modalSubmitActionLabel('Seed Stock Units')
                    ->action(function (): void {
                        /** @var Tenant $tenant */
                        $tenant = $this->record;

                        try {
                            $result = app(CurrentContext::class)->runForTenant(
                                $tenant,
                                fn (): array => app(StockSeederService::class)->seedPricedBatches(100),
                            );
                        } catch (\Throwable $e) {
                            Notification::make()
                                ->title('Seeding failed')
                                ->body($e->getMessage())
                                ->danger()
                                ->persistent()
                                ->send();

                            return;
                        }

                        TenantResource::audit($tenant, 'tenant.stock_units_seeded', $result);

                        Notification::make()
                            ->title('Stock units seeded')
                            ->body(sprintf(
                                'Added %d stock units across %d products, at each product\'s existing lot price.',
                                $result['units'],
                                $result['products'],
                            ))
                            ->success()
                            ->persistent()
                            ->send();
                    }),
            ])
                ->label('Danger zone')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color('danger')
                ->button(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Tenant $tenant */
        $tenant = $this->record;

        $data['settings'] = $tenant->settingsRow?->toNestedArray() ?? [];

        return $data;
    }

    /**
     * A tab's own Save button: persists only that tab's settings, leaving
     * the rest of the page in draft.
     *
     * @param  list<string>  $sections
     */
    protected function tabSaveAction(string $name, string $label, array $sections): Actions
    {
        return Actions::make([
            Action::make("save_{$name}_section")
                ->label($label)
                ->color('primary')
                ->action(function () use ($sections, $label): void {
                    foreach ($sections as $section) {
                        $this->persistSection($section);
                    }

                    Notification::make()->title(Str::after($label, 'Save ').' saved.')->success()->send();
                }),
        ]);
    }

    /**
     * Persist one settings section from the form's current raw state (the tab
     * Save buttons skip the field rules; {@see TenantSettingsWriter} cleans).
     */
    public function saveSection(string $section): void
    {
        abort_unless(array_key_exists($section, self::OWNED), 404);

        $this->persistSection($section);

        Notification::make()->title(ucfirst($section).' settings saved.')->success()->send();
    }

    protected function persistSection(string $section): void
    {
        /** @var Tenant $tenant */
        $tenant = $this->record;

        $values = Arr::only((array) data_get($this->form->getRawState(), "settings.{$section}", []), self::OWNED[$section]);

        app(TenantSettingsWriter::class)->write($tenant, $section, $values);

        TenantResource::audit($tenant, 'tenant.settings_updated', ['fields' => array_keys($values)]);
    }

    /**
     * The upload goes through the same quota-checked TenantStorage pipeline as
     * every other tenant file. CurrentContext has no tenant bound on the
     * central domain, so it is set explicitly for the duration of the write.
     *
     * Returns the storage PATH, not a resolved URL: a path still points at the
     * right file after the tenant moves storage, an absolute URL does not.
     */
    protected function storeLogoUpload(Tenant $tenant, mixed $upload): ?string
    {
        if (is_array($upload)) {
            $upload = reset($upload);
        }

        if (! $upload instanceof UploadedFile) {
            return null;
        }

        app(CurrentContext::class)->setTenant($tenant);

        try {
            return app(TenantStorage::class)->putFile('logo', $upload);
        } catch (StorageQuotaExceededException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return null;
        }
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Tenant $tenant */
        $tenant = $record;

        $tenant->update([
            'name' => $data['name'],
            'slug' => Str::lower($data['slug']),
            'is_ta_enabled' => $data['is_ta_enabled'] ?? false,
            'ta_percentage' => $data['ta_percentage'] ?? null,
            'ta_daily_thresholds' => $data['ta_daily_thresholds'] ?? null,
        ]);

        $writer = app(TenantSettingsWriter::class);
        $fields = [];

        $logo = $this->storeLogoUpload($tenant, $data['branding_logo_upload'] ?? null);
        if ($logo !== null) {
            $writer->write($tenant, 'branding', ['logo_url' => $logo]);
            $fields[] = 'logo_url';
        }

        foreach (self::OWNED as $section => $keys) {
            $values = Arr::only((array) ($data['settings'][$section] ?? []), $keys);
            $writer->write($tenant, $section, $values);
            $fields = [...$fields, ...array_keys($values)];
        }

        TenantResource::audit($tenant, 'tenant.settings_updated', ['fields' => $fields]);

        return $tenant->refresh();
    }

    protected function getRedirectUrl(): string
    {
        return TenantResource::getUrl('index');
    }
}
