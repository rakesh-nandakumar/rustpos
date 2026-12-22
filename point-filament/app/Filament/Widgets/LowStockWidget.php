<?php

namespace App\Filament\Widgets;

use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;

/**
 * Wrapper widget for the Low Stock Livewire component.
 * Displays products at or below their reorder level for the selected branch.
 */
class LowStockWidget extends Widget
{
    protected static ?int $sort = 99;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.low-stock-widget';

    public static function canView(): bool
    {
        return Auth::user()?->hasPermissionTo('dashboard.access') ?? false;
    }
}
