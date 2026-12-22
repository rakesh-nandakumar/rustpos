<?php

namespace App\Filament\Support;

use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Support\Enums\Size;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;

/**
 * The one way every table in the app shows and applies its filters.
 *
 * WHERE: the filters sit in a panel ABOVE the table, open when the page loads,
 * so anybody looking at a list can see at once what it can be narrowed by. The
 * panel can be folded away with its "Filters" button (which also carries the
 * count of filters in use). There is no filter button at the right-hand side of
 * the table's toolbar - no dropdown, no modal - anywhere.
 *
 * WHEN: filters apply as soon as they change; there is no "Apply filters"
 * button. Choices (selects, toggles, checkboxes) apply at once. A filter that
 * is typed into (text, numbers, dates, times) waits for a pause, the same delay
 * as the table's own search box, so a half-typed value is not searched on
 * every key.
 *
 * Registered with Table::configureUsing() in AppServiceProvider, so every
 * listing, report, relation manager and table widget gets it. A table must
 * therefore NOT set its own ->filtersLayout(): that is what would bring the
 * dropdown (or a panel that starts folded) back for that one table.
 */
final class LiveTableFilters
{
    public const DEBOUNCE = '500ms';

    public static function configure(Table $table): void
    {
        $table
            ->deferFilters(false)
            ->filtersLayout(FiltersLayout::AboveContentCollapsible)
            // A funnel icon on its own does not say it folds the panel away.
            ->filtersTriggerAction(fn (Action $action): Action => $action
                ->button()
                ->outlined()
                ->size(Size::Small)
                ->label('Show / hide filters'))
            // Filament starts a collapsible panel folded. Ours starts open: the
            // table's Alpine state (`areFiltersOpen`) is set once, as the
            // table is initialised, and the Filters button still folds it.
            ->extraAttributes(
                fn (Table $table): array => $table->getFiltersLayout() === FiltersLayout::AboveContentCollapsible
                    ? ['x-init' => 'areFiltersOpen = true']
                    : [],
                merge: true,
            )
            ->filtersFormSchema(function (array $filters): array {
                foreach ($filters as $filter) {
                    $fields = $filter->getDefaultChildComponents();

                    if (self::isTypedInto($fields)) {
                        // Inherited by every field that sets no live() of its own.
                        $filter->live(debounce: self::DEBOUNCE);
                    }

                    // A "from - to" pair (two typed or dated boxes, no choice list)
                    // gets two columns of the panel, side by side, so neither box
                    // is squeezed. Every breakpoint is named: a filter already
                    // carries a span for `lg`, which would win over a lone `sm`.
                    if (self::isRange($fields)) {
                        $filter
                            ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 2, 'xl' => 2, '2xl' => 2])
                            ->columns(['default' => 1, 'sm' => 2]);
                    }
                }

                return array_values($filters);
            });
    }

    /**
     * @param  array<mixed>  $fields
     */
    private static function isRange(array $fields): bool
    {
        $boxes = 0;

        foreach ($fields as $field) {
            if ($field instanceof Select) {
                return false;
            }

            if ($field instanceof TextInput || $field instanceof DateTimePicker) {
                $boxes++;
            }
        }

        return $boxes >= 2;
    }

    /**
     * @param  array<mixed>  $fields
     */
    private static function isTypedInto(array $fields): bool
    {
        foreach ($fields as $field) {
            // DateTimePicker covers DatePicker and TimePicker.
            if ($field instanceof TextInput || $field instanceof Textarea || $field instanceof DateTimePicker) {
                return true;
            }
        }

        return false;
    }
}
