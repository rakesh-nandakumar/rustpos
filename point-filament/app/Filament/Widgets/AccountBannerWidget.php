<?php

namespace App\Filament\Widgets;

use Filament\Widgets\Widget;

/**
 * Replaces Filament's stock AccountWidget: same info and sign-out, restyled.
 */
class AccountBannerWidget extends Widget
{
    protected string $view = 'filament.widgets.account-banner';

    protected static ?int $sort = -200;

    protected int|string|array $columnSpan = 'full';
}
