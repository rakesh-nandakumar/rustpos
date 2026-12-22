<?php

namespace App\Services;

use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use Illuminate\Support\Carbon;

/**
 * Typed read access to the landlord-controlled POS configuration, safe to call
 * for tenants that have no settings row yet (defaults from
 * {@see TenantSetting::POS_DEFAULTS} are applied). This is the one place
 * controllers read `walkin_only` / `amend_window_minutes` / `allow_amend` /
 * `loyalty_enabled` / `vouchers_enabled` from, so the master switches have a
 * single, consistent implementation.
 */
class PosSettings
{
    /**
     * @return array{walkin_only: bool, amend_window_minutes: int, allow_amend: bool, loyalty_enabled: bool, vouchers_enabled: bool, unlisted_items_enabled: bool, employee_commission_enabled: bool, show_discount_details: bool, customer_display_enabled: bool, customer_display_numpad_enabled: bool, customer_display_media_url: string|null, free_lot_selection: bool, default_layout: string, default_layout_set_at: int|null, checkout_keypad: bool, require_cash_received_confirmation: bool, default_product_attributes: list<array{key: string}>, allow_negative_stock: bool, line_amount_changes_quantity: bool}
     */
    public function forCurrentTenant(): array
    {
        $tenant = app(CurrentContext::class)->tenant();
        if (! $tenant) {
            return TenantSetting::POS_DEFAULTS;
        }

        return $this->forTenant($tenant);
    }

    /**
     * @return array{walkin_only: bool, amend_window_minutes: int, allow_amend: bool, loyalty_enabled: bool, vouchers_enabled: bool, unlisted_items_enabled: bool, employee_commission_enabled: bool, customer_display_enabled: bool, customer_display_numpad_enabled: bool, customer_display_media_url: string|null, free_lot_selection: bool, default_layout: string, default_layout_set_at: int|null, checkout_keypad: bool, require_cash_received_confirmation: bool, default_product_attributes: list<array{key: string}>, allow_negative_stock: bool, line_amount_changes_quantity: bool}
     */
    public function forTenant(Tenant $tenant): array
    {
        $settings = $tenant->settingsRow;

        if (! $settings) {
            return TenantSetting::POS_DEFAULTS;
        }

        return $settings->posSection();
    }

    /**
     * The walk-in-only master switch. When on, the tenant never registers
     * customers: no customer selection anywhere, and credit notes are disabled
     * system-wide (a credit note is meaningless without a customer to hold it).
     */
    public function walkinOnly(): bool
    {
        return (bool) ($this->forCurrentTenant()['walkin_only'] ?? false);
    }

    /**
     * Whether the tenant runs any form of registered-customer flow at all —
     * the inverse of {@see walkinOnly()}.
     */
    public function hasCustomers(): bool
    {
        return ! $this->walkinOnly();
    }

    /**
     * Whether the till may complete a sale that leaves something owing
     * (Master Control → POS → "Credit sales"). Off by default, and off is the
     * safe reading: every till sale must then be paid in full.
     *
     * On, a sale may leave a balance only on a registered customer's account —
     * never a walk-in's — and only within that customer's own rules: "Allow
     * credit purchases" on (the default for every customer) and, when they
     * have one, their credit limit (0 = no limit). A walk-in-only business has
     * no accounts, so it never sells on credit whatever this says.
     *
     * The terminal reads it to tell the cashier before they press Complete;
     * CustomerCreditLimitService enforces it on every till sale.
     */
    public function creditSalesEnabled(): bool
    {
        return $this->hasCustomers()
            && (bool) ($this->forCurrentTenant()['credit_sales_enabled'] ?? TenantSetting::POS_DEFAULTS['credit_sales_enabled']);
    }

    /**
     * How many minutes after a sale completes a cashier may recall and amend
     * it from POS without a manager.
     */
    public function amendWindowMinutes(): int
    {
        return (int) ($this->forCurrentTenant()['amend_window_minutes'] ?? TenantSetting::POS_DEFAULTS['amend_window_minutes']);
    }

    /**
     * Whether post-print sale amendment is enabled at all.
     */
    public function allowAmend(): bool
    {
        return (bool) ($this->forCurrentTenant()['allow_amend'] ?? TenantSetting::POS_DEFAULTS['allow_amend']);
    }

    /**
     * Whether the loyalty module is switched on system-wide (Master Control →
     * POS). When off, no loyalty UI renders anywhere and the service layer
     * refuses earn/redeem (see LoyaltyService).
     */
    public function loyaltyEnabled(): bool
    {
        return (bool) ($this->forCurrentTenant()['loyalty_enabled'] ?? TenantSetting::POS_DEFAULTS['loyalty_enabled']);
    }

    /**
     * Whether vouchers/promotions are switched on system-wide (Master Control
     * → POS). When off, the voucher code UI never renders and
     * VoucherService::validate() refuses every code.
     */
    public function vouchersEnabled(): bool
    {
        return (bool) ($this->forCurrentTenant()['vouchers_enabled'] ?? TenantSetting::POS_DEFAULTS['vouchers_enabled']);
    }

