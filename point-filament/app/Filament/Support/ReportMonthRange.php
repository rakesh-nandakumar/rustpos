<?php

namespace App\Filament\Support;

use Carbon\Carbon;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Filters\Filter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ReportMonthRange
{
    public const OPTIONS = ['this_month' => 'This Month', 'last_month' => 'Last Month', 'selected_month' => 'Selected Month', 'year' => 'Year'];

    public static function filter(): Filter
    {
        return Filter::make('period')->schema([
            Select::make('range')->label('Period')->options(self::OPTIONS)->default('this_month')->live(),
            TextInput::make('month')->label('Month')->type('month')->default(now()->format('Y-m'))
                ->visible(fn (Get $get): bool => $get('range') === 'selected_month')->required(fn (Get $get): bool => $get('range') === 'selected_month'),
            TextInput::make('year')->label('Year')->numeric()->minValue(1900)->maxValue(9999)->default(now()->year)
                ->visible(fn (Get $get): bool => $get('range') === 'year')->required(fn (Get $get): bool => $get('range') === 'year'),
        ])->indicateUsing(fn (array $data): string => self::describe($data));
    }

    public static function bounds(array $data): array
    {
        $range = $data['range'] ?? 'this_month';
        Validator::make(['range' => $range], ['range' => ['required', Rule::in(array_keys(self::OPTIONS))]])->validate();
        // The filter applies while it is being typed, so a month or year can
        // arrive blank or half typed: read those as the current one.
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) ($data['month'] ?? ''))
            ? $data['month']
            : now()->format('Y-m');
        $year = filter_var($data['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 9999]])
            ?: now()->year;
        $from = match ($range) {
            'last_month' => now()->subMonthNoOverflow()->startOfMonth(),
            'selected_month' => Carbon::parse($month.'-01')->startOfMonth(),
            'year' => Carbon::create($year, 1, 1)->startOfYear(),
            default => now()->startOfMonth(),
        };

        return [$from->startOfDay(), $range === 'year' ? $from->copy()->endOfYear() : $from->copy()->endOfMonth()];
    }

    public static function describe(array $data): string
    {
        [$from] = self::bounds($data);

        return ($data['range'] ?? '') === 'year' ? $from->format('Y') : $from->format('F Y');
    }
}
