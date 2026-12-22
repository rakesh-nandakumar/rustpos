<?php

namespace App\Filament\Widgets;

use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;

/**
 * Wrapper widget for the Expiring Stock Livewire component.
 * Displays batches expiring within the 30-day window.
 */
class ExpiringStockWidget extends Widget
{
    protected static ?int $sort = 100;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.expiring-stock-widget';

    public static function canView(): bool
    {
        return Auth::user()?->hasPermissionTo('dashboard.access') ?? false;
    }
}
