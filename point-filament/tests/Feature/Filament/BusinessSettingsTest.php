<?php

use App\Filament\Pages\SiteSettings;
use App\Models\AuditLog as AuditLogModel;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Models\Permission;
use App\Services\Ai\AiRecommendationSettings;
use App\Services\AppSettings;
use App\Services\PosSettings;
use App\Services\PriceSettings;
use App\Support\Theme\ThemeFonts;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Administration → Business Settings: the day-to-day preferences that moved
 * here from Master Control (Appearance, Till & checkout, Sales orders,
 * Purchasing). Each section has its own permission; every value is still read
 * by the tills from the same column as before.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('lets a full administrator change the till preferences the terminal reads', function (): void {
    $this->actingAs(fullAdmin());

    Livewire::test(SiteSettings::class)
        ->assertFormFieldIsEnabled('settings.pos.default_layout')
        ->fillForm(['settings' => ['pos' => [
            'default_layout' => 'keyboard',
            'checkout_keypad' => false,
            'require_cash_received_confirmation' => false,
            'line_amount_changes_quantity' => false,
            'show_discount_details' => true,
            'free_lot_selection' => false,
            'allow_amend' => true,
            'amend_window_minutes' => 15,
        ]]])
        ->call('save')
        ->assertHasNoFormErrors();

    $pos = app(PosSettings::class);
    expect($pos->defaultLayout())->toBe('keyboard')
        ->and($pos->checkoutKeypad())->toBeFalse()
        ->and($pos->requireCashReceivedConfirmation())->toBeFalse()
        ->and($pos->lineAmountChangesQuantity())->toBeFalse()
        ->and($pos->showDiscountDetails())->toBeTrue()
        ->and($pos->freeLotSelection())->toBeFalse()
        ->and($pos->allowAmend())->toBeTrue()
        ->and($pos->amendWindowMinutes())->toBe(15);

    $log = AuditLogModel::where('action', 'tenant.site_settings_updated')->latest('id')->firstOrFail();
    expect($log->context['fields'])->toContain('pos');
});

