<?php

use App\Services\CurrentContext;

if (! function_exists('is_ta_enabled')) {
    function is_ta_enabled(): bool
    {
        return app(CurrentContext::class)->isTaEnabled();
    }
}

if (! function_exists('is_ta_user')) {
    function is_ta_user(): bool
    {
        return app(CurrentContext::class)->isTaUser();
    }
}

if (! function_exists('ta_percentage')) {
    function ta_percentage(): ?float
    {
        return app(CurrentContext::class)->taPercentage();
    }
}

if (! function_exists('ta_settings')) {
    function ta_settings(): ?array
    {
        return app(CurrentContext::class)->taSettings();
    }
}


