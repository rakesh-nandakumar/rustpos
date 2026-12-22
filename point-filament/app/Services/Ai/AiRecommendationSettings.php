<?php

namespace App\Services\Ai;

use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Services\CurrentContext;

/**
 * Typed read access to the Master Control "Vellix AI" tab — the tenant-wide
 * parameters OrderRecommendationEngine runs with. Mirrors
 * {@see \App\Services\ProductTrackingSettings}: a tenant with no settings row
 * yet, or one that has never touched this section, gets
 * TenantSetting::AI_DEFAULTS and nothing behaves differently.
 */
class AiRecommendationSettings
{
    public function forCurrentTenant(): array
    {
        $tenant = app(CurrentContext::class)->tenant();

        return $tenant ? $this->forTenant($tenant) : TenantSetting::AI_DEFAULTS;
    }

    public function forTenant(Tenant $tenant): array
    {
        $settings = $tenant->settingsRow;

        return $settings ? $settings->aiSection() : TenantSetting::AI_DEFAULTS;
    }

    public function enabled(): bool
    {
        return (bool) $this->forCurrentTenant()['recommendations_enabled'];
    }

    public function defaultLeadTimeDays(): int
    {
        return (int) $this->forCurrentTenant()['default_lead_time_days'];
    }

    public function safetyStockDays(): int
    {
        return (int) $this->forCurrentTenant()['safety_stock_days'];
    }

    public function orderCoverDays(): int
    {
        return (int) $this->forCurrentTenant()['order_cover_days'];
    }

    public function velocityWindowDays(): int
    {
        return (int) $this->forCurrentTenant()['velocity_window_days'];
    }

    public function slowMovingDays(): int
    {
        return (int) $this->forCurrentTenant()['slow_moving_days'];
    }
}
