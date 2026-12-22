<?php

namespace App\Services;

use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Models\Reference\Currency;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The one way a settings screen writes to a tenant's `tenant_settings` row.
 * Master Control (the tenant record's Settings and Entitlements tabs) and the
 * tenant's own Business Settings page both save through it, so a value is
 * cleaned the same way whichever screen it was changed on.
 *
 * A write touches only the keys it is given. Anything else in the section,
 * whether changed on another screen or not shown on this one, is left as it is.
 * The given keys are still cleaned against the whole section as stored: a
 * "Custom" tracking mode with no tracking types left is refused even when only
 * the mode was sent.
 */
class TenantSettingsWriter
{
    /**
     * @param  array<string, mixed>  $values  keys within the section, e.g. ['loyalty_enabled' => false]
     */
    public function write(Tenant $tenant, string $section, array $values): void
    {
        if ($values === []) {
            return;
        }

        // Read fresh: a loaded relation may predate a save made a moment ago.
        $stored = $tenant->settingsRow()->first()?->toNestedArray()[$section] ?? [];
        $merged = array_replace($stored, $values);

        $merged = match ($section) {
            'pos' => self::cleanPos($merged),
            'inventory' => self::cleanInventory($merged),
            'locale' => [...$merged, 'currency_symbol' => self::currencySymbolFor($merged['currency'] ?? null)],
            default => $merged,
        };

        $keys = array_keys($values);
        if ($section === 'locale' && in_array('currency', $keys, true)) {
            $keys[] = 'currency_symbol';
        }

        $changed = array_intersect_key($merged, array_flip($keys));

        $tenant->settingsRow()->updateOrCreate([], TenantSetting::flatten([$section => $changed]));
        $tenant->unsetRelation('settingsRow');
        $tenant->flushEntitlementCache();
    }

    /**
     * The Inventory section as it is stored: a known mode and, for "Custom",
     * a non-empty list of known tracking shapes. A tenant offering no tracking
     * shape at all could not create a single product.
     *
     * @param  array<string, mixed>  $data
     * @return array{tracking_mode: string, cost_tracking_mode: string, cost_price_mode: string, free_goods_allocation: string, allowed_modes: list<string>}
     */
    public static function cleanInventory(array $data): array
    {
        $mode = (string) ($data['tracking_mode'] ?? '');

        if (! array_key_exists($mode, ProductTrackingSettings::OPTIONS)) {
            $mode = TenantSetting::INVENTORY_DEFAULTS['tracking_mode'];
        }

        $allowed = array_values(array_intersect(ProductTrackingSettings::PROFILES, (array) ($data['allowed_modes'] ?? [])));

        if ($mode === ProductTrackingSettings::MODE_FLEXIBLE && $allowed === []) {
            throw ValidationException::withMessages([
                'data.settings.inventory.allowed_modes' => 'Tick at least one tracking type to offer.',
            ]);
        }

        return [
            'tracking_mode' => $mode,
            'cost_tracking_mode' => in_array($data['cost_tracking_mode'] ?? '', ['disabled', 'optional', 'required'], true) ? $data['cost_tracking_mode'] : 'optional',
            'cost_price_mode' => PriceSettings::costMode($data['cost_price_mode'] ?? null),
            'free_goods_allocation' => GrnDiscountCalculator::freeGoodsMethod($data['free_goods_allocation'] ?? null),
            'allowed_modes' => $allowed === [] ? TenantSetting::INVENTORY_DEFAULTS['allowed_modes'] : $allowed,
        ];
    }

    /**
     * The POS section as it is stored: the default layout always one the
     * terminal knows, the cashier share and commission rate always a
     * percentage, and every default product attribute named.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function cleanPos(array $data): array
    {
        $data['default_layout'] = TenantSetting::posLayout($data['default_layout'] ?? null);
        $data['cashier_discount_share'] = TenantSetting::cashierShare($data['cashier_discount_share'] ?? null);

        // A rate that was not sent is left as it is, never reset to 0.
        if (array_key_exists('employee_commission_rate', $data)) {
            $data['employee_commission_rate'] = TenantSetting::commissionRate($data['employee_commission_rate']);
        }

        if (array_key_exists('default_product_attributes', $data)) {
            $attributes = $data['default_product_attributes'] ?? [];

            Validator::make(['data' => ['settings' => ['pos' => ['default_product_attributes' => $attributes]]]], [
                'data.settings.pos.default_product_attributes' => ['nullable', 'array'],
                'data.settings.pos.default_product_attributes.*.key' => ['required', 'string', 'max:100'],
            ])->validate();

            $data['default_product_attributes'] = array_values(array_map(
                fn (array $attribute): array => ['key' => trim($attribute['key'])],
                (array) $attributes,
            ));
        }

        return $data;
    }

    /**
     * The symbol is derived from the picked currency, never typed, so the
     * `locale.currency_symbol` every print reads can never drift from the
     * currency itself.
     */
    public static function currencySymbolFor(mixed $code): ?string
    {
        if (! is_string($code) || trim($code) === '') {
            return null;
        }

        return Currency::findByCode($code)?->symbol;
    }
}
