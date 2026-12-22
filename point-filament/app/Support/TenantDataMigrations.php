<?php

namespace App\Support;

use App\Models\Central\Tenant;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Str;
use Throwable;

/**
 * Migrations that load one business's own data (opening stock, catalogues,
 * fixes to their records) live apart from the application's schema
 * migrations, one folder per tenant:
 *
 *   database/migrations/tenant_data/<tenant>/   the migrations
 *   database/data/<tenant>/                     the files they read
 *
 * `<tenant>` is the tenant's slug, or its business name in kebab-case
 * (e.g. "shoe-lala" for SHOE LALA). `php artisan migrate` and GET /migrate
 * run the schema only; a tenant's folder is run on purpose with
 * `php artisan migrate:tenant <tenant>` or GET /migrate/tenant/<tenant>.
 *
 * Laravel's migrations table records only a migration's file name, never its
 * folder, so a migration that ran before it was moved here still counts as
 * run: nothing runs twice.
 */
class TenantDataMigrations
{
    public const FOLDER = 'migrations/tenant_data';

    public static function root(): string
    {
        return database_path(self::FOLDER);
    }

    /** @return list<string> every tenant folder, sorted */
    public static function folders(): array
    {
        $folders = glob(self::root().DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [];
        $names = array_map('basename', $folders);
        sort($names);

        return $names;
    }

    public static function path(string $folder): string
    {
        return self::root().DIRECTORY_SEPARATOR.$folder;
    }

    /** The data files of a tenant folder (database/data/<tenant>/<file>). */
    public static function dataPath(string $folder, string $file = ''): string
    {
        return database_path('data'.DIRECTORY_SEPARATOR.$folder.($file !== '' ? DIRECTORY_SEPARATOR.$file : ''));
    }

    /**
     * The folder meant by `$tenant`: a folder name (any case, spaces or
     * underscores for dashes), or a tenant's id, slug or name — its slug's
     * folder, else its kebab-cased name's.
     */
    public static function resolve(string $tenant): ?string
    {
        $folders = self::folders();
        $wanted = trim($tenant);

        foreach ([$wanted, Str::slug($wanted)] as $candidate) {
            foreach ($folders as $folder) {
                if (strcasecmp($folder, $candidate) === 0) {
                    return $folder;
                }
            }
        }

        try {
            $record = Tenant::query()
                ->when(ctype_digit($wanted), fn ($q) => $q->whereKey((int) $wanted), fn ($q) => $q->where('slug', $wanted)->orWhere('name', $wanted))
                ->first();
        } catch (Throwable) {
            return null; // no tenants table yet
        }

        if ($record === null) {
            return null;
        }

        foreach ([(string) $record->slug, Str::slug((string) $record->name)] as $candidate) {
            if ($candidate !== '' && in_array($candidate, $folders, true)) {
                return $candidate;
            }
        }

        return null;
    }

    /** @return list<string> the folder's migrations not run yet */
    public static function pending(string $folder): array
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');
        $files = array_keys($migrator->getMigrationFiles([self::path($folder)]));

        if (! $migrator->repositoryExists()) {
            return $files;
        }

        return array_values(array_diff($files, $migrator->getRepository()->getRan()));
    }

    /** @return list<string> every migration in the folder */
    public static function migrations(string $folder): array
    {
        return array_keys(app('migrator')->getMigrationFiles([self::path($folder)]));
    }
}
