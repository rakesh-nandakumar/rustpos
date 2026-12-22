<?php

namespace App\Models\Central;

use App\Services\Ai\AiRecommendationSettings;
use App\Services\AppSettings;
use App\Services\GrnDiscountCalculator;
use App\Services\PosSettings;
use App\Services\PriceSettings;
use App\Services\ProductTrackingSettings;
use App\Support\Pricing\PriceLevels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per tenant — the landlord-editable Branding / Invoice business
 * identity / Theme / Locale / POS configuration shown on the Master Control
 * tenant detail page. Central data, like {@see Tenant} itself: never
 * tenant-scoped.
 *
 * The `invoice` section is the single source of the business identity printed
 * on every invoice: the nine landlord-managed fields plus a repeatable branch
 * list. Everything else on a print (invoice number, dates, party details,
 * lines, tax breakdown, totals, payments) comes from the invoice record itself
 * and is never landlord-configurable.
 */
class TenantSetting extends Model
{
    protected $fillable = [
        'tenant_id',
        'branding_app_name', 'branding_logo_url', 'branding_login_heading', 'branding_login_subtitle', 'branding_panel_color', 'branding_logo_backdrop',
        'invoice_business_name', 'invoice_business_logo', 'invoice_business_address', 'invoice_business_phone',
        'invoice_business_email', 'invoice_business_website', 'invoice_business_registration_no',
        'invoice_tax_registration_no', 'invoice_tin', 'invoice_business_description', 'invoice_branches', 'invoice_vat_enabled',
        'invoice_note', 'invoice_template',
        'pos_show_discount_details',
        'locale_currency', 'locale_currency_symbol', 'locale_locale', 'locale_timezone',
        'theme_primary', 'theme_secondary', 'theme_background', 'theme_foreground', 'theme_radius', 'theme_font_family',
        'theme_preset', 'theme_font_body', 'theme_font_heading', 'theme_scale',
        'pos_credit_sales_enabled',
        'pos_walkin_only', 'pos_amend_window_minutes', 'pos_allow_amend',
        'pos_loyalty_enabled', 'pos_vouchers_enabled', 'pos_unlisted_items_enabled', 'pos_employee_commission_enabled', 'pos_employee_commission_given', 'pos_employee_commission_rate', 'pos_show_discount_details',
        'pos_customer_display_enabled', 'pos_customer_display_numpad_enabled', 'pos_customer_display_media_url',
        'pos_free_lot_selection', 'pos_default_layout', 'pos_default_layout_set_at', 'pos_checkout_keypad', 'pos_require_cash_received_confirmation', 'pos_approval_passwords_enabled', 'pos_allow_negative_stock',
        'pos_discount_limits_enabled', 'pos_cashier_discount_share',
        'pos_line_amount_changes_quantity', 'pos_show_extended_close_report', 'pos_steady_cash_float', 'pos_default_product_attributes',
        'sales_order_deadline_warning_days', 'sales_order_auto_invoice', 'sales_order_whatsapp_target',
        'inventory_tracking_mode', 'inventory_allowed_modes', 'cost_tracking_mode',
        'inventory_cost_price_mode', 'inventory_free_goods_allocation',
        'ai_recommendations_enabled', 'ai_default_lead_time_days', 'ai_safety_stock_days',
        'ai_order_cover_days', 'ai_velocity_window_days', 'ai_slow_moving_days',
    ];

