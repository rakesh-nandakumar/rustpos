# Tenant data migrations

Migrations here load one business's own data (opening stock, catalogues,
fixes to their records). The application's schema migrations stay in
`database/migrations/`.

```
database/migrations/tenant_data/<tenant>/   the migrations
database/data/<tenant>/                     the JSON files they read
```

`<tenant>` is the tenant's slug, or its business name in kebab-case.

| Folder | Tenant |
| --- | --- |
| `shoe-lala` | SHOE LALA (tenant 10) |
| `visvam-traders` | VISVAM TRADERS (tenants 13 main, 14 test) |
| `crystal` | Crystal (tenant 15) |
| `diamond` | Diamond V Auto Lanka (PVT) LTD (tenant 16) |

## Running them

`php artisan migrate` and `GET /migrate` run the schema only. A tenant's
folder is run on purpose:

```sh
php artisan migrate:tenant                    # each folder and how many are pending
php artisan migrate:tenant crystal            # by folder, or tenant id / slug / name
php artisan migrate:tenant crystal --status   # ran / pending
php artisan migrate:tenant crystal --pretend  # the SQL, without running it
php artisan migrate:tenant --all              # every folder
```

Without shell access, as a landlord admin: `GET /migrate/tenant` (list),
`GET /migrate/tenant/crystal` (run), `?status=1`, `?pretend=1`,
`GET /migrate/tenant/all`.

## Adding one

1. Put the data in `database/data/<tenant>/` and read it with
   `database_path('data/<tenant>/<file>.json')`.
2. Put the migration in `database/migrations/tenant_data/<tenant>/`, with the
   usual timestamped name. Check the tenant id **and** its name or slug before
   writing, and do nothing where the tenant is missing — the same code runs on
   every installation.
3. Deploy, then run `migrate:tenant <tenant>` (or `/migrate/tenant/<tenant>`).

The `migrations` table records only a migration's file name, not its folder,
so a migration that ran before it was moved here still counts as run.
