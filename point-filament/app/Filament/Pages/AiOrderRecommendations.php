<?php

namespace App\Filament\Pages;

use App\Filament\Resources\PurchaseOrderResource\Pages\CreatePurchaseOrder;
use App\Filament\Support\Perm;
use App\Services\Ai\AiRecommendationSettings;
use App\Services\Ai\OrderRecommendationEngine;
use App\Services\Ai\RecommendationExplainer;
use App\Services\CurrentContext;
use App\Support\Ai\AiBrand;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

/**
 * Vellix AI's daily reorder hub (docs/vellix-ai-order-recommendations.md) —
 * the "AI Recommendations" item under Purchasing. Runs
 * OrderRecommendationEngine once for the selected branch across every active
 * product, groups the results by each product's most recent supplier, and
 * hands off to a pre-filled purchase order
 * (CreatePurchaseOrder's ?ai=1 deep link — see
 * PurchaseOrderResource::aiRecommendationRows(), the exact same builder the
 * create-form modal uses) with one click per supplier group.
 */
class AiOrderRecommendations extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|\UnitEnum|null $navigationGroup = 'Purchasing';

    protected static ?string $navigationLabel = 'AI Recommendations';

    // Above "Purchase Orders" (sort 0) — the hub is where a buyer's day
    // starts, the order itself is where it ends.
    protected static ?int $navigationSort = -1;

    protected static ?string $title = 'AI Recommendations';

    protected string $view = 'filament.pages.ai-order-recommendations';

    #[Url]
    public ?int $branchId = null;

    #[Url]
    public string $mode = OrderRecommendationEngine::MODE_AI;

    #[Url(as: 'slow_moving')]
    public bool $showSlowMoving = false;

    /** One-shot: set by refreshAnalysis(), consumed by result(), never persisted. */
    public bool $forceFresh = false;

    private ?array $result = null;

    public static function canAccess(): bool
    {
        return (Auth::user()?->hasPermissionTo('isms_ai_recommendations.access') ?? false)
            && app(AiRecommendationSettings::class)->enabled();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $context = app(CurrentContext::class);

        if ($this->branchId === null || ! $context->canAccessBranch($this->branchId)) {
            $this->branchId = $context->branchId() ?? $context->soleBranchId() ?? $context->branches()->first()?->id;
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')
                ->label('Refresh AI analysis')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->action(function (): void {
                    $this->result = null;
                    $this->forceFresh = true;
                }),
        ];
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    public function branchOptions(): array
    {
        return app(CurrentContext::class)->branches()
            ->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])
            ->values()
            ->all();
    }

    public function updatedBranchId(): void
    {
        $this->result = null;
    }

    public function updatedMode(): void
    {
        $this->result = null;
    }

    private function result(): array
    {
        if ($this->result !== null) {
            return $this->result;
        }

        if (! $this->branchId) {
            return $this->result = ['meta' => ['products_analysed' => 0], 'recommendations' => []];
        }

        $result = app(OrderRecommendationEngine::class)->recommend([
            'branch_id' => $this->branchId,
            'mode' => $this->mode,
            'include_zero' => true,
            'fresh' => $this->forceFresh,
        ]);

        $this->forceFresh = false;

        return $this->result = $result;
    }

    public function meta(): array
    {
        return $this->result()['meta'];
    }

    public function branchName(): string
    {
        return collect($this->branchOptions())->firstWhere('id', $this->branchId)['name'] ?? 'this branch';
    }

    /**
     * Headline counts for the hero strip — computed over every analysed
     * product, not just the ones actionable groups show.
     *
     * @return array{below_reorder_level: int, runs_out_before_delivery: int, trending_up: int, slow_moving: int}
     */
    public function stats(): array
    {
        $rows = collect($this->result()['recommendations']);

        return [
            'below_reorder_level' => $rows->where('signal', RecommendationExplainer::SIGNAL_BELOW_REORDER_LEVEL)->count(),
            'runs_out_before_delivery' => $rows->where('signal', RecommendationExplainer::SIGNAL_RUNS_OUT_BEFORE_DELIVERY)->count(),
            'trending_up' => $rows->where('signal', RecommendationExplainer::SIGNAL_TRENDING_UP)->count(),
            'slow_moving' => $rows->where('signal', RecommendationExplainer::SIGNAL_SLOW_MOVING)->count(),
        ];
    }

    /**
     * Actionable recommendations (a real order need — never the zero/steady/
     * no-history tail), grouped by each product's suggested supplier, most
     * urgent group first. Each group carries a "Create purchase order" link
     * straight to a pre-filled PO, when the group has a real supplier.
     *
     * @return array<int, array{supplier_id: ?int, supplier_name: string, rows: array<int, array<string, mixed>>, create_url: ?string, urgency: int}>
     */
    public function groups(): array
    {
        $canCreatePo = Perm::can('isms_purchase_orders', 'create');

        $actionable = collect($this->result()['recommendations'])
            ->filter(fn (array $r): bool => $r['recommended_quantity'] > 0
                || in_array($r['signal'], [
                    RecommendationExplainer::SIGNAL_BELOW_REORDER_LEVEL,
                    RecommendationExplainer::SIGNAL_STOCKOUT,
                    RecommendationExplainer::SIGNAL_RUNS_OUT_BEFORE_DELIVERY,
                ], true));

        return $actionable
            ->groupBy(fn (array $r) => $r['supplier_id'] ?? 0)
            ->map(function ($rows) use ($canCreatePo): array {
                $first = $rows->first();
                $supplierId = $first['supplier_id'];

                return [
                    'supplier_id' => $supplierId,
                    'supplier_name' => $supplierId ? $first['supplier_name'] : 'No supplier history yet',
                    'rows' => $rows->sortBy([
                        fn (array $a, array $b) => RecommendationExplainer::SIGNAL_PRIORITY[$a['signal']] <=> RecommendationExplainer::SIGNAL_PRIORITY[$b['signal']],
                    ])->values()->all(),
                    'create_url' => ($supplierId && $canCreatePo)
                        ? CreatePurchaseOrder::getUrl([
                            'branch' => $this->branchId,
                            'supplier' => $supplierId,
                            'ai' => 1,
                            'mode' => $this->mode,
                        ])
                        : null,
                    'urgency' => $rows->min(fn (array $r) => RecommendationExplainer::SIGNAL_PRIORITY[$r['signal']]),
                ];
            })
            ->sortBy('urgency')
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function slowMovingRows(): array
    {
        return collect($this->result()['recommendations'])
            ->filter(fn (array $r): bool => $r['signal'] === RecommendationExplainer::SIGNAL_SLOW_MOVING)
            ->values()
            ->all();
    }
}
