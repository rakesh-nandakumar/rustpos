<?php

namespace App\Filament\Central\Widgets;

use Filament\Widgets\Widget;

/**
 * Live date/time card for the Master Control dashboard. There is no single
 * tenant on this panel, so it shows the platform's own configured timezone
 * ({@see \App\Services\CurrentContext::timezone()} falls back to
 * config('app.timezone') outside tenant context).
 */
class ClockWidget extends Widget
{
    protected string $view = 'filament.widgets.clock-widget';

    protected static ?int $sort = -10;

    protected int|string|array $columnSpan = 'full';
}
