# Fixture: demo

Frozen copy of the database built by `tools/setup-scratch-db.sh` on 2026-12-23 (foundation seed plus the harness demo seeders). Engine: **MySQL 8.0.46** (`tools/mysql8.sh`). It replaced the provisional MariaDB copy on the same day, and the golden files were recorded again.

The build is seeded and runs on a frozen clock (`FREEZE_NOW`, `SEED`), so the schema and the catalogue, supplier and purchasing data come out the same each time. Sales, returns, loyalty and audit rows still vary between builds (checked 2026-12-23), so this copy is frozen and never rebuilt in place. Golden files depend on these exact bytes: after any change here, reload with `tools/parity/load-fixture.sh`, re-record, and review the golden diffs.

- `schema.sql`: tables, no data
- `data.sql`: all rows (framework tables excluded)
- checksums: see `SHA256SUMS`

Contents worth knowing: tenant `vellix` holds every catalogue permission (`grantEntitlements`, fix H2 in `tools/demo-seeders/CHANGES.md`), and till session 13 at branch 1 is open.

Ids created by the build start at 1,000,000,001 per stage, so ids a scenario creates (counting from 1) never clash with them.
