<?php

namespace App\Filament\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TimePicker;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;

/**
 * The single "Date Range Preset" control shared by every report.
 *
 * Replaces the old pair of standalone From/To date pickers with one dropdown
 * (Today — default — / This Week / Last Week / This Month / Last Month /
 * This Year / Custom); the From/To pickers only appear when `custom` is
 * chosen. Both the report pages and the simplified report Resources
 * (CashMovementResource) build their date filter through {@see Filter()}, so
 * the preset semantics, the applied window and the human-readable
 * description all stay in lockstep.
 *
 * A report is always about a period, so "Today" stays the default and there is
 * no way to ask for no limit. A screen that is a running history rather than a
 * report (Till History) opts in to an extra "All Time" preset instead, via
 * `filter(allowAll: true)`, and opens showing everything.
 */
final class ReportDateRange
{
    /** The preset that applies no date limit. Only offered where a screen opts in. */
    public const ALL = 'all';

    /**
     * @param  bool  $withAll  Put "All Time" first (the `allowAll` option of filter()).
     * @return array<string, string>
     */
    public static function options(bool $withAll = false): array
    {
        $options = [
            'today' => 'Today',
            'yesterday' => 'Yesterday',
            'this_week' => 'This Week',
            'last_week' => 'Last Week',
            'this_month' => 'This Month',
            'last_month' => 'Last Month',
            'this_year' => 'This Year',
            'custom' => 'Custom',
        ];

        return $withAll ? [self::ALL => 'All Time'] + $options : $options;
    }

    public static function label(string $range): string
    {
        return self::options(withAll: true)[$range] ?? $range;
    }

    /**
     * @param  bool  $allowAll  Offer "All Time" and make it the default, so the
     *                          list opens showing every row rather than only
     *                          today's. The other presets still narrow it.
     */
    public static function filter(string $column = 'created_at', bool $allowAll = false, bool $withTime = false, string $name = 'date', string $label = 'Date range'): Filter
    {
        return Filter::make($name)
            ->label($label)
            ->schema([
                Select::make('range')
                    ->label('Range')
                    ->options(self::options($allowAll))
                    ->default($allowAll ? self::ALL : 'this_week')
                    ->live(),
                DatePicker::make('from')
                    ->label('From date')
                    ->visible(fn (Get $get): bool => $get('range') === 'custom'),
                DatePicker::make('to')
                    ->label('To date')
                    ->visible(fn (Get $get): bool => $get('range') === 'custom'),
                // Opt-in (withTime): narrow the range to a time of day — from
                // this time on its first day, up to that time on its last.
                TimePicker::make('from_time')
                    ->label('From time')
                    ->seconds(false)
                    ->visible(fn (Get $get): bool => $withTime && $get('range') !== self::ALL),
                TimePicker::make('to_time')
                    ->label('To time')
                    ->seconds(false)
                    ->visible(fn (Get $get): bool => $withTime && $get('range') !== self::ALL),
            ])
            // "All Time", or "Custom" before a date is picked, limits nothing,
            // so it is not a filter worth a badge.
            ->indicateUsing(fn (array $data): ?string => filled($data['range'] ?? null) && self::bounds($data) !== null
                ? 'Range: '.self::describe($data)
                : null)
            ->query(fn (Builder $query, array $data): Builder => self::apply($query, $data, $column));
    }

    /**
     * The closed [from, to] window implied by the filter's state. `custom`
     * uses the user's own dates; every preset is computed against now.
     *
     * @param  array<string, mixed>  $data
     * @return array{CarbonInterface, CarbonInterface} | null
     */
    public static function bounds(array $data): ?array
    {
        $range = $data['range'] ?? 'today';

        // Explicit, never inferred from a blank: an empty state still means
        // today, exactly as it does for every report.
        if ($range === self::ALL) {
            return null;
        }

        if ($range === 'custom') {
            [$from, $to] = self::customDates($data);

            if ($from === null && $to === null) {
                return null;
            }

            return self::withTimes([
                $from !== null ? Carbon::parse($from)->startOfDay() : Carbon::create(1, 1, 1),
                $to !== null ? Carbon::parse($to)->endOfDay() : Carbon::create(9999, 12, 31),
            ], $data);
        }

        $from = match ($range) {
            'yesterday' => today()->subDay(),
            'this_week' => now()->startOfWeek(),
            'last_week' => now()->subWeek()->startOfWeek(),
            'this_month' => now()->startOfMonth(),
            'last_month' => now()->subMonthNoOverflow()->startOfMonth(),
            'this_year' => now()->startOfYear(),
            default => today(),
        };
        $to = match ($range) {
            'yesterday' => today()->subDay(),
            'this_week' => now()->endOfWeek(),
            'last_week' => now()->subWeek()->endOfWeek(),
            'this_month' => now()->endOfMonth(),
            'last_month' => now()->subMonthNoOverflow()->endOfMonth(),
            'this_year' => now()->endOfYear(),
            default => today(),
        };

        return self::withTimes([$from->startOfDay(), $to->endOfDay()], $data);
    }

