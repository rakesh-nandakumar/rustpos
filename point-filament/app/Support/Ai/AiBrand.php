<?php

namespace App\Support\Ai;

/**
 * Every user-facing string for the order recommendation feature is pulled
 * from here — one place to rename the brand, adjust the tagline, or retune
 * how hard the product leans on "AI" in its own copy.
 *
 * The engine behind these strings (App\Services\Ai\OrderRecommendationEngine)
 * is a deterministic, explainable rules engine — sales velocity, trends,
 * stock cover, lead time and reorder levels, no model, no training data. It
 * is still branded as Vellix AI throughout the product: the "AI" in the name
 * describes what it does for the buyer (recommends, explains, keeps
 * learning as sales history grows), not a specific algorithm, and the
 * forecasting step sits behind an interface (App\Services\Ai\
 * DemandForecaster) specifically so a real ML model can replace the
 * rule-based one later without moving anything in the UI.
 */
final class AiBrand
{
    public const NAME = 'Vellix AI';

    public const TAGLINE = 'Analyses your sales history, stock levels, demand trends and purchasing patterns to recommend what to order and how much.';

    public const POWERED_BY = 'Powered by Vellix AI';

    public const FEATURE_NAME = 'AI Recommendations';

    public const BUTTON_LABEL = 'AI Recommendations';

    public const MODAL_HEADING = 'Vellix AI · Order Recommendations';

    public const SUBMIT_LABEL = 'Fill order with AI picks';

    public const HUB_TITLE = 'AI Recommendations';

    public const WIDGET_HEADING = '✨ AI Replenishment Insights';

    public const SETTINGS_TAB = 'Vellix AI';

    private function __construct() {}
}