    /**
     * Defaults applied when a tenant has no settings row yet, so consumers
     * never have to null-coalesce operational flags into an unsafe state.
     */
    public const POS_DEFAULTS = [
        'walkin_only' => false,
        // Off: the till takes every sale in full. On: a sale to a registered
        // customer may leave a balance on their account, within that
        // customer's own credit rules. See PosSettings::creditSalesEnabled().
        'credit_sales_enabled' => false,
        'amend_window_minutes' => 30,
        'allow_amend' => true,
        'loyalty_enabled' => true,
        'vouchers_enabled' => true,
        'employee_commission_enabled' => false,
        // Whether the workspace gives commission at all (HRIS → Commission
        // settings). Sale points are earned either way.
        'employee_commission_given' => true,
        // Percent of each sale its employees share as commission: 0.05%.
        'employee_commission_rate' => 0.05,
        'show_discount_details' => false,
        // Off by default. Selling something the system has never heard of is a
        // deliberate relaxation of stock discipline, so a tenant opts in.
        'unlisted_items_enabled' => false,
        // The customer-facing second screen, and the loyalty keypad on it.
        // Both off by default: a single-screen till must not grow a control
        // for a monitor it hasn't got, and the keypad is meaningless without
        // the screen that carries it.
        'customer_display_enabled' => false,
        'customer_display_numpad_enabled' => false,
        'customer_display_media_url' => null,
        // On: a cashier may sell a batch-tracked product from any lot with
        // stock, not only the next one to sell. See PosSettings::freeLotSelection().
        'free_lot_selection' => true,
        // The layout every till opens in. Touch — the terminal as it has
        // always been — until a landlord chooses keyboard billing. See
        // PosSettings::defaultLayout().
        'default_layout' => 'touch',
        // When the default last changed — null while it never has.
        'default_layout_set_at' => null,
        // On, line amount input continues to calculate quantity. Off, it
        // keeps quantity fixed and calculates a unit price instead.
        'line_amount_changes_quantity' => true,
        // The touchscreen checkout's amount keypad, and the second column it
        // needs. On: the checkout as it is today. See PosSettings::checkoutKeypad().
        'checkout_keypad' => true,
        // Cash on keyboard billing must be typed over the balance placeholder
        // before it is accepted. Off fills in the exact amount owed instead.
        'require_cash_received_confirmation' => true,
        // Off: nothing asks for an approval password (Administration → Approval
        // Passwords is hidden, the till and GRNs work as they always did). A
        // landlord switches it on for a business that wants them. See
        // PosSettings::approvalPasswordsEnabled().
        'approval_passwords_enabled' => false,
        'default_product_attributes' => [],
        'allow_negative_stock' => false,
        // Whether manual discounts and price changes at the till are held to
        // the Cashier Discount Limit (and, with a code, the Minimum Selling
        // Price). Only goods that have them are held: no known cost and no limit
        // on the lot means no restriction (no markup counts as 0%). See DiscountLimits.
        'discount_limits_enabled' => true,
        // How much of the room between the two a cashier has by default.
        'cashier_discount_share' => PriceLevels::DEFAULT_CASHIER_SHARE,
        // Show extended close report with additional details
        'show_extended_close_report' => false,
        // Off: a till opens on the amount it was closed with. On: it opens on
        // the amount it was opened with last time, for a business that keeps
        // the same float in the drawer; closing then only asks to confirm.
        // See PosSettings::steadyCashFloat().
        'steady_cash_float' => false,
    ];

    /**
     * The POS terminal's two layouts, as Master Control offers them.
     */
    public const POS_LAYOUTS = [
        'touch' => 'Touchscreen',
        'keyboard' => 'Keyboard billing',
    ];

    /**
     * As POS_DEFAULTS, for the sales order section. Auto-invoice defaults off:
     * the existing behaviour (take the order, invoice it later by hand) is what
     * a tenant gets until someone deliberately turns it on.
     */
    public const SALES_ORDER_DEFAULTS = [
        'deadline_warning_days' => 3,
        'auto_invoice' => false,
        'whatsapp_target' => null,
    ];

    /**
     * 'flexible' with every tracking shape on offer — today's existing
     * per-product tracking behaviour — so a tenant with no settings row yet,
     * or one that has never touched this setting, is completely unaffected by
     * this feature existing. `allowed_modes` only matters while the mode is
     * 'flexible': it is the list of shapes the product form offers.
     */
    public const INVENTORY_DEFAULTS = [
        // Cost Price comes out of the supplier's bill, or is entered on the
        // GRN as it was before. See PriceSettings.
        'cost_price_mode' => PriceSettings::COST_ENTERED,
        'free_goods_allocation' => GrnDiscountCalculator::FREE_GOODS_ITEM,
        'tracking_mode' => 'flexible',
        'allowed_modes' => ['none', 'batch', 'batch_expiry', 'batch_serial', 'batch_expiry_serial'],
    ];

