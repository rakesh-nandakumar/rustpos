<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuthEventsServiceProvider;
use App\Providers\Filament\CentralPanelProvider;
use App\Providers\Filament\TenantPanelProvider;
use App\Providers\TenancyServiceProvider;

return [
    AppServiceProvider::class,
    AuthEventsServiceProvider::class,
    TenancyServiceProvider::class,
    // Central MUST be registered before Tenant so it takes route-matching
    // priority on its own domain (see docs/migration-plan.md §1).
    CentralPanelProvider::class,
    TenantPanelProvider::class,
];
