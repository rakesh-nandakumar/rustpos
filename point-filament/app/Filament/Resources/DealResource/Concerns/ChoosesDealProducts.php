<?php

namespace App\Filament\Resources\DealResource\Concerns;

use App\Models\Lookups\DiscountType;
use App\Models\Promotions\Deal;
use App\Services\AuditLog;
use App\Services\CostTracking;
use App\Services\DealPriceCheck;
use App\Services\DealService;
use App\Support\Deals\DealCoverage;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * The product list on the deal form: everything the deal is pointed at, each
 * with its price after the deal, ticked unless it is left out.
 *
 * Only the products left out are kept here. The rest is worked out from the
 * form as it stands, so the list follows the groups and the discount as they
 * are changed, before anything is saved.
 */
trait ChoosesDealProducts
{
    /** @var array<int, int> */
    #[Locked]
    public array $exemptIds = [];

    public string $dealList = DealPriceCheck::ALL;

    public string $dealSearch = '';

    public int $dealPage = 1;

    private const DEAL_PER_PAGE = 25;

    public function updatedDealList(): void
    {
        $this->dealPage = 1;
    }

    public function updatedDealSearch(): void
    {
        $this->dealPage = 1;
    }

    /** The tick beside one product. */
    public function toggleDealProduct(int $productId): void
    {
        $this->exemptIds = in_array($productId, $this->exemptIds, true)
            ? array_values(array_diff($this->exemptIds, [$productId]))
            : [...$this->exemptIds, $productId];
    }

    /** Leaves out every product in the list as it is filtered now, on all its pages. */
    public function exemptDealList(): void
    {
        $ids = $this->dealPriceCheck()->ids($this->dealList, $this->dealSearch);
        $this->exemptIds = array_values(array_unique([...$this->exemptIds, ...$ids]));
        $this->dealPage = 1;
    }

    /** Puts them back in the deal. */
    public function includeDealList(): void
    {
        $ids = $this->dealPriceCheck()->ids($this->dealList, $this->dealSearch);
        $this->exemptIds = array_values(array_diff($this->exemptIds, $ids));
        $this->dealPage = 1;
    }

    /** @return array<string, mixed> */
    public function dealProductList(): array
    {
        $coverage = $this->dealCoverage();
        $state = [
            'costs' => app(CostTracking::class)->enabled(),
            'chosen' => ! $coverage->isEmpty(),
            'priced' => $this->dealDiscountValue() > 0 && $this->dealDiscountType() !== null,
        ];

        if (! $state['chosen']) {
            return $state;
        }

        $check = $this->dealPriceCheck();
        $total = $check->count($this->dealList, $this->dealSearch);
        $pages = max(1, (int) ceil($total / self::DEAL_PER_PAGE));
        $this->dealPage = min(max(1, $this->dealPage), $pages);
        $rows = $check->rows($this->dealList, $this->dealSearch, $this->dealPage, self::DEAL_PER_PAGE);

        // Other deals on the same products: only one applies, the older one.
        $overlaps = [];
        $elsewhere = [];
        $ownId = $this->dealRecord()?->id;
        $others = app(DealService::class)->overlapping($this->dealDate('starts_at'), $this->dealDate('ends_at'), $ownId);

        foreach ($others as $other) {
            $shared = fn () => $other->coverage()->constrain($coverage->covered()->where('products.is_active', true));
            $count = $shared()->count();

            if ($count === 0) {
                continue;
            }

            $entry = ['name' => $other->name, 'wins' => $ownId === null || $other->id < $ownId];
            $overlaps[] = $entry + ['count' => $count];

            foreach ($shared()->whereIntegerInRaw('products.id', $rows->pluck('id')->all())->toBase()->pluck('products.id') as $id) {
                $elsewhere[(int) $id] ??= $entry;
            }
        }

        return $state + [
            'counts' => $check->counts(),
            'rows' => $rows,
            'total' => $total,
            'pages' => $pages,
            'perPage' => self::DEAL_PER_PAGE,
            'overlaps' => $overlaps,
            'elsewhere' => $elsewhere,
        ];
    }

    /** A deal's dates as they are on the form; a half-typed one is none. */
    private function dealDate(string $field): ?CarbonImmutable
    {
        try {
            return filled($this->data[$field] ?? null) ? CarbonImmutable::parse($this->data[$field])->startOfDay() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function dealRecord(): ?Deal
    {
        return $this->record instanceof Deal ? $this->record : null;
    }

    private function dealCoverage(): DealCoverage
    {
        return new DealCoverage(
            (bool) ($this->data['applies_to_all'] ?? false),
            array_filter($this->data['groups'] ?? [], 'is_array'),
            array_map('intval', array_values($this->data['products'] ?? [])),
            $this->exemptIds,
        );
    }

    private function dealDiscountType(): ?string
    {
        return filled($this->data['discount_type_id'] ?? null)
            ? DiscountType::find((int) $this->data['discount_type_id'])?->code
            : null;
    }

    private function dealDiscountValue(): float
    {
        $value = $this->data['discount_value'] ?? null;

        return is_numeric($value) ? max(0.0, (float) $value) : 0.0;
    }

    private function dealPriceCheck(): DealPriceCheck
    {
        $type = $this->dealDiscountType();

        return new DealPriceCheck(
            $this->dealCoverage(),
            $this->exemptIds,
            $type,
            $type === null ? 0.0 : $this->dealDiscountValue(),
            app(CostTracking::class)->enabled(),
        );
    }

    /** Runs in the save's own transaction, after the groups and picked products are written. */
    protected function saveDealProducts(string $auditAction): void
    {
        $deal = $this->dealRecord();

        if ($deal === null) {
            return;
        }

        // A group left blank covers nothing: not worth keeping.
        $deal->groups()->whereNull('supplier_id')->whereNull('main_category_id')->whereNull('sub_category_id')->delete();
        $deal->unsetRelation('groups');

        // Only products the deal is pointed at can be left out of it.
        $exempt = $this->exemptIds === [] ? [] : $deal->coverage()->matched()
            ->whereIntegerInRaw('products.id', $this->exemptIds)
            ->toBase()
            ->pluck('products.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        DB::table('deal_products')->where('deal_id', $deal->id)->where('is_exempt', true)->delete();

        foreach (array_chunk($exempt, 500) as $chunk) {
            $deal->exemptProducts()->attach($chunk);
        }

        $this->exemptIds = $exempt;

        // The groups are rows of their own, so the tills are told by this that
        // the deal has changed (DealService::version()).
        $deal->touch();

        $counts = $this->dealPriceCheck()->counts();

        AuditLog::record($auditAction, $deal, [
            'name' => $deal->name,
            'products' => $counts['covered'],
            'left_out' => $counts['exempt'],
            'below_cost' => $counts['below'],
        ]);

        if ($counts['below'] > 0 && $deal->scheduleStatus() !== Deal::STATUS_ENDED) {
            Notification::make()
                ->title(number_format($counts['below']).' '.($counts['below'] === 1 ? 'product sells' : 'products sell').' below cost in this deal')
                ->body('Open the deal and choose “Below cost” above the product list to see them, or to leave them out.')
                ->warning()
                ->persistent()
                ->send();
        }
    }
}