    /**
     * Vellix AI's order recommendation engine (App\Services\Ai), tenant-wide
     * — the Master Control "Vellix AI" tab. Enabled by default: every tenant
     * gets AI Recommendations on the PO create page, the AI Recommendations
     * hub and the dashboard widget from day one, unless a landlord switches
     * it off. See docs/vellix-ai-order-recommendations.md for what each
     * parameter feeds into.
     */
    public const AI_DEFAULTS = [
        'recommendations_enabled' => true,
        'default_lead_time_days' => 7,
        'safety_stock_days' => 3,
        'order_cover_days' => 14,
        'velocity_window_days' => 30,
        'slow_moving_days' => 60,
    ];

    protected function casts(): array
    {
        return [
            'invoice_branches' => 'array',
            'invoice_vat_enabled' => 'boolean',
            'pos_walkin_only' => 'boolean',
            'pos_credit_sales_enabled' => 'boolean',
            'pos_amend_window_minutes' => 'integer',
            'pos_allow_amend' => 'boolean',
            'pos_loyalty_enabled' => 'boolean',
            'pos_vouchers_enabled' => 'boolean',
            'pos_unlisted_items_enabled' => 'boolean',
            'pos_employee_commission_enabled' => 'boolean',
            'pos_employee_commission_given' => 'boolean',
            'pos_employee_commission_rate' => 'float',
            'pos_show_discount_details' => 'boolean',
            'pos_customer_display_enabled' => 'boolean',
            'pos_customer_display_numpad_enabled' => 'boolean',
            'pos_free_lot_selection' => 'boolean',
            'pos_default_layout_set_at' => 'datetime',
            'pos_checkout_keypad' => 'boolean',
            'pos_require_cash_received_confirmation' => 'boolean',
            'pos_approval_passwords_enabled' => 'boolean',
            'pos_allow_negative_stock' => 'boolean',
            'pos_discount_limits_enabled' => 'boolean',
            'pos_cashier_discount_share' => 'float',
            'pos_default_product_attributes' => 'array',
            'pos_line_amount_changes_quantity' => 'boolean',
            'pos_show_extended_close_report' => 'boolean',
            'pos_steady_cash_float' => 'boolean',
            'sales_order_deadline_warning_days' => 'integer',
            'sales_order_auto_invoice' => 'boolean',
            'inventory_allowed_modes' => 'array',
            'ai_recommendations_enabled' => 'boolean',
            'ai_default_lead_time_days' => 'integer',
            'ai_safety_stock_days' => 'integer',
            'ai_order_cover_days' => 'integer',
            'ai_velocity_window_days' => 'integer',
            'ai_slow_moving_days' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Every change of the default terminal layout is stamped, however it
        // is saved (either Master Control save button, a seeder, a test):
        // tills compare their own layout choice against this stamp, so a
        // change in Master Control brings every till back to the default —
        // even a change and a change back between two visits to a till.
        static::saving(function (self $setting): void {
            $before = self::posLayout($setting->getOriginal('pos_default_layout'));

            if ($setting->isDirty('pos_default_layout') && self::posLayout($setting->pos_default_layout) !== $before) {
                $setting->pos_default_layout_set_at = now();
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Reshape into the nested {branding, invoice, locale, theme, pos} structure
     * the settings form and the invoice print layer expect — so consumers don't
     * need to know this is backed by flat columns.
     *
     * @return array<string, array<string, mixed>>
     */
    public function toNestedArray(): array
    {
        return [
            'branding' => [
                'app_name' => $this->branding_app_name,
                'logo_url' => $this->branding_logo_url,
                'login_heading' => $this->branding_login_heading,
                'login_subtitle' => $this->branding_login_subtitle,
                'panel_color' => $this->branding_panel_color,
                'logo_backdrop' => $this->branding_logo_backdrop,
            ],
            'invoice' => [
                'business_name' => $this->invoice_business_name,
                'business_logo' => $this->invoice_business_logo,
                'business_address' => $this->invoice_business_address,
                'business_phone' => $this->invoice_business_phone,
                'business_email' => $this->invoice_business_email,
                'business_website' => $this->invoice_business_website,
                'business_registration_no' => $this->invoice_business_registration_no,
                'tax_registration_no' => $this->invoice_tax_registration_no,
                'tin' => $this->invoice_tin,
                'business_description' => $this->invoice_business_description,
                'branches' => $this->branchList(),
                'vat_enabled' => (bool) $this->invoice_vat_enabled,
                'invoice_note' => $this->invoice_note,
                'template' => $this->invoice_template ?? 'default',
            ],
            'locale' => [
                'currency' => $this->locale_currency,
                'currency_symbol' => $this->locale_currency_symbol,
                'locale' => $this->locale_locale,
                'timezone' => $this->locale_timezone,
            ],
            'theme' => [
                'preset' => $this->theme_preset,
                'font_body' => $this->theme_font_body,
                'font_heading' => $this->theme_font_heading,
                'radius' => $this->theme_radius,
                'scale' => $this->theme_scale,
            ],
            'pos' => [
                'walkin_only' => (bool) $this->pos_walkin_only,
                'credit_sales_enabled' => (bool) ($this->pos_credit_sales_enabled ?? self::POS_DEFAULTS['credit_sales_enabled']),
                'amend_window_minutes' => (int) ($this->pos_amend_window_minutes ?? self::POS_DEFAULTS['amend_window_minutes']),
                'allow_amend' => (bool) $this->pos_allow_amend,
                'loyalty_enabled' => (bool) ($this->pos_loyalty_enabled ?? self::POS_DEFAULTS['loyalty_enabled']),
                'vouchers_enabled' => (bool) ($this->pos_vouchers_enabled ?? self::POS_DEFAULTS['vouchers_enabled']),
                'unlisted_items_enabled' => (bool) ($this->pos_unlisted_items_enabled ?? self::POS_DEFAULTS['unlisted_items_enabled']),
                'employee_commission_enabled' => (bool) ($this->pos_employee_commission_enabled ?? self::POS_DEFAULTS['employee_commission_enabled']),
                'employee_commission_given' => (bool) ($this->pos_employee_commission_given ?? self::POS_DEFAULTS['employee_commission_given']),
                'employee_commission_rate' => self::commissionRate($this->pos_employee_commission_rate),
                'show_discount_details' => (bool) ($this->pos_show_discount_details ?? false),
                'customer_display_enabled' => (bool) ($this->pos_customer_display_enabled ?? self::POS_DEFAULTS['customer_display_enabled']),
                'customer_display_numpad_enabled' => (bool) ($this->pos_customer_display_numpad_enabled ?? self::POS_DEFAULTS['customer_display_numpad_enabled']),
                'customer_display_media_url' => $this->customerDisplayMediaUrl(),
                'free_lot_selection' => (bool) ($this->pos_free_lot_selection ?? self::POS_DEFAULTS['free_lot_selection']),
                'default_layout' => self::posLayout($this->pos_default_layout),
                'checkout_keypad' => (bool) ($this->pos_checkout_keypad ?? self::POS_DEFAULTS['checkout_keypad']),
                'require_cash_received_confirmation' => (bool) ($this->pos_require_cash_received_confirmation ?? self::POS_DEFAULTS['require_cash_received_confirmation']),
                'approval_passwords_enabled' => (bool) ($this->pos_approval_passwords_enabled ?? self::POS_DEFAULTS['approval_passwords_enabled']),
                'allow_negative_stock' => (bool) ($this->pos_allow_negative_stock ?? self::POS_DEFAULTS['allow_negative_stock']),
                'discount_limits_enabled' => (bool) ($this->pos_discount_limits_enabled ?? self::POS_DEFAULTS['discount_limits_enabled']),
                'cashier_discount_share' => self::cashierShare($this->pos_cashier_discount_share),
                'default_product_attributes' => $this->pos_default_product_attributes ?? self::POS_DEFAULTS['default_product_attributes'],
                'line_amount_changes_quantity' => (bool) ($this->pos_line_amount_changes_quantity ?? self::POS_DEFAULTS['line_amount_changes_quantity']),
                'show_extended_close_report' => (bool) ($this->pos_show_extended_close_report ?? self::POS_DEFAULTS['show_extended_close_report']),
                'steady_cash_float' => (bool) ($this->pos_steady_cash_float ?? self::POS_DEFAULTS['steady_cash_float']),
            ],
            'sales_order' => $this->salesOrderSection(),
            'inventory' => $this->inventorySection(),
            'ai' => $this->aiSection(),
        ];
    }

    /**
     * Flatten the nested {branding, invoice, locale, theme, pos} payload back
     * into this model's column names, for mass assignment.
     *
     * @param  array<string, array<string, mixed>>  $nested
     * @return array<string, mixed>
     */
    public static function flatten(array $nested): array
    {
        $flat = [];
        foreach (['branding', 'invoice', 'locale', 'theme', 'pos', 'sales_order', 'inventory', 'ai'] as $section) {
            foreach ($nested[$section] ?? [] as $key => $value) {
                // Footer note and template are direct columns, not nested
                if ($section === 'inventory' && $key === 'cost_tracking_mode') {
                    $flat['cost_tracking_mode'] = $value;
                } elseif ($section === 'invoice' && ($key === 'invoice_note' || $key === 'template')) {
                    $flat[$key === 'template' ? 'invoice_template' : $key] = $value;
                } else {
                    $flat["{$section}_{$key}"] = $value;
                }
            }
        }

        if (array_key_exists('invoice_branches', $flat)) {
            $flat['invoice_branches'] = self::normalizeBranches($flat['invoice_branches']);
        }

        return $flat;
    }

    /**
     * The branch Repeater hands back rows keyed by generated UUIDs, and a
     * landlord who clicks "add" then changes their mind leaves an all-blank
     * row behind. Re-index to a list and drop rows with nothing in them, so
     * the print layer can trust every entry it iterates.
     *
     * @return list<array{label: string|null, address: string|null, phone: string|null}>
     */
    public static function normalizeBranches(mixed $branches): array
    {
        if (! is_array($branches)) {
            return [];
        }

        $rows = [];

        foreach ($branches as $branch) {
            if (! is_array($branch)) {
                continue;
            }

            $row = [
                'label' => self::trimmedOrNull($branch['label'] ?? null),
                'address' => self::trimmedOrNull($branch['address'] ?? null),
                'phone' => self::trimmedOrNull($branch['phone'] ?? null),
            ];

            if ($row['label'] === null && $row['address'] === null && $row['phone'] === null) {
                continue;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    private static function trimmedOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @return list<array{label: string|null, address: string|null, phone: string|null}>
     */
    public function branchList(): array
    {
        return self::normalizeBranches($this->invoice_branches);
    }

    /**
     * The POS section with defaults applied — safe to call on a tenant that has
     * no settings row yet. Used by {@see PosSettings}.
     *
     * @return array{walkin_only: bool, amend_window_minutes: int, allow_amend: bool, loyalty_enabled: bool, vouchers_enabled: bool, unlisted_items_enabled: bool, employee_commission_enabled: bool, customer_display_enabled: bool, customer_display_numpad_enabled: bool, customer_display_media_url: string|null, free_lot_selection: bool, default_layout: string, default_layout_set_at: int|null, checkout_keypad: bool, require_cash_received_confirmation: bool, default_product_attributes: list<array{key: string}>, allow_negative_stock: bool, line_amount_changes_quantity: bool}
     */
    public function posSection(): array
    {
        return [
            'walkin_only' => (bool) $this->pos_walkin_only,
            'credit_sales_enabled' => (bool) ($this->pos_credit_sales_enabled ?? self::POS_DEFAULTS['credit_sales_enabled']),
            'amend_window_minutes' => (int) ($this->pos_amend_window_minutes ?? self::POS_DEFAULTS['amend_window_minutes']),
            'allow_amend' => (bool) $this->pos_allow_amend,
            'loyalty_enabled' => (bool) ($this->pos_loyalty_enabled ?? self::POS_DEFAULTS['loyalty_enabled']),
            'vouchers_enabled' => (bool) ($this->pos_vouchers_enabled ?? self::POS_DEFAULTS['vouchers_enabled']),
            'unlisted_items_enabled' => (bool) ($this->pos_unlisted_items_enabled ?? self::POS_DEFAULTS['unlisted_items_enabled']),
            'employee_commission_enabled' => (bool) ($this->pos_employee_commission_enabled ?? self::POS_DEFAULTS['employee_commission_enabled']),
            'employee_commission_given' => (bool) ($this->pos_employee_commission_given ?? self::POS_DEFAULTS['employee_commission_given']),
            'employee_commission_rate' => self::commissionRate($this->pos_employee_commission_rate),
            'customer_display_enabled' => (bool) ($this->pos_customer_display_enabled ?? self::POS_DEFAULTS['customer_display_enabled']),
            'customer_display_numpad_enabled' => (bool) ($this->pos_customer_display_numpad_enabled ?? self::POS_DEFAULTS['customer_display_numpad_enabled']),
            'customer_display_media_url' => $this->customerDisplayMediaUrl(),
            'free_lot_selection' => (bool) ($this->pos_free_lot_selection ?? self::POS_DEFAULTS['free_lot_selection']),
            'default_layout' => self::posLayout($this->pos_default_layout),
            'default_layout_set_at' => $this->pos_default_layout_set_at?->getTimestamp(),
            'checkout_keypad' => (bool) ($this->pos_checkout_keypad ?? self::POS_DEFAULTS['checkout_keypad']),
            'require_cash_received_confirmation' => (bool) ($this->pos_require_cash_received_confirmation ?? self::POS_DEFAULTS['require_cash_received_confirmation']),
            'approval_passwords_enabled' => (bool) ($this->pos_approval_passwords_enabled ?? self::POS_DEFAULTS['approval_passwords_enabled']),
            'allow_negative_stock' => (bool) ($this->pos_allow_negative_stock ?? self::POS_DEFAULTS['allow_negative_stock']),
            'discount_limits_enabled' => (bool) ($this->pos_discount_limits_enabled ?? self::POS_DEFAULTS['discount_limits_enabled']),
            'cashier_discount_share' => self::cashierShare($this->pos_cashier_discount_share),
            'default_product_attributes' => $this->pos_default_product_attributes ?? self::POS_DEFAULTS['default_product_attributes'],
            'line_amount_changes_quantity' => (bool) ($this->pos_line_amount_changes_quantity ?? self::POS_DEFAULTS['line_amount_changes_quantity']),
            'steady_cash_float' => (bool) ($this->pos_steady_cash_float ?? self::POS_DEFAULTS['steady_cash_float']),
        ];
    }

    /** A stored commission rate as a percentage from 0 to 100 (to 4 places), anything else reading as none (never as the default, so junk pays nothing). */
    public static function commissionRate(mixed $rate): float
    {
        return is_numeric($rate) && is_finite((float) $rate)
            ? round(min(100.0, max(0.0, (float) $rate)), 4)
            : 0.0;
    }

    /** A stored cashier share as a percentage from 0 to 100, anything else reading as the default. */
    public static function cashierShare(mixed $share): float
    {
        return is_numeric($share) ? min(100.0, max(0.0, (float) $share)) : (float) self::POS_DEFAULTS['cashier_discount_share'];
    }

    /**
     * A stored layout as one the terminal knows, anything else (unset, or a
     * value from a layout since retired) reading as the default.
     */
    public static function posLayout(mixed $layout): string
    {
        return is_string($layout) && array_key_exists($layout, self::POS_LAYOUTS)
            ? $layout
            : self::POS_DEFAULTS['default_layout'];
    }

    /**
     * The sales order section with defaults applied — safe to call on a tenant
     * that has no settings row yet. Used by {@see AppSettings}.
     *
     * @return array{deadline_warning_days: int, auto_invoice: bool, whatsapp_target: string|null}
     */
    public function salesOrderSection(): array
    {
        $target = trim((string) ($this->sales_order_whatsapp_target ?? ''));

        return [
            'deadline_warning_days' => (int) ($this->sales_order_deadline_warning_days
                ?? self::SALES_ORDER_DEFAULTS['deadline_warning_days']),
            'auto_invoice' => (bool) ($this->sales_order_auto_invoice
                ?? self::SALES_ORDER_DEFAULTS['auto_invoice']),
            'whatsapp_target' => $target === '' ? null : $target,
        ];
    }

    /**
     * The product-tracking policy with defaults applied — safe to call on a
     * tenant that has no settings row yet. Used by
     * {@see ProductTrackingSettings}.
     *
     * @return array{tracking_mode: string, cost_tracking_mode: string, cost_price_mode: string, free_goods_allocation: string, allowed_modes: list<string>}
     */
    public function inventorySection(): array
    {
        $allowed = $this->inventory_allowed_modes;

        return [
            'tracking_mode' => $this->inventory_tracking_mode ?: self::INVENTORY_DEFAULTS['tracking_mode'],
            'cost_tracking_mode' => $this->cost_tracking_mode ?? 'optional',
            'cost_price_mode' => PriceSettings::costMode($this->inventory_cost_price_mode),
            'free_goods_allocation' => GrnDiscountCalculator::freeGoodsMethod($this->inventory_free_goods_allocation),
            // Never stored as "nothing": a tenant that has not narrowed the
            // choice offers every shape, which is also what the Master Control
            // checkboxes should show ticked.
            'allowed_modes' => is_array($allowed) && $allowed !== []
                ? array_values($allowed)
                : self::INVENTORY_DEFAULTS['allowed_modes'],
        ];
    }

    /**
     * Vellix AI's order recommendation engine settings with defaults applied
     * — safe to call on a tenant that has no settings row yet. Used by
     * {@see AiRecommendationSettings}.
     *
     * @return array{recommendations_enabled: bool, default_lead_time_days: int, safety_stock_days: int, order_cover_days: int, velocity_window_days: int, slow_moving_days: int}
     */
    public function aiSection(): array
    {
        return [
            'recommendations_enabled' => (bool) ($this->ai_recommendations_enabled ?? self::AI_DEFAULTS['recommendations_enabled']),
            'default_lead_time_days' => (int) ($this->ai_default_lead_time_days ?? self::AI_DEFAULTS['default_lead_time_days']),
            'safety_stock_days' => (int) ($this->ai_safety_stock_days ?? self::AI_DEFAULTS['safety_stock_days']),
            'order_cover_days' => (int) ($this->ai_order_cover_days ?? self::AI_DEFAULTS['order_cover_days']),
            'velocity_window_days' => (int) ($this->ai_velocity_window_days ?? self::AI_DEFAULTS['velocity_window_days']),
            'slow_moving_days' => (int) ($this->ai_slow_moving_days ?? self::AI_DEFAULTS['slow_moving_days']),
        ];
    }

    /**
     * The attract-loop clip for the customer display, or null when the tenant
     * has not set one — the display falls back to its built-in animated
     * welcome rather than showing a dead black rectangle.
     */
    public function customerDisplayMediaUrl(): ?string
    {
        $url = trim((string) ($this->pos_customer_display_media_url ?? ''));

        return $url === '' ? null : $url;
    }
}
