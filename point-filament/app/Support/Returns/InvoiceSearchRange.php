<?php

namespace App\Support\Returns;

use Carbon\Carbon;
use Carbon\CarbonInterface;

final class InvoiceSearchRange
{
    public const FORMAT_RULE = 'date_format:Y-m-d,Y-m-d\TH:i,Y-m-d H:i,Y-m-d H:i:s';

    public static function from(string $value): Carbon
    {
        return Carbon::parse($value)->startOfMinute();
    }

    /** Include the selected minute, or the entire day for older date-only calls. */
    public static function untilExclusive(string $value): Carbon
    {
        $time = Carbon::parse($value);

        return strlen($value) === 10 ? $time->startOfDay()->addDay() : $time->startOfMinute()->addMinute();
    }

    public static function contains(CarbonInterface $soldAt, ?string $from, ?string $until): bool
    {
        return (! filled($from) || $soldAt->gte(self::from($from)))
            && (! filled($until) || $soldAt->lt(self::untilExclusive($until)));
    }
}