    /** Whether POS sales can award employee sale points. Off by default. */
    public function employeeCommissionEnabled(): bool
    {
        return (bool) ($this->forCurrentTenant()['employee_commission_enabled'] ?? TenantSetting::POS_DEFAULTS['employee_commission_enabled']);
    }

    /** Whether the workspace gives commission (HRIS → Commission settings). */
    public function employeeCommissionGiven(): bool
    {
        return (bool) ($this->forCurrentTenant()['employee_commission_given'] ?? TenantSetting::POS_DEFAULTS['employee_commission_given']);
    }

    /**
     * The percent of each sale its employees share as commission (0.05 is
     * 0.05%). 0 while employee commission is off in Master Control or the
     * workspace gives none, so a sale never earns any.
     */
    public function employeeCommissionRate(): float
    {
        if (! $this->employeeCommissionEnabled() || ! $this->employeeCommissionGiven()) {
            return 0.0;
        }

        return TenantSetting::commissionRate($this->forCurrentTenant()['employee_commission_rate'] ?? null);
    }

    /** Whether invoices show a highlighted discount details section. Off by default. */
    public function showDiscountDetails(): bool
    {
        $tenant = app(CurrentContext::class)->tenant();
        if (! $tenant) {
            return false;
        }

        $settings = TenantSetting::where('tenant_id', $tenant->id)->first();
        if (! $settings) {
            return false;
        }

        return (bool) $settings->pos_show_discount_details;
    }

    /**
     * Whether the terminals may sell an "unlisted item" — a free-form line for
     * goods that are physically on the counter but not yet in the system
     * (received but not yet GRN'd). Off by default, and off is the safe
     * reading: while the switch is off no "Add unlisted item" control renders
     * anywhere, and Pos::completeCheckout() / Pos::holdSale() /
     * CreateSalesOrder::createOrder() refuse an unlisted line in the payload —
     * the same "hidden control, enforced server-side" rule as vouchers and
     * loyalty above.
     *
     * These lines never touch stock: they carry no product, so nothing reaches
     * BranchStock, StockMovement, a lot or a bin card. They are a sales record
     * and a reconciliation to-do, not inventory.
     */
    public function unlistedItemsEnabled(): bool
    {
        return (bool) ($this->forCurrentTenant()['unlisted_items_enabled'] ?? TenantSetting::POS_DEFAULTS['unlisted_items_enabled']);
    }

    /**
     * Whether this tenant runs dual-screen tills — a second, customer-facing
     * monitor mirroring the sale (Master Control → POS → Customer display).
     * Off is the safe reading: the POS renders no launcher for it and the
     * display route itself refuses to render.
     */
    public function customerDisplayEnabled(): bool
    {
        return (bool) ($this->forCurrentTenant()['customer_display_enabled'] ?? TenantSetting::POS_DEFAULTS['customer_display_enabled']);
    }

    /**
     * Whether the customer display carries the loyalty keypad, on which a
     * shopper types their registered phone number to be greeted by name and
     * see their points. Requires the display itself and the loyalty module —
     * a keypad that looks nobody up is worse than no keypad — so this is the
     * one flag the terminal and the display both read before drawing it.
     */
    public function customerDisplayNumpadEnabled(): bool
    {
        return $this->customerDisplayEnabled()
            && $this->loyaltyEnabled()
            && $this->hasCustomers()
            && (bool) ($this->forCurrentTenant()['customer_display_numpad_enabled'] ?? TenantSetting::POS_DEFAULTS['customer_display_numpad_enabled']);
    }

    /**
     * The idle attract-loop clip shown on the customer display between sales,
     * or null to use the built-in animated welcome.
     */
    public function customerDisplayMediaUrl(): ?string
    {
        $url = trim((string) ($this->forCurrentTenant()['customer_display_media_url'] ?? ''));

        return $url === '' ? null : $url;
    }

    /**
     * Whether a cashier may sell a batch-tracked product from ANY lot that still
     * has stock (Master Control -> POS -> "Cashiers may pick any lot"), rather
     * than only the next lot to sell. On by default.
     *
     * On, the lot picker never greys a lot out for not being the FEFO/FIFO
     * front, and checkout does not refuse a line for the same reason - so one
     * sale can take part of its quantity from an older lot and the rest from a
     * newer one, each at its own price. Off, the old rule stands: only the next
     * lot to sell can be picked, unless the cashier holds the
     * `inventory_batches.override` permission (InvoiceService enforces it).
     *
     * Stock rules are not part of this: a lot with nothing left, an inactive
     * one, or one with no price is never sellable either way.
     */
    public function freeLotSelection(): bool
    {
        return (bool) ($this->forCurrentTenant()['free_lot_selection'] ?? TenantSetting::POS_DEFAULTS['free_lot_selection']);
    }

