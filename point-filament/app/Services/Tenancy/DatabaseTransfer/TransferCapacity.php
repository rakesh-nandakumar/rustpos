<?php

namespace App\Services\Tenancy\DatabaseTransfer;

final class TransferCapacity
{
    /** Refuse gracefully before PHP exhausts memory and loses the ability to roll back/report. */
    public static function reserve(int $bytes): void
    {
        $setting = trim((string) ini_get('memory_limit'));
        if ($setting === '-1' || $setting === '') {
            return;
        }
        $unit = strtolower(substr($setting, -1));
        $limit = (int) $setting * match ($unit) {
            'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1,
        };
        if (memory_get_usage(true) + $bytes > $limit * 0.85) {
            throw new TransferException('This database exceeds the server’s available transfer memory. Increase PHP memory_limit or use a smaller archive. Nothing was replaced.');
        }
    }
}
