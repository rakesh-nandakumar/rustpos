<?php

namespace App\Support\Deals;

use App\Models\Catalog\Product;
use App\Models\Promotions\Deal;
use App\Models\Promotions\DealGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Which products a deal covers, as a constraint on a products query: every
 * product, or those in any of its groups plus those picked one by one, less
 * the exempt ones.
 *
 * The one place that rule is written. The tills, the invoice engine and the
 * deal form (a deal not saved yet) all go through it, so the list a manager
 * checks is the list that is discounted. It is evaluated when asked, so a
 * product added to a covered category later is in the deal too.
 */
final class DealCoverage
{
    /** @var list<array<string, int>> only the columns each group names */
    private readonly array $groups;

    /**
     * @param  iterable<array<string, mixed>>  $groups
     * @param  array<int, int>|QueryBuilder  $picked
     * @param  array<int, int>|QueryBuilder  $exempt
     */
    public function __construct(
        private readonly bool $everything,
        iterable $groups,
        private readonly array|QueryBuilder $picked = [],
        private readonly array|QueryBuilder $exempt = [],
    ) {
        $this->groups = collect($groups)
            ->map(fn (array $group): array => array_map('intval', array_filter(
                array_intersect_key($group, array_flip(DealGroup::COLUMNS)),
                fn (mixed $id): bool => (int) $id > 0,
            )))
            // A group with nothing chosen yet is not "everything".
            ->filter()
            ->values()
            ->all();
    }

    public static function of(Deal $deal): self
    {
        $listed = fn (bool $exempt): QueryBuilder => DB::table('deal_products')
            ->select('product_id')
            ->where('deal_id', $deal->getKey())
            ->where('is_exempt', $exempt);

        return new self(
            (bool) $deal->applies_to_all,
            $deal->groups->map(fn (DealGroup $group): array => $group->only(DealGroup::COLUMNS)),
            $listed(false),
            $listed(true),
        );
    }

    /** Whether nothing at all has been chosen yet. Only known for a deal given as lists. */
    public function isEmpty(): bool
    {
        return ! $this->everything && $this->groups === [] && $this->picked === [];
    }

    /** The products the deal was pointed at, exempt ones included. */
    public function matched(): Builder
    {
        return $this->constrain(Product::query(), withExempt: true);
    }

    /** The products the deal discounts. */
    public function covered(): Builder
    {
        return $this->constrain(Product::query());
    }

    public function constrain(Builder $products, bool $withExempt = false): Builder
    {
        if (! $this->everything) {
            $products->where(function (Builder $any): void {
                // Matches nothing by itself, so a deal with no products has none.
                $this->whereListed($any, $this->picked);

                foreach ($this->groups as $group) {
                    $any->orWhere(function (Builder $all) use ($group): void {
                        foreach ($group as $column => $id) {
                            $all->where("products.{$column}", $id);
                        }
                    });
                }
            });
        }

        return $withExempt ? $products : $this->whereListed($products, $this->exempt, not: true);
    }

    /** @param  array<int, int>|QueryBuilder  $ids */
    private function whereListed(Builder $query, array|QueryBuilder $ids, bool $not = false): Builder
    {
        // Written into the statement, not bound: a list can be longer than the
        // number of placeholders a database accepts.
        return is_array($ids)
            ? $query->whereIntegerInRaw('products.id', $ids, 'and', $not)
            : $query->whereIn('products.id', clone $ids, 'and', $not);
    }
}
