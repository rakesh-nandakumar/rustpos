<?php

namespace App\Support;

use App\Models\Catalog\MainCategory;
use App\Models\Catalog\SubCategory;

/**
 * Decides which main/sub category an unlisted line may actually store.
 *
 * The terminals send two ids the operator picked in the unlisted-item builder,
 * and BOTH ARE OPTIONAL: a line may name neither, a main category alone, or
 * both. What arrives is still only a payload, so every write path (the held
 * cart, the sales order, the invoice) runs it through here before it reaches a
 * column - the same "a hidden control is not enough" rule the rest of the
 * unlisted feature follows.
 *
 * Three things are settled here rather than at each call site:
 *
 *  - A sub category belongs to exactly one main category, so naming one already
 *    names the other. When both are sent and disagree (a stale form, a crafted
 *    request), the sub category's own parent wins: the stored pair can never
 *    say "Beverages > Spanners".
 *  - A sub category on its own is accepted and its main category filled in, so
 *    the pair is always either empty, main-only, or a real parent/child.
 *  - An id that no longer resolves - deleted since the cart was built, another
 *    workspace's, or just garbage - becomes "no category". The lookups go
 *    through the models, so the tenant scope applies and soft-deleted rows are
 *    skipped. It degrades rather than throws: a category is descriptive
 *    metadata, and nothing about it is worth refusing a sale at the till.
 */
final class LineCategory
{
    /**
     * @return array{main_category_id: int|null, sub_category_id: int|null}
     */
    public static function resolve(mixed $mainCategoryId, mixed $subCategoryId): array
    {
        $subId = self::id($subCategoryId);

        if ($subId !== null) {
            $sub = SubCategory::query()->find($subId);

            if ($sub !== null) {
                return [
                    'main_category_id' => (int) $sub->main_category_id,
                    'sub_category_id' => (int) $sub->getKey(),
                ];
            }
        }

        $mainId = self::id($mainCategoryId);
        $main = $mainId === null ? null : MainCategory::query()->find($mainId);

        return [
            'main_category_id' => $main === null ? null : (int) $main->getKey(),
            'sub_category_id' => null,
        ];
    }

    /**
     * The same, for a line that may not be an unlisted one: only an unlisted
     * line is filed under categories of its own (a catalog line takes its
     * product's), so anything else stores none whatever the payload claims.
     *
     * @return array{main_category_id: int|null, sub_category_id: int|null}
     */
    public static function forLine(bool $isUnlisted, mixed $mainCategoryId, mixed $subCategoryId): array
    {
        return $isUnlisted
            ? self::resolve($mainCategoryId, $subCategoryId)
            : ['main_category_id' => null, 'sub_category_id' => null];
    }

    /**
     * The category columns an INSERT should carry for this line - and only the
     * ones that have a value.
     *
     * A line filed under no category used to be written with neither column
     * named, and still is. Naming them with null says nothing a column default
     * would not, yet it makes every insert depend on the columns existing: and
     * the live pipeline does not run migrations, so code can reach a server
     * before its schema does. This way an ordinary line - held, sold, invoiced,
     * re-snapshotted - writes exactly the row it always did, and only choosing a
     * category needs the new columns.
     *
     * @return array<string, int>
     */
    public static function columns(bool $isUnlisted, mixed $mainCategoryId, mixed $subCategoryId): array
    {
        return array_filter(
            self::forLine($isUnlisted, $mainCategoryId, $subCategoryId),
            fn (?int $id): bool => $id !== null,
        );
    }

    /** A positive integer id, or null for blank / zero / non-numeric. */
    private static function id(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $id = (int) $value;

        return $id > 0 ? $id : null;
    }
}
