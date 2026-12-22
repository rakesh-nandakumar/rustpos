<?php

namespace App\Filament\Support;

use App\Services\CurrentContext;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;

/**
 * Filters that more than one table needs, built once so they behave the same
 * wherever they appear. They live in the panel above every table (see
 * {@see LiveTableFilters}), so they apply as they are typed.
 */
final class TableFilters
{
    /**
     * A "contains" box. Every word typed has to be found, in any order, in at
     * least one of the columns - so "gold ring" finds "Ring, Gold 22k".
     *
     * A column written `relation.column` is looked up on the related record.
     *
     * @param  string|array<int, string>  $columns
     */
    public static function text(string $name, string $label, string|array $columns, ?string $placeholder = null): Filter
    {
        $columns = (array) $columns;

        return Filter::make($name)
            ->label($label)
            ->schema([
                TextInput::make('value')
                    ->label($label)
                    ->placeholder($placeholder),
            ])
            ->query(fn (Builder $query, array $data): Builder => self::containsWords($query, $data['value'] ?? null, $columns))
            ->indicateUsing(fn (array $data): ?string => filled($data['value'] ?? null) ? $label.': '.trim((string) $data['value']) : null);
    }

    /**
     * Narrows a query to rows where every word in $term is found in one of $columns.
     *
     * @param  array<int, string>  $columns
     */
    public static function containsWords(Builder $query, mixed $term, array $columns): Builder
    {
        $words = preg_split('/\s+/', trim((string) $term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($words as $word) {
            $like = '%'.$word.'%';

            $query->where(function (Builder $q) use ($columns, $like): void {
                foreach ($columns as $column) {
                    if (str_contains($column, '.')) {
                        $relation = substr($column, 0, (int) strrpos($column, '.'));
                        $field = substr($column, (int) strrpos($column, '.') + 1);

                        $q->orWhereHas($relation, fn (Builder $related) => $related->where($field, 'like', $like));

                        continue;
                    }

                    $q->orWhere($q->qualifyColumn($column), 'like', $like);
                }
            });
        }

        return $query;
    }

    /**
     * The barcode box: quick, and sure of itself once it has the code.
     *
     * While a barcode is being typed (or only part of one is known) the table
     * lists every product whose barcode CONTAINS what has been typed - the
     * suggestions. The moment what is in the box is exactly one product's
     * whole barcode (a scan, or the last digit typed), the list shrinks to that
     * product alone. It is the same box either way: nothing to switch.
     *
     * Short wait (a quarter second, not the half second of other typed filters)
     * because a scanner types the whole code in one burst and the answer should
     * be there by the time the beep is over.
     */
    public static function barcode(string $column = 'barcode', string $name = 'barcode', string $label = 'Barcode'): Filter
    {
        return Filter::make($name)
            ->label($label)
            ->schema([
                TextInput::make('value')
                    ->label($label)
                    ->placeholder('Scan or type a barcode')
                    ->live(debounce: '250ms')
                    // A scanner is a keyboard: the page-wide scan capture
                    // (scan-capture-script) would swallow its burst of keys here
                    // like in any other field. This box is where a scan belongs.
                    ->extraInputAttributes(['data-scan-ignore' => '', 'spellcheck' => 'false']),
            ])
            ->query(fn (Builder $query, array $data): Builder => self::matchBarcode($query, $data['value'] ?? null, $column))
            ->indicateUsing(fn (array $data): ?string => filled($data['value'] ?? null) ? $label.': '.trim((string) $data['value']) : null);
    }

    /**
     * Exact barcode when there is one, else everything that contains it.
     */
    public static function matchBarcode(Builder $query, mixed $term, string $column = 'barcode'): Builder
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        $qualified = $query->qualifyColumn($column);

        // Asked of the same query the table is built from, so a product the
        // list would not show anyway (deleted, another branch's) does not turn
        // a search for something else into an exact hit.
        $exact = $query->clone()->where($qualified, $term)->exists();

        return $exact
            ? $query->where($qualified, $term)
            : $query->where($qualified, 'like', '%'.$term.'%');
    }

    /**
     * "When": the same range picker the reports use (Today, This week, ...
     * Custom), opening on All time so a list is never quietly cut to a period.
     */
    public static function date(string $column = 'created_at', string $label = 'Date', string $name = 'date'): Filter
    {
        return ReportDateRange::filter($column, allowAll: true, name: $name, label: $label);
    }

    /** "How much": a from - to pair on a money (or any numeric) column. */
    public static function amount(string $column, string $label, ?string $name = null): Filter
    {
        return Filter::make($name ?? $column.'_range')
            ->label($label)
            ->schema([
                TextInput::make('from')->label($label.' from')->numeric()->minValue(0),
                TextInput::make('to')->label($label.' to')->numeric()->minValue(0),
            ])
            ->columns(2)
            ->query(fn (Builder $query, array $data): Builder => $query
                ->when(is_numeric($data['from'] ?? null), fn (Builder $q) => $q->where($q->qualifyColumn($column), '>=', $data['from']))
                ->when(is_numeric($data['to'] ?? null), fn (Builder $q) => $q->where($q->qualifyColumn($column), '<=', $data['to'])))
            ->indicateUsing(function (array $data) use ($label): array {
                $indicators = [];

                if (is_numeric($data['from'] ?? null)) {
                    $indicators[] = $label.' from '.$data['from'];
                }

                if (is_numeric($data['to'] ?? null)) {
                    $indicators[] = $label.' up to '.$data['to'];
                }

                return $indicators;
            });
    }

    /**
     * "Where": the branch a record belongs to. Only worth showing to someone who
     * can see more than one branch.
     */
    public static function branch(string $column = 'branch_id', string $relation = 'branch', string $label = 'Branch'): SelectFilter
    {
        return SelectFilter::make($column)
            ->label($label)
            ->relationship($relation, 'name')
            ->searchable()
            ->preload()
            ->visible(fn (): bool => app(CurrentContext::class)->branches()->count() > 1);
    }

    /** "Who": the user who created / processed / opened the record. */
    public static function user(string $column = 'created_by', string $relation = 'creator', string $label = 'Created by', ?Closure $visible = null): SelectFilter
    {
        $filter = SelectFilter::make($column)
            ->label($label)
            ->relationship($relation, 'name')
            ->searchable()
            ->preload();

        return $visible ? $filter->visible($visible) : $filter;
    }

    public static function customer(string $column = 'customer_id', string $relation = 'customer'): SelectFilter
    {
        return SelectFilter::make($column)
            ->label('Customer')
            ->relationship($relation, 'business_name')
            ->searchable();
    }

    /** Suppliers are only offered to people allowed to see them at all. */
    public static function supplier(string $column = 'supplier_id', string $relation = 'supplier'): SelectFilter
    {
        return SelectFilter::make($column)
            ->label('Supplier')
            ->relationship($relation, 'name')
            ->searchable()
            ->preload()
            ->visible(fn (): bool => Perm::can('isms_suppliers', 'access'));
    }

    public static function product(string $column = 'product_id', string $relation = 'product'): SelectFilter
    {
        return SelectFilter::make($column)
            ->label('Product')
            ->relationship($relation, 'name')
            ->searchable();
    }

    /**
     * A yes/no question put to the list as a single switch.
     *
     * @param  Closure(Builder): mixed  $apply
     */
    public static function toggle(string $name, string $label, Closure $apply): Filter
    {
        return Filter::make($name)
            ->label($label)
            ->toggle()
            ->query(function (Builder $query) use ($apply): Builder {
                $apply($query);

                return $query;
            });
    }
}