    /**
     * The layout every till of this tenant opens in (Master Control → POS →
     * "Default terminal layout"): 'touch' or 'keyboard'. A cashier may still
     * switch on their own till; that choice lasts until this default is
     * changed (see the POS terminal's kbStartingMode()).
     */
    public function defaultLayout(): string
    {
        return TenantSetting::posLayout($this->forCurrentTenant()['default_layout'] ?? null);
    }

    /**
     * When the default layout last changed (a Unix timestamp), or null while
     * it never has. Tills compare their own layout choice against it.
     */
    public function defaultLayoutChangedAt(): ?int
    {
        $at = $this->forCurrentTenant()['default_layout_set_at'] ?? null;

        return $at === null ? null : (int) $at;
    }

    /**
     * Whether the touchscreen layout's checkout carries its amount keypad
     * (Master Control → POS → "Checkout keypad"). On by default. On, the
     * checkout sheet opens wide and taking the money has a column of its own:
     * the keypad, Exact, and the notes a customer is likely to hand over, one
     * tap each. Off, the sheet is the one narrow column it used to be —
     * payment between loyalty and the order notes, the amount typed, and Exact
     * filling in what is owed. Keyboard billing has its own payment panel and
     * ignores this.
     */
    public function checkoutKeypad(): bool
    {
        return (bool) ($this->forCurrentTenant()['checkout_keypad'] ?? TenantSetting::POS_DEFAULTS['checkout_keypad']);
    }

    /**
     * Whether keyboard billing requires the cashier to type the cash received
     * over the balance placeholder, rather than assuming exact cash.
     */
    public function requireCashReceivedConfirmation(): bool
    {
        return (bool) ($this->forCurrentTenant()['require_cash_received_confirmation']
            ?? TenantSetting::POS_DEFAULTS['require_cash_received_confirmation']);
    }

    /**
     * Whether this business uses approval passwords (Master Control → POS →
     * "Approval passwords"). Off by default: nothing asks for one — returns,
     * quick products, cash-outs and stock withdrawals at the till, and the
     * GRN's prices, work as they always did — no password approves a discount,
     * and Administration → Approval Passwords is hidden. See ApprovalPasswords.
     */
    public function approvalPasswordsEnabled(): bool
    {
        return (bool) ($this->forCurrentTenant()['approval_passwords_enabled'] ?? TenantSetting::POS_DEFAULTS['approval_passwords_enabled']);
    }

    /**
     * Whether POS and sales-order invoices may post sales beyond the recorded
     * stock, leaving the resulting deficit visible in inventory.
     */
    public function allowNegativeStock(): bool
    {
        return (bool) ($this->forCurrentTenant()['allow_negative_stock'] ?? TenantSetting::POS_DEFAULTS['allow_negative_stock']);
    }

    /**
     * Whether editing a POS line amount recalculates quantity (the default),
     * or keeps quantity fixed and changes unit price instead.
     */
    public function lineAmountChangesQuantity(): bool
    {
        return (bool) ($this->forCurrentTenant()['line_amount_changes_quantity']
            ?? TenantSetting::POS_DEFAULTS['line_amount_changes_quantity']);
    }

    /**
     * Whether the business keeps the same cash float in its tills (Master
     * Control → POS → "Steady cash float"). Off by default: a shift opens on
     * the amount the till was last closed with. On, the Open Till dialog
     * suggests the amount the till was last *opened* with instead, and never
     * shows the closing balance. The suggestion can be edited, with a reason.
     * Closing only asks for confirmation: no count, no figures, no close
     * report (Pos::closeSession()). The till records its expected balance.
     *
     * PosSessionService::suggestedOpeningBalance() works the amount out and
     * PosSessionService::open() asks for the reason.
     */
    public function steadyCashFloat(): bool
    {
        return (bool) ($this->forCurrentTenant()['steady_cash_float'] ?? TenantSetting::POS_DEFAULTS['steady_cash_float']);
    }

    /**
     * The tenant's display name for branded surfaces (POS terminal, panel
     * chrome): the invoice "Business name" set on Master Control, falling back
     * to the branding "App name", then the platform default. The business name
     * is the tenant-facing identity, so it overrides the system default
     * whenever the landlord has filled it in.
     */
    public function businessName(): string
    {
        $tenant = app(CurrentContext::class)->tenant();

        $businessName = trim((string) ($tenant?->setting('invoice.business_name') ?? ''));
        if ($businessName !== '') {
            return $businessName;
        }

        $appName = trim((string) ($tenant?->setting('branding.app_name') ?? ''));
        if ($appName !== '') {
            return $appName;
        }

        return (string) config('app.name');
    }

    /**
     * Whether the last-completed sale on the given till session can still be
     * amended: the feature is enabled, and the invoice is inside the window.
     */
    public function canAmendInvoice(?Carbon $completedAt): bool
    {
        if (! $this->allowAmend()) {
            return false;
        }

        if ($completedAt === null) {
            return false;
        }

        return $completedAt->gte(now()->subMinutes($this->amendWindowMinutes()));
    }
}