it('stamps a change of the default layout so every till comes back to it', function (): void {
    $this->actingAs(fullAdmin());
    expect(app(PosSettings::class)->defaultLayoutChangedAt())->toBeNull();

    Livewire::test(SiteSettings::class)
        ->fillForm(['settings' => ['pos' => ['default_layout' => 'keyboard']]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(app(PosSettings::class)->defaultLayoutChangedAt())->not->toBeNull();
});

it('saves default product attributes trimmed, and refuses a blank one', function (): void {
    $this->actingAs(fullAdmin());

    Livewire::test(SiteSettings::class)
        ->fillForm(['settings' => ['pos' => ['default_product_attributes' => [['key' => ' Color '], ['key' => 'Size']]]]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(currentTestTenant()->refresh()->settingsRow->pos_default_product_attributes)
        ->toBe([['key' => 'Color'], ['key' => 'Size']]);

    Livewire::test(SiteSettings::class)
        ->set('data.settings.pos.default_product_attributes', [['key' => '   ']])
        ->call('save')
        ->assertHasErrors(['data.settings.pos.default_product_attributes.0.key']);

    expect(currentTestTenant()->refresh()->settingsRow->pos_default_product_attributes)
        ->toBe([['key' => 'Color'], ['key' => 'Size']]);
});

it('saves the sales order preferences', function (): void {
    $this->actingAs(fullAdmin());

    Livewire::test(SiteSettings::class)
        ->fillForm(['settings' => ['sales_order' => ['auto_invoice' => true, 'deadline_warning_days' => 14, 'whatsapp_target' => '0771234567']]])
        ->call('save')
        ->assertHasNoFormErrors();

    $section = currentTestTenant()->refresh()->settingsRow->salesOrderSection();
    expect($section['auto_invoice'])->toBeTrue()
        ->and($section['deadline_warning_days'])->toBe(14)
        ->and($section['whatsapp_target'])->toBe('0771234567')
        ->and(app(AppSettings::class)->salesOrderAutoInvoice())->toBeTrue();

    Livewire::test(SiteSettings::class)
        ->fillForm(['settings' => ['sales_order' => ['whatsapp_target' => 'not a number']]])
        ->call('save')
        ->assertHasFormErrors(['settings.sales_order.whatsapp_target']);
});

it('saves the purchasing defaults and the AI parameters', function (): void {
    setTenantSettings(['inventory_cost_price_mode' => PriceSettings::COST_CALCULATED, 'ai_recommendations_enabled' => true]);
    $this->actingAs(fullAdmin());

    Livewire::test(SiteSettings::class)
        ->assertFormFieldIsVisible('settings.inventory.free_goods_allocation')
        ->fillForm(['settings' => [
            'inventory' => ['free_goods_allocation' => 'bill'],
            'ai' => ['default_lead_time_days' => 9, 'safety_stock_days' => 4, 'order_cover_days' => 21, 'velocity_window_days' => 60, 'slow_moving_days' => 45],
        ]])
        ->call('save')
        ->assertHasNoFormErrors();

    $ai = app(AiRecommendationSettings::class);
    expect(app(PriceSettings::class)->freeGoodsAllocation())->toBe('bill')
        ->and($ai->defaultLeadTimeDays())->toBe(9)
        ->and($ai->safetyStockDays())->toBe(4)
        ->and($ai->orderCoverDays())->toBe(21)
        ->and($ai->velocityWindowDays())->toBe(60)
        ->and($ai->slowMovingDays())->toBe(45)
        // Costs are still worked out the way Master Control set them.
        ->and(app(PriceSettings::class)->costCalculated())->toBeTrue();
});

it('shows a section only while its feature is on', function (): void {
    setTenantSettings(['inventory_cost_price_mode' => PriceSettings::COST_ENTERED, 'ai_recommendations_enabled' => false]);
    $this->actingAs(fullAdmin());

    Livewire::test(SiteSettings::class)
        ->assertFormFieldIsHidden('settings.inventory.free_goods_allocation')
        ->assertFormFieldIsHidden('settings.ai.default_lead_time_days');

    setTenantSettings(['ai_recommendations_enabled' => true]);

    Livewire::test(SiteSettings::class)
        ->assertFormFieldIsHidden('settings.inventory.free_goods_allocation')
        ->assertFormFieldIsVisible('settings.ai.default_lead_time_days');
});

it('holds the discount limit switch until approval passwords are on, with entered costs', function (): void {
    setTenantSettings(['inventory_cost_price_mode' => PriceSettings::COST_ENTERED, 'pos_approval_passwords_enabled' => false]);
    $this->actingAs(fullAdmin());

    Livewire::test(SiteSettings::class)
        ->assertFormFieldIsDisabled('settings.pos.discount_limits_enabled')
        ->assertFormFieldIsDisabled('settings.pos.cashier_discount_share');

    setTenantSettings(['inventory_cost_price_mode' => PriceSettings::COST_CALCULATED]);

    Livewire::test(SiteSettings::class)
        ->assertFormFieldIsEnabled('settings.pos.discount_limits_enabled')
        ->fillForm(['settings' => ['pos' => ['discount_limits_enabled' => true, 'cashier_discount_share' => 30]]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(app(PriceSettings::class)->discountLimitsEnabled())->toBeTrue()
        ->and(app(PriceSettings::class)->cashierDiscountShare())->toBe(30.0);
});

it('keeps a section read-only without its permission, and never saves it', function (): void {
    setTenantSettings(['pos_checkout_keypad' => true, 'sales_order_auto_invoice' => false]);
    $this->actingAs(userWithPermissions('site_settings.access', 'site_settings.edit_sales_orders'));

    $page = Livewire::test(SiteSettings::class)
        ->assertFormFieldIsDisabled('settings.pos.checkout_keypad')
        ->assertFormFieldIsDisabled('settings.theme.font_body')
        ->assertFormFieldIsEnabled('settings.sales_order.auto_invoice');

    // A crafted request for the disabled section changes nothing.
    $page->set('data.settings.pos.checkout_keypad', false)
        ->set('data.settings.sales_order.auto_invoice', true)
        ->call('save')
        ->assertHasNoFormErrors();

    $settings = currentTestTenant()->refresh()->settingsRow;
    expect($settings->pos_checkout_keypad)->toBeTrue()
        ->and($settings->sales_order_auto_invoice)->toBeTrue();
});

it('refuses the page to someone who may not open it', function (): void {
    $this->actingAs(userWithPermissions('dashboard.access'));

    expect(SiteSettings::canAccess())->toBeFalse();
});

it('gives the moved sections to no role but full administrators', function (): void {
    $manager = userWithPermissions('site_settings.access', 'site_settings.edit_branding');
    $this->actingAs($manager);

    foreach (['appearance', 'pos', 'sales_orders', 'purchasing'] as $section) {
        expect($manager->hasPermissionTo("site_settings.edit_{$section}"))->toBeFalse();
    }

    $this->actingAs(fullAdmin());
    expect(auth()->user()->hasPermissionTo('site_settings.edit_pos'))->toBeTrue();
});

it('changes the theme from Appearance', function (): void {
    $this->actingAs(fullAdmin());

    Livewire::test(SiteSettings::class)
        ->fillForm(['settings' => ['theme' => ['font_body' => array_key_first(ThemeFonts::all())]]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(currentTestTenant()->refresh()->settingsRow->theme_font_body)->toBe(array_key_first(ThemeFonts::all()));
});

it('leaves every other setting exactly as it was when a section is saved', function (): void {
    setTenantSettings([
        'pos_loyalty_enabled' => false, 'pos_vouchers_enabled' => false, 'pos_allow_negative_stock' => true,
        'pos_steady_cash_float' => true, 'invoice_vat_enabled' => true, 'locale_timezone' => 'Asia/Colombo',
        'inventory_tracking_mode' => 'batch', 'ai_recommendations_enabled' => false,
    ]);
    $before = currentTestTenant()->refresh()->settingsRow->toNestedArray();
    $this->actingAs(fullAdmin());

    Livewire::test(SiteSettings::class)
        ->fillForm(['settings' => ['pos' => ['checkout_keypad' => false]]])
        ->call('save')
        ->assertHasNoFormErrors();

    $after = currentTestTenant()->refresh()->settingsRow->toNestedArray();
    $before['pos']['checkout_keypad'] = false;

    expect($after)->toEqual($before);
    expect(TenantSetting::POS_DEFAULTS['checkout_keypad'])->toBeTrue();
});

it('adds the new section permissions only to tenants whose ceiling already opens the page', function (): void {
    $migration = require database_path('migrations/2026_12_19_100000_register_business_settings_permissions.php');
    $new = ['site_settings.edit_appearance', 'site_settings.edit_pos', 'site_settings.edit_sales_orders', 'site_settings.edit_purchasing'];

    $withPage = currentTestTenant();
    $withPage->entitlements()->sync(Permission::whereIn('name', ['pos.access', 'site_settings.access'])->pluck('id'));
    $withPage->flushEntitlementCache();
    $withoutPage = Tenant::create(['name' => 'No page', 'slug' => 'no-page-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    $withoutPage->entitlements()->sync(Permission::whereIn('name', ['pos.access'])->pluck('id'));
    $open = Tenant::create(['name' => 'Open', 'slug' => 'open-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    $manager = userWithPermissions('site_settings.access', 'site_settings.edit_branding');

    $migration->up();
    $migration->up(); // and running it again changes nothing

    expect($withPage->entitledPermissionNames())->toContain('pos.access', 'site_settings.access', ...$new)
        ->and(DB::table('tenant_permissions')->where('tenant_id', $withPage->id)->count())->toBe(6)
        ->and(Tenant::entitledPermissionNamesFor($withoutPage->id))->toBe(['pos.access'])
        // No ceiling: still reaches everything, and still has no rows.
        ->and(DB::table('tenant_permissions')->where('tenant_id', $open->id)->count())->toBe(0)
        ->and($open->hasEntitlement('site_settings.edit_pos'))->toBeTrue()
        // No role was given them.
        ->and($manager->fresh()->hasPermissionTo('site_settings.edit_pos'))->toBeFalse();
});

it('changes nothing the tills read when every screen is opened and saved as it stands', function (): void {
    // A tenant mixing non-default values with columns never set at all.
    setTenantSettings([
        'pos_loyalty_enabled' => false, 'pos_vouchers_enabled' => false, 'pos_allow_amend' => false,
        'pos_amend_window_minutes' => 45, 'pos_default_layout' => 'keyboard', 'pos_checkout_keypad' => false,
        'pos_customer_display_enabled' => true, 'pos_customer_display_numpad_enabled' => true,
        'pos_employee_commission_enabled' => true, 'pos_employee_commission_rate' => 0.25,
        'pos_cashier_discount_share' => 35, 'pos_steady_cash_float' => true, 'pos_walkin_only' => true,
        'pos_default_product_attributes' => [['key' => 'Size']],
        'sales_order_auto_invoice' => true, 'sales_order_whatsapp_target' => '0771234567',
        'inventory_cost_price_mode' => PriceSettings::COST_CALCULATED, 'inventory_free_goods_allocation' => 'bill',
        'inventory_tracking_mode' => 'flexible', 'inventory_allowed_modes' => ['batch', 'batch_expiry'],
        'ai_recommendations_enabled' => true, 'ai_order_cover_days' => 20,
        'invoice_vat_enabled' => true, 'invoice_tin' => '4001', 'locale_timezone' => 'Asia/Colombo',
        'theme_preset' => null, 'theme_font_body' => null,
    ]);
    $tenant = currentTestTenant();
    $read = fn (): array => [
        'nested' => $tenant->refresh()->settingsRow->toNestedArray(),
        'pos' => app(PosSettings::class)->forTenant($tenant),
        'ai' => app(AiRecommendationSettings::class)->forTenant($tenant),
        'app' => app(AppSettings::class)->forTenant($tenant),
    ];
    $before = $read();

    $this->actingAs(fullAdmin());
    Livewire::test(SiteSettings::class)->call('save')->assertHasNoFormErrors();

    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
    $this->actingAs(\App\Models\Central\CentralAdmin::create([
        'name' => 'Landlord', 'email' => 'landlord-'.uniqid().'@vellix.test', 'password' => bcrypt('password'),
    ]), 'central');
    Livewire::test(\App\Filament\Central\Resources\TenantResource\Pages\ManageTenantEntitlements::class, ['record' => $tenant->getKey()])
        ->call('saveFeatures')
        ->assertHasNoErrors();
    Livewire::test(\App\Filament\Central\Resources\TenantResource\Pages\EditTenant::class, ['record' => $tenant->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($read())->toEqual($before);
});
