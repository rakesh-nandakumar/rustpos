<?php

namespace App\Support;

use App\Models\Central\TenantSetting;
use App\Support\Ai\AiBrand;

/**
 * The on/off features Master Control sets per tenant, on the tenant's
 * Entitlements tab beside the module ceiling.
 *
 * Each feature is still stored in the `tenant_settings` column it always used
 * (e.g. `pos_loyalty_enabled`), and still read through PosSettings /
 * AiRecommendationSettings. Only the screen that switches it moved, so a
 * tenant's features are exactly what they were before.
 *
 * They are deliberately not entitlement rows: a tenant with no rows in
 * `tenant_permissions` has no ceiling and reaches everything, so a feature
 * switched off today would come back on for it.
 */
final class TenantFeatures
{
    /**
     * key => section, setting (within the section), label, hint, and the
     * features it needs (shown indented under the first of them).
     *
     * @return array<string, array{section: string, setting: string, label: string, hint: string, needs?: list<string>}>
     */
    public static function all(): array
    {
        return [
            'loyalty' => [
                'section' => 'pos', 'setting' => 'loyalty_enabled',
                'label' => 'Loyalty programs',
                'hint' => 'Points earning, redemption and balances. Off hides loyalty at the till and stops the loyalty engine.',
            ],
            'vouchers' => [
                'section' => 'pos', 'setting' => 'vouchers_enabled',
                'label' => 'Vouchers & promotions',
                'hint' => 'Voucher codes and promotional discounts. Off removes the voucher field at checkout and rejects every code.',
            ],
            'employee_commission' => [
                'section' => 'pos', 'setting' => 'employee_commission_enabled',
                'label' => 'Employee commission',
                'hint' => 'Employees picked at checkout share sale points and commission. The business sets the rate in HRIS → Employee Master.',
            ],
            'customer_display' => [
                'section' => 'pos', 'setting' => 'customer_display_enabled',
                'label' => 'Customer display',
                'hint' => 'A second screen facing the shopper, opened from the POS toolbar.',
            ],
            'customer_display_numpad' => [
                'section' => 'pos', 'setting' => 'customer_display_numpad_enabled',
                'label' => 'Customer number pad',
                'hint' => 'The shopper types their loyalty phone number on the display. Needs Customer display and Loyalty programs.',
                'needs' => ['customer_display', 'loyalty'],
            ],
            'walkin_only' => [
                'section' => 'pos', 'setting' => 'walkin_only',
                'label' => 'Walk-in only',
                'hint' => 'No customer accounts anywhere, so no credit notes or credit sales.',
            ],
            'credit_sales' => [
                'section' => 'pos', 'setting' => 'credit_sales_enabled',
                'label' => 'Credit sales',
                'hint' => 'A sale to a registered customer may leave a balance on their account, within their credit limit. No effect while Walk-in only is on.',
            ],
            'unlisted_items' => [
                'section' => 'pos', 'setting' => 'unlisted_items_enabled',
                'label' => 'Unlisted items',
                'hint' => 'Sell a typed-in line for goods not in the system yet. It moves no stock and must be reconciled later.',
            ],
            'negative_stock' => [
                'section' => 'pos', 'setting' => 'allow_negative_stock',
                'label' => 'Allow negative stock',
                'hint' => 'Sales and sales-order invoices go ahead when stock is short; the shortfall is recorded as negative stock.',
            ],
            'approval_passwords' => [
                'section' => 'pos', 'setting' => 'approval_passwords_enabled',
                'label' => 'Approval passwords',
                'hint' => 'Managers approve restricted till and GRN steps with their own password. Create an Administrator password before switching this on.',
            ],
            'extended_close_report' => [
                'section' => 'pos', 'setting' => 'show_extended_close_report',
                'label' => 'Extended close report',
                'hint' => 'Adds more detail to the till close report.',
            ],
            'steady_cash_float' => [
                'section' => 'pos', 'setting' => 'steady_cash_float',
                'label' => 'Steady cash float',
                'hint' => 'Tills open on the amount they were last opened with. Closing only asks to confirm: no cash count, no figures and no till summary.',
            ],
            'ai_recommendations' => [
                'section' => 'ai', 'setting' => 'recommendations_enabled',
                'label' => AiBrand::NAME.' recommendations',
                'hint' => 'AI order suggestions on purchase orders, the AI Recommendations hub and the dashboard widget.',
            ],
        ];
    }

    /**
     * The feature values as stored, defaults applied.
     *
     * @return array<string, bool>
     */
    public static function valuesFor(?TenantSetting $settings): array
    {
        $nested = $settings?->toNestedArray() ?? [];
        $defaults = ['pos' => TenantSetting::POS_DEFAULTS, 'ai' => TenantSetting::AI_DEFAULTS];

        $values = [];
        foreach (self::all() as $key => $feature) {
            $values[$key] = (bool) ($nested[$feature['section']][$feature['setting']]
                ?? $defaults[$feature['section']][$feature['setting']]
                ?? false);
        }

        return $values;
    }

    /**
     * Feature values regrouped into settings sections, ready for
     * {@see \App\Services\TenantSettingsWriter::write()}.
     *
     * @param  array<string, mixed>  $values  feature key => on/off
     * @return array<string, array<string, bool>>
     */
    public static function toSections(array $values): array
    {
        $sections = [];
        foreach (self::all() as $key => $feature) {
            if (array_key_exists($key, $values)) {
                $sections[$feature['section']][$feature['setting']] = (bool) $values[$key];
            }
        }

        return $sections;
    }
}
