<?php

namespace App\Filament\Pages;

use App\Exceptions\StorageNotConfiguredException;
use App\Exceptions\StorageQuotaExceededException;
use App\Filament\Forms\Components\PresetPicker;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Services\Ai\AiRecommendationSettings;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use App\Services\GrnDiscountCalculator;
use App\Services\PosSettings;
use App\Services\PriceSettings;
use App\Services\Storage\TenantStorage;
use App\Services\TenantSettingsWriter;
use App\Support\Ai\AiBrand;
use App\Support\Theme\ThemeFonts;
use App\Support\WhatsApp;
use Closure;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

/**
 * Administration → Business Settings: what a business sets for itself.
 *
 * Branding, business details, the customer display video and the invoice
 * footer were always here. Appearance, Till & checkout, Sales orders and
 * Purchasing moved here from Master Control, so the business keeps its own
 * day-to-day preferences. Each section needs its own `site_settings.edit_*`
 * permission. The new ones are given to no role, so only full administrators
 * have them until the business hands them on.
 *
 * Every value is stored in the same `tenant_settings` column as before, and
 * the moved sections save through {@see TenantSettingsWriter}, the same writer
 * Master Control uses.
 */
class SiteSettings extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $navigationLabel = 'Business Settings';

    protected static ?string $title = 'Business Settings';

    protected static ?string $slug = 'site-settings';

    protected string $view = 'filament.pages.site-settings';

    /**
     * The sections that moved from Master Control: permission suffix =>
     * settings section => the keys it may write there.
     */
    public const MOVED_SECTIONS = [
        'appearance' => ['theme' => ['preset', 'font_body', 'font_heading', 'radius', 'scale']],
        'pos' => ['pos' => [
            'default_layout', 'checkout_keypad', 'require_cash_received_confirmation', 'line_amount_changes_quantity',
            'show_discount_details', 'free_lot_selection', 'allow_amend', 'amend_window_minutes',
            'discount_limits_enabled', 'cashier_discount_share', 'default_product_attributes',
        ]],
        'sales_orders' => ['sales_order' => ['deadline_warning_days', 'auto_invoice', 'whatsapp_target']],
        'purchasing' => [
            'inventory' => ['free_goods_allocation'],
            'ai' => ['default_lead_time_days', 'safety_stock_days', 'order_cover_days', 'velocity_window_days', 'slow_moving_days'],
        ],
    ];

    private const SECTIONS = ['branding', 'business_details', 'customer_display', 'invoice_footer', 'appearance', 'pos', 'sales_orders', 'purchasing'];

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->hasPermissionTo('site_settings.access') ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canEditAnySection(): bool
    {
        foreach (self::SECTIONS as $section) {
            if (Auth::user()?->hasPermissionTo('site_settings.edit_'.$section)) {
                return true;
            }
        }

        return false;
    }

    public function mount(): void
    {
        $tenant = $this->tenant();
        $settings = $tenant->settingsRow()->firstOrCreate([]);
        $nested = $settings->toNestedArray();

        $this->form->fill([
            'app_name' => $settings->branding_app_name,
            'business_name' => $settings->invoice_business_name,
            'business_description' => $settings->invoice_business_description,
            'business_address' => $settings->invoice_business_address,
            'business_phone' => $settings->invoice_business_phone,
            'business_email' => $settings->invoice_business_email,
            'business_website' => $settings->invoice_business_website,
            'invoice_note' => $settings->invoice_note,
            'customer_display_media_url' => $settings->pos_customer_display_media_url,
            'settings' => [
                'theme' => $nested['theme'],
                'pos' => $nested['pos'],
                'sales_order' => $nested['sales_order'],
                'inventory' => $nested['inventory'],
                'ai' => $nested['ai'],
            ],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('App branding')
                    ->description('Update the name and logo shown in the app and on the login screen.')
                    ->disabled(fn (): bool => ! $this->canEditSection('branding'))
                    ->schema([
                        TextInput::make('app_name')
                            ->label('Site name')
                            ->maxLength(255),
                        View::make('filament.pages.site-logo-preview')
                            ->viewData(fn (): array => ['url' => $this->logoUrl('branding_logo_url')])
                            ->columnSpanFull(),
                        FileUpload::make('branding_logo_upload')
                            ->label('Site logo')
                            ->image()
                            ->maxSize(5120)
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp'])
                            ->storeFiles(false)
                            ->helperText('JPEG, PNG, GIF or WEBP up to 5 MB.'),
                    ])->columns(2),
                Section::make('Business details')
                    ->description('These details appear on printed invoices.')
                    ->disabled(fn (): bool => ! $this->canEditSection('business_details'))
                    ->schema([
                        TextInput::make('business_name')
                            ->label('Business name')
                            ->maxLength(255),
                        TextInput::make('business_description')
                            ->label('Business description')
                            ->maxLength(160)
                            ->helperText('One short line under the name, e.g. "Automotive parts & workshop services".'),
                        View::make('filament.pages.site-logo-preview')
                            ->viewData(fn (): array => ['url' => $this->logoUrl('invoice_business_logo')])
                            ->columnSpanFull(),
                        FileUpload::make('invoice_logo_upload')
                            ->label('Invoice logo')
                            ->image()
                            ->maxSize(5120)
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp'])
                            ->storeFiles(false)
                            ->helperText('Optional. If omitted, the site logo is used on invoices.'),
                        Textarea::make('business_address')
                            ->label('Business address')
                            ->rows(2)
                            ->maxLength(500)
                            ->columnSpanFull(),
                        TextInput::make('business_phone')
                            ->label('Contact number')
                            ->tel()
                            ->maxLength(100),
                        TextInput::make('business_email')
                            ->label('Contact email')
                            ->email()
                            ->maxLength(255),
                        TextInput::make('business_website')
                            ->label('Website')
                            ->maxLength(255),
                    ])->columns(2),
                Section::make('Customer display')
                    ->description('Optional welcome video shown on the customer-facing second screen while the till is idle.')
                    ->disabled(fn (): bool => ! $this->canEditSection('customer_display'))
                    ->schema([
                        TextInput::make('customer_display_media_url')
                            ->label('Welcome video URL')
                            ->url()
                            ->maxLength(2048)
                            ->placeholder('https://example.com/welcome.mp4')
                            ->helperText('Leave blank to use the built-in welcome screen.')
                            ->columnSpanFull(),
                    ]),
                Section::make('Invoice footer')
                    ->description('Optional text printed at the bottom of the bill, such as return terms or a thank-you message.')
                    ->disabled(fn (): bool => ! $this->canEditSection('invoice_footer'))
                    ->schema([
                        Textarea::make('invoice_note')
                            ->label('Footer text')
                            ->rows(3)
                            ->maxLength(2000)
                            ->columnSpanFull(),
                    ]),

                $this->appearanceSection(),
                $this->tillSection(),
                $this->salesOrderSection(),
                $this->purchasingSection(),
            ]);
    }

    protected function appearanceSection(): Section
    {
        $fontOptions = function (): array {
            $groups = [];
            foreach (ThemeFonts::all() as $key => $font) {
                $groups[$font['category']][$key] = $font['label'];
            }

            return $groups;
        };

        return Section::make('Appearance')
            ->description('Colours, fonts and corners of the app and its login page. The app repaints in the new look once saved.')
            ->disabled(fn (): bool => ! $this->canEditSection('appearance'))
            ->collapsible()
            ->collapsed()
            ->schema([
                PresetPicker::make('settings.theme.preset')
                    ->label('Colour preset')
                    ->columnSpanFull(),
                Select::make('settings.theme.font_body')
                    ->label('Body font')
                    ->native(false)
                    ->options($fontOptions),
                Select::make('settings.theme.font_heading')
                    ->label('Heading font')
                    ->native(false)
                    ->helperText('Leave blank to match the body font.')
                    ->options($fontOptions),
                Select::make('settings.theme.radius')
                    ->label('Corner radius')
                    ->native(false)
                    ->options(collect(ThemeFonts::RADII)->map(fn (array $r): string => $r['label'])->all()),
                Select::make('settings.theme.scale')
                    ->label('Type scale')
                    ->native(false)
                    ->helperText('How large headings are compared to body text.')
                    ->options(collect(ThemeFonts::SCALES)->map(fn (array $s): string => $s['label'])->all()),
            ])->columns(2);
    }

    protected function tillSection(): Section
    {
        $entered = fn (): bool => $this->costPriceMode() === PriceSettings::COST_ENTERED;

        return Section::make('Till & checkout')
            ->description('How the POS terminal behaves on every till of this business.')
            ->disabled(fn (): bool => ! $this->canEditSection('pos'))
            ->schema([
                Radio::make('settings.pos.default_layout')
                    ->label('Default terminal layout')
                    ->options(TenantSetting::POS_LAYOUTS)
                    ->descriptions([
                        'touch' => 'A product grid with a cart beside it, made for touchscreens.',
                        'keyboard' => 'The bill as a spreadsheet for high-volume counters: scan or type, arrow between cells, Space to pay.',
                    ])
                    ->required()
                    ->helperText('A cashier can still switch layouts on their own till, until this default changes and brings every till back to it.')
                    ->columnSpanFull(),
                Toggle::make('settings.pos.checkout_keypad')
                    ->label('Checkout keypad (touchscreen)')
                    ->helperText('On: a keypad for the amount plus Exact and likely notes, one tap each. Off: a single narrow column where the amount is typed.'),
                Toggle::make('settings.pos.require_cash_received_confirmation')
                    ->label('Confirm cash received (keyboard billing)')
                    ->helperText('On: the cashier types the cash actually received. Off: the amount owed is filled in as an exact cash payment.'),
                Toggle::make('settings.pos.line_amount_changes_quantity')
                    ->label('Line amount edits change quantity')
                    ->helperText('On: typing a line amount recalculates the quantity. Off: the quantity stays and the unit price changes, which needs price-edit permission.'),
                Toggle::make('settings.pos.show_discount_details')
                    ->label('Show discount details on invoice')
                    ->helperText('A highlighted discount section above the subtotal, with before/after totals.'),
                Toggle::make('settings.pos.free_lot_selection')
                    ->label('Cashiers may pick any lot')
                    ->helperText('On: a batch-tracked product can be sold from any lot with stock. Off: only the next lot to sell, unless the cashier may override batch selection.'),
                Toggle::make('settings.pos.allow_amend')
                    ->label('Allow sale amendment')
                    ->live()
                    ->helperText('On: a cashier may recall and amend a completed sale within the window below.'),
                TextInput::make('settings.pos.amend_window_minutes')
                    ->label('Amend window (minutes)')
                    ->numeric()->integer()->minValue(0)->maxValue(1440)
                    ->disabled(fn (Get $get): bool => ! $get('settings.pos.allow_amend')),
                Toggle::make('settings.pos.discount_limits_enabled')
                    ->label('Hold cashiers to their discount limit')
                    ->live()
                    // Entered costs: the Last Price needs approval passwords to go below it.
                    ->disabled(fn (): bool => $entered() && ! app(PosSettings::class)->approvalPasswordsEnabled())
                    ->helperText(fn (): string => $entered()
                        ? 'With entered costs, each item\'s Last Price is the lowest a cashier may sell at alone; below it the till asks for an approval password. Needs approval passwords on.'
                        : 'A cashier may discount down to the Cashier Discount Limit; below it the till asks for a discount authorization code, and nothing sells below the Minimum Selling Price.'),
                TextInput::make('settings.pos.cashier_discount_share')
                    ->label('Cashier share of the discount room')
                    ->numeric()->minValue(0)->maxValue(100)
                    ->suffix('%')
                    // Calculated costs only: an entered-cost Last Price left blank is the Selling Price.
                    ->disabled(fn (Get $get): bool => ! $get('settings.pos.discount_limits_enabled') || $entered())
                    ->helperText('Calculated costs only. At 50%, an item that sells for 150 with a minimum of 120 gets a limit of 135.'),
                Repeater::make('settings.pos.default_product_attributes')
                    ->label('Default product attributes')
                    ->helperText('Attribute names shown automatically on a new product. Values are entered per product.')
                    ->schema([
                        TextInput::make('key')->label('Attribute name')->required()->maxLength(100),
                    ])
                    ->defaultItems(0)
                    ->addActionLabel('Add default attribute')
                    ->columnSpanFull(),
            ])->columns(2);
    }

    protected function salesOrderSection(): Section
    {
        return Section::make('Sales orders')
            ->description('Deadlines, invoicing and the WhatsApp button on sales orders.')
            ->visible(fn (): bool => $this->tenant()->hasEntitlement('isms_sales_orders.access'))
            ->disabled(fn (): bool => ! $this->canEditSection('sales_orders'))
            ->schema([
                TextInput::make('settings.sales_order.deadline_warning_days')
                    ->label('Highlight deadlines within')
                    ->helperText('An order due inside this many days is shown in red. Overdue orders are always red. 0 turns the warning off.')
                    ->numeric()->integer()->minValue(0)->maxValue(365)
                    ->suffix('days'),
                Toggle::make('settings.sales_order.auto_invoice')
                    ->label('Invoice orders as they are created')
                    ->helperText('Every new order becomes an invoice at once: stock is deducted and any advance is banked. The invoice follows later edits to the order.'),
                TextInput::make('settings.sales_order.whatsapp_target')
                    ->label('WhatsApp destination')
                    ->placeholder('0771234567  or  https://chat.whatsapp.com/AbCdEf…')
                    ->maxLength(255)
                    ->helperText('A phone number opens a chat with the order filled in. A group invite link opens the group and copies the order to paste. Leave blank to hide the button.')
                    // Wrapped in a closure that RETURNS the rule, so Filament
                    // passes it through as a Laravel closure rule.
                    ->rule(fn (): Closure => static::whatsappTargetRule())
                    ->columnSpanFull(),
            ])->columns(2);
    }

    protected function purchasingSection(): Section
    {
        $calculated = fn (): bool => $this->costPriceMode() === PriceSettings::COST_CALCULATED;
        $ai = fn (): bool => app(AiRecommendationSettings::class)->enabled();

        return Section::make('Purchasing')
            ->description('Defaults for GRNs and for '.AiBrand::NAME.'\'s order recommendations.')
            ->visible(fn (): bool => $calculated() || $ai())
            ->disabled(fn (): bool => ! $this->canEditSection('purchasing'))
            ->schema([
                Radio::make('settings.inventory.free_goods_allocation')
                    ->label('Free goods are spread')
                    ->visible($calculated)
                    ->options([
                        GrnDiscountCalculator::FREE_GOODS_ITEM => 'Over the same item',
                        GrnDiscountCalculator::FREE_GOODS_BILL => 'Across the whole bill',
                    ])
                    ->descriptions([
                        GrnDiscountCalculator::FREE_GOODS_ITEM => '10 charged + 2 free: that item\'s net cost is divided by 12.',
                        GrnDiscountCalculator::FREE_GOODS_BILL => 'The whole net bill is divided over every unit received, by value.',
                    ])
                    ->required()
                    ->helperText('Where a new GRN starts; each GRN can choose for itself.')
                    ->columnSpanFull(),
                TextInput::make('settings.ai.default_lead_time_days')
                    ->label('Default supplier lead time')
                    ->visible($ai)
                    ->numeric()->integer()->minValue(0)->maxValue(365)
                    ->suffix('days')
                    ->helperText('Used when a supplier has no lead time of its own.'),
                TextInput::make('settings.ai.safety_stock_days')
                    ->label('Safety stock')
                    ->visible($ai)
                    ->numeric()->integer()->minValue(0)->maxValue(90)
                    ->suffix('days')
                    ->helperText('Extra cover on top of the lead time.'),
                TextInput::make('settings.ai.order_cover_days')
                    ->label('Order cover')
                    ->visible($ai)
                    ->numeric()->integer()->minValue(0)->maxValue(180)
                    ->suffix('days')
                    ->helperText('Days of sales a recommended order should cover once it arrives.'),
                Select::make('settings.ai.velocity_window_days')
                    ->label('Sales history to lean on')
                    ->visible($ai)
                    ->options([14 => '14 days', 30 => '30 days', 60 => '60 days', 90 => '90 days'])
                    ->helperText('Shorter reacts faster to trends; longer is steadier.'),
                TextInput::make('settings.ai.slow_moving_days')
                    ->label('Slow-moving after')
                    ->visible($ai)
                    ->numeric()->integer()->minValue(7)->maxValue(365)
                    ->suffix('days')
                    ->helperText('A product unsold this long is flagged slow-moving and no longer recommended.'),
            ])->columns(2);
    }

    public function save(): void
    {
        abort_unless(static::canEditAnySection(), 403);

        $data = $this->form->getState();
        $tenant = $this->tenant();
        $settings = $tenant->settingsRow()->firstOrCreate([]);

        $changes = [];
        $changedSections = [];

        if ($this->canEditSection('branding')) {
            try {
                $brandingLogo = $this->storeLogo($tenant, $data['branding_logo_upload'] ?? null)
                    ?? $settings->branding_logo_url;
            } catch (StorageQuotaExceededException|StorageNotConfiguredException $exception) {
                Notification::make()->title($exception->getMessage())->danger()->send();

                return;
            }
            $changes += [
                'branding_app_name' => $this->nullableText($data['app_name'] ?? null),
                'branding_logo_url' => $brandingLogo,
            ];
            $changedSections[] = 'branding';
        }

        if ($this->canEditSection('business_details')) {
            try {
                $invoiceLogo = $this->storeLogo($tenant, $data['invoice_logo_upload'] ?? null)
                    ?? $settings->invoice_business_logo;
            } catch (StorageQuotaExceededException|StorageNotConfiguredException $exception) {
                Notification::make()->title($exception->getMessage())->danger()->send();

                return;
            }
            $changes += [
                'invoice_business_name' => $this->nullableText($data['business_name'] ?? null),
                'invoice_business_description' => $this->nullableText($data['business_description'] ?? null),
                'invoice_business_logo' => $invoiceLogo,
                'invoice_business_address' => $this->nullableText($data['business_address'] ?? null),
                'invoice_business_phone' => $this->nullableText($data['business_phone'] ?? null),
                'invoice_business_email' => $this->nullableText($data['business_email'] ?? null),
                'invoice_business_website' => $this->nullableText($data['business_website'] ?? null),
            ];
            $changedSections[] = 'business_details';
        }

        if ($this->canEditSection('customer_display')) {
            $changes['pos_customer_display_media_url'] = $this->nullableText($data['customer_display_media_url'] ?? null);
            $changedSections[] = 'customer_display';
        }

        if ($this->canEditSection('invoice_footer')) {
            $changes['invoice_note'] = $this->nullableText($data['invoice_note'] ?? null);
            $changedSections[] = 'invoice_footer';
        }

        $settings->update($changes);

        // The moved sections: only the fields shown and enabled come back
        // from getState(), so a hidden or disabled one is left as stored.
        $writer = app(TenantSettingsWriter::class);
        foreach (self::MOVED_SECTIONS as $permission => $targets) {
            if (! $this->canEditSection($permission)) {
                continue;
            }

            foreach ($targets as $section => $keys) {
                $values = Arr::only((array) ($data['settings'][$section] ?? []), $keys);
                if ($values !== []) {
                    $writer->write($tenant, $section, $values);
                    $changedSections[] = $permission;
                }
            }
        }

        AuditLog::record('tenant.site_settings_updated', $settings, [
            'fields' => array_values(array_unique($changedSections)),
        ]);

        $tenant->flushEntitlementCache();

        Notification::make()->title('Business settings saved')->success()->send();
    }

    /**
     * A WhatsApp destination must be something {@see WhatsApp::linkForTarget()}
     * can turn into a URL, or the button it drives would open a broken tab.
     * Blank is fine: that is how the button is switched off.
     */
    protected static function whatsappTargetRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            if (WhatsApp::linkForTarget($value, 'test') === null) {
                $fail('Enter a phone number, a wa.me link, or a WhatsApp group invite link (https://chat.whatsapp.com/…).');
            }
        };
    }

    private function costPriceMode(): string
    {
        return $this->tenant()->settingsRow?->inventorySection()['cost_price_mode'] ?? PriceSettings::COST_ENTERED;
    }

    private function tenant(): Tenant
    {
        return app(CurrentContext::class)->tenant() ?? abort(403);
    }

    private function canEditSection(string $section): bool
    {
        return Auth::user()?->hasPermissionTo('site_settings.edit_'.$section) ?? false;
    }

    private function logoUrl(string $column): ?string
    {
        $value = $this->tenant()->settingsRow?->{$column};

        return app(TenantStorage::class)->resolveUrl($value);
    }

    private function storeLogo(Tenant $tenant, mixed $upload): ?string
    {
        if (is_array($upload)) {
            $upload = reset($upload);
        }
        if (! $upload instanceof UploadedFile) {
            return null;
        }

        app(CurrentContext::class)->setTenant($tenant);

        return app(TenantStorage::class)->putFile('logo', $upload);
    }

    private function nullableText(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