    /**
     * The `custom` preset's dates. A date box that was cleared sends "", which
     * means no limit on that side (Carbon would read it as today).
     *
     * @param  array<string, mixed>  $data
     * @return array{?string, ?string} [from, to]
     */
    private static function customDates(array $data): array
    {
        return array_map(
            fn (mixed $date) => filled($date) ? $date : null,
            [$data['from'] ?? null, $data['to'] ?? null],
        );
    }

    /**
     * Applies the optional time of day (filter(withTime: true)): the window
     * starts at `from_time` on its first day and ends at the end of the
     * `to_time` minute on its last. An open end (year 1 / 9999) stays open.
     *
     * @param  array{CarbonInterface, CarbonInterface}  $bounds
     * @param  array<string, mixed>  $data
     * @return array{CarbonInterface, CarbonInterface}
     */
    private static function withTimes(array $bounds, array $data): array
    {
        [$from, $to] = $bounds;
        $fromTime = self::time($data['from_time'] ?? null);
        $toTime = self::time($data['to_time'] ?? null);

        if ($fromTime !== null && $from->year > 1) {
            $from = $from->copy()->setTime($fromTime[0], $fromTime[1], 0);
        }
        if ($toTime !== null && $to->year < 9999) {
            $to = $to->copy()->setTime($toTime[0], $toTime[1], 59);
        }

        return [$from, $to];
    }

    /** @return array{int, int}|null [hour, minute] from "14:30" / "14:30:00" */
    private static function time(mixed $value): ?array
    {
        if (! is_string($value) || ! preg_match('/^(\d{1,2}):(\d{2})/', trim($value), $m)) {
            return null;
        }

        return [min(23, (int) $m[1]), min(59, (int) $m[2])];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function apply(Builder $query, array $data, string $column = 'created_at'): Builder
    {
        $bounds = self::bounds($data);

        if ($bounds === null) {
            return $query;
        }

        [$from, $to] = $bounds;

        return $query
            ->when($from->year > 1, fn (Builder $q) => $q->where($column, '>=', $from))
            ->when($to->year < 9999, fn (Builder $q) => $q->where($column, '<=', $to));
    }

    /**
     * "Period" line used in PDF headers and receipt printouts so the exported
     * document names the window it actually covers.
     *
     * @param  array<string, mixed>  $data
     */
    public static function describe(array $data): string
    {
        $range = $data['range'] ?? 'today';
        $fromTime = self::time($data['from_time'] ?? null);
        $toTime = self::time($data['to_time'] ?? null);
        $hhmm = fn (array $t): string => sprintf('%02d:%02d', $t[0], $t[1]);
        $times = $range === self::ALL || ($fromTime === null && $toTime === null)
            ? ''
            : ', '.($fromTime !== null ? $hhmm($fromTime) : '00:00').' – '.($toTime !== null ? $hhmm($toTime) : '23:59');

        if ($range === 'custom') {
            [$from, $to] = self::customDates($data);

            return match (true) {
                $from !== null && $to !== null => Carbon::parse($from)->toDateString().' – '.Carbon::parse($to)->toDateString().$times,
                $from !== null => 'From '.Carbon::parse($from)->toDateString().$times,
                $to !== null => 'Until '.Carbon::parse($to)->toDateString().$times,
                default => self::label(self::ALL),
            };
        }

        return self::label($range).$times;
    }
}
