# Business database transfers

Master Control → Tenants → select a tenant → Database provides Export and Import.
Create Tenant offers default provisioning or an SQL upload; both require a new
business name and workspace slug. Imported users retain their passwords and MFA.

Import is a complete replacement, including soft-deleted rows, application and
landlord settings, permissions, business history, and indirectly owned children.
The destination tenant row (name, slug, environment, test parent, status, plan and
storage accounting) stays in place. Platform administrators, infrastructure
credentials, framework jobs/sessions and central backup/purge history are excluded.
User notifications and import/export history are included through their owners.

Database Backups lists exports and automatic pre-import recovery points with
business, environment, operator, date, import result, source business, row counts,
size and checksum. Download one and import it into a chosen destination to restore
that version. These backups have no automatic expiry; manage their retention in
private storage according to deployment needs. Backups remain available after a
tenant is soft-deleted. Downloads require an active central administrator.

## Background exports and progress

Confirming Export only queues the request and opens its progress page. SQL and
file downloads never pass through Livewire's base64 response transport. The page
polls committed progress every two seconds and can be reopened after navigation.
It shows actual row counts, the current stage, elapsed time and a throughput-based
estimate for remaining row writing. Saving and verification are separate stages;
the estimate is not a promise of total completion time.

Cancel export opens a second confirmation with **Quit export** and **Keep
processing**. A queued export cancels immediately; a running export stops at its
next chunk or phase checkpoint and removes its partial file. Completed exports
remain downloadable. Duplicate start requests reopen the current operation.

Export reads a repeatable-read snapshot on MySQL/MariaDB without locking business
rows or putting the tenant into maintenance mode. Counts use one UNION query;
ordinary relationship validation uses indexed anti-joins. Rows are read using
primary/composite-key pagination in chunks (default 1,000), and SQL is written to
private streams with incremental hashing. The manifest is finalized in place,
without copying the SQL body. On local private storage, the already-verified
staging file is atomically renamed into place without copying it. Remote backup
storage uses one local temporary file plus its uploaded backup. Neither the whole
business nor the whole SQL file is accumulated in PHP memory. Existing
import/recovery-point processing still has its documented memory checks and limits.

Deploy the export-progress migration and run a persistent dedicated worker:

```sh
php artisan migrate --force
php artisan queue:work tenant-database-exports --queue=database-transfers --timeout=3600 --tries=1
```

Use Supervisor/systemd or an equivalent service manager in production, and restart
workers after deployments. `composer dev` starts this worker locally. The dedicated
database queue has a 7,200-second retry interval, longer than the 3,600-second job
timeout, preventing a second worker from concurrently processing the same job.
Jobs are additionally claimed atomically and failures persist on the progress
page. An inactive worker leaves requests queued and visibly waiting; it never
falls back to a long-running browser request. Run the worker against the same
application database, private backup storage and shared cache as the web process.

The local synthetic scale check is reproducible with
`php output/tenant-export-scale-check.php 1000000`. It creates and removes its own
MariaDB test database and private backup files; it requires permission to create a
database. The report is written to `output/tenant-export-benchmark.json`. Increase
the configured transfer size/row limits for large businesses on both source and
destination; the benchmark sets explicit limits for its synthetic data only.

## Format and portability

The versioned `.sql` archive is a standalone data snapshot with CREATE TABLE and
INSERT statements, column types and unique keys. It has no tenant ID column or
tenant registry. `tenant_settings` and `tenant_permissions` appear as
`business_settings` and `business_permissions`. Hex string literals preserve
quotes, Unicode, line endings and binary values without SQL escaping ambiguity.
The importer parses this small grammar; it never executes uploaded SQL.

Transfers require the same application migrations, table definitions, relationship
configuration and database engine. Shared reference catalogs are matched by
content, so differing numeric permission/geography IDs are remapped. A missing or
ambiguous shared reference rejects the archive instead of altering global data.
Unknown schema versions are rejected; arbitrary mysqldump files are unsupported.

Primary IDs are recreated and relationships remapped, including optional cycles,
polymorphic subjects, serial arrays, queued checkout payloads and loyalty scopes.
Public UUIDs are preserved unless they conflict with existing records elsewhere;
shared UUIDs, such as a queued sale and its invoice, remain equal. Historical
polymorphic references to deleted records become null rather than pointing at
another business. Original historical context remains in the audit data.
Legacy optional user-attribution fields (such as `created_by`, `updated_by`,
`deleted_by` and audit actors) become null in the snapshot when the user is outside
the exported business. Valid actors are retained and remapped. This preserves the
business records without copying another tenant's users or modifying source data.

MFA secrets are decrypted with the source app key and encrypted with the destination
app key. Application keys and platform storage credentials are never exported.
Archives contain password hashes, MFA secrets and confidential business data;
download and store them accordingly. Device tokens are invalidated on import.
Passkeys conflicting with another workspace require registration again. Existing
database sessions are revoked; fresh user IDs also invalidate existing sessions
stored through other drivers.

## Files and operational limits

This transfers the database, not object-storage bytes. Managed asset references
become `business-files/...` in the archive, then
`<tenancy.storage_prefix>/<destination ID>/...` on import. Copy uploaded files
separately into that destination directory. This prevents a test workspace from
deleting or changing the original workspace's files through imported references.
External URLs and application static-image paths are retained.

Default limits are 100 MiB SQL and 500,000 rows including reference catalogs.
Configure `TENANT_DATABASE_MAX_MB` and `TENANT_DATABASE_MAX_ROWS` as necessary.
Livewire's temporary transport accepts the configured file limit; PHP
`upload_max_filesize`, `post_max_size`, memory and proxy limits must also allow it.
Memory checks reject transfers that cannot fit safely in the current PHP worker.
Temporary SQL uploads are read through Livewire's configured storage disk, including
remote disks. Rejected imports keep the dialog open and show the reason beside the
upload, so the selected destination and confirmation are retained for correction.

Backups use the private `local` disk by default (`config/tenant-database.php`).
Use persistent private storage shared by application nodes. The configured cache
must also be shared across nodes so per-tenant operation locks work correctly.
The existing purge/restore operations use that same lock. During import, tenant HTTP requests
receive a temporary 503; queued-sale processing skips the tenant. Export leaves
normal tenant traffic available.
Other background jobs should be paused for an operational restore. Database row
locks and a second snapshot comparison refuse concurrent destination changes.

The saved backup is read back and verified before replacement starts. Replacement
and its success status commit together in one transaction with foreign-key
enforcement enabled. A failure rolls back the replacement and keeps its recovery
point with `import_failed` status. Creating a tenant from an upload is transactional
and creates no recovery file for an unused new workspace.

Deploy migrations with `php artisan migrate --force`. The original migrations add backup
history and make return-GRN numbers and retired-ledger evidence keys unique
within each tenant, allowing a live business and test copy to coexist. Reverting
the uniqueness migration requires first resolving duplicate keys across tenants.
The export-progress migration adds operational history and does not invalidate
existing SQL archives from an otherwise unchanged business schema.
