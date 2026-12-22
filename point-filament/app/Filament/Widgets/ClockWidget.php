<?php

namespace App\Filament\Widgets;

use Filament\Widgets\Widget;

/**
 * Live date/time card for the tenant dashboard, in the tenant's own
 * configured timezone ({@see \App\Services\CurrentContext::timezone()}).
 */
class ClockWidget extends Widget
{
    protected string $view = 'filament.widgets.clock-widget';

    protected static ?int $sort = -150;

    protected int|string|array $columnSpan = 'full';
}
