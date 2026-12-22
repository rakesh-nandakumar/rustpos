<?php

namespace App\Services\Tenancy\DatabaseTransfer;

/** File bytes live outside the database; portable paths never share another business's keys. */
final class TransferFiles
{
    public static function rewrite(array $row, ?int $destination = null): array
    {
        $prefix = trim(config('tenancy.storage_prefix', 'tenants'), '/');
        foreach (config('tenant-database.file_columns') as $column) {
            $value = $row[$column] ?? null;
            if (! is_string($value)) {
                continue;
            }
            if (preg_match('#^(?:(?:https?://[^/]+)?/(?:storage/)?)?'.preg_quote($prefix, '#').'/[0-9]+/(.+)$#D', $value, $match)) {
                $value = 'business-files/'.$match[1];
            }
            if (str_starts_with($value, 'business-files/')) {
                $suffix = substr($value, 15);
                if ($suffix === '' || str_contains($suffix, '\\') || str_contains($suffix, "\0") || array_intersect(explode('/', $suffix), ['.', '..', '']) !== []) {
                    throw new TransferException('Invalid managed file path in database archive.');
                }
                $row[$column] = $destination === null ? $value : "{$prefix}/{$destination}/{$suffix}";
            }
        }

        // Custom payment methods can store evidence paths inside their JSON field map.
        $fields = $row['custom_fields'] ?? null;
        $encoded = is_string($fields);
        $fields = $encoded ? json_decode($fields, true) : $fields;
        if (is_array($fields)) {
            foreach ($fields as $key => $value) {
                if (is_string($value)) {
                    $fields[$key] = self::rewrite(['file_path' => $value], $destination)['file_path'];
                }
            }
            $row['custom_fields'] = $encoded ? json_encode($fields, JSON_THROW_ON_ERROR) : $fields;
        }

        return $row;
    }
}
