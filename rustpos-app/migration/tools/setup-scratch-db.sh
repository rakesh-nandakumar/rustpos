#!/usr/bin/env bash
# Step 1 (provisional): build a scratch copy of the PHP app's database and dump
# its schema, reference data and demo data for the Rust port.
#
# PROVISIONAL: runs on XAMPP MariaDB 10.4. Production is MySQL 8. Re-run this
# script against MySQL 8 once it is installed, and replace every
# *.mariadb-provisional.* file it writes.
#
# Start XAMPP MariaDB with MySQL 8's timestamp behaviour first:
#   C:/xampp/mysql/bin/mysqld.exe --defaults-file=C:/xampp/mysql/bin/my.ini \
#     --standalone --console --explicit-defaults-for-timestamp=ON
#
# Usage (Git Bash):  bash setup-scratch-db.sh
#   PORT=n    3307 with BIN and TAG=mysql8 for the private MySQL 8 (mysql8.sh)
#   DB=name   database to create (default vellix_point_scratch; must not exist)
#   BIN=dir   folder holding mysql.exe / mysqldump.exe (default XAMPP)
#   TAG=text  file-name tag for the engine (default mariadb-provisional)
#   RESET=1   drop DB first, allowed only for names ending in _scratch
#   MARIADB_COMPAT=1|0  local MariaDB fixes, see boot-point-filament.php
#             (default 1 when TAG contains "mariadb"; must be 0 on MySQL 8)
#
# Touches nothing but: the new database, point-filament/.env (created only if
# missing; git-ignored), and files under rustpos-app/migration/.
set -euo pipefail

ROOT="C:/Users/rakes/Desktop/rustpos"
PF="$ROOT/point-filament"
MIG="$ROOT/rustpos-app/migration"
OUT="$MIG/schema"
LOG="$MIG/logs"
PORT="${PORT:-3307}"
export DB_PORT="$PORT"
BIN="${BIN:-$MIG/tools/.bin/mysql8/mysql-8.0.46-winx64/bin}"
DB="${DB:-vellix_point_scratch}"
TAG="${TAG:-mysql8}"
case "$TAG" in *mariadb*) MARIADB_COMPAT="${MARIADB_COMPAT:-1}" ;; *) MARIADB_COMPAT="${MARIADB_COMPAT:-0}" ;; esac
export MARIADB_COMPAT
# Reproducible data: same clock, seeds and ids on every run and every engine.
export FREEZE_NOW="${FREEZE_NOW:-2026-12-23 09:00:00}" SEED="${SEED:-1}"
ART=(php "$MIG/tools/artisan.php" "$PF")
mkdir -p "$OUT" "$LOG"

# Windows mysql.exe ends lines with CRLF; strip the CR so values are usable.
sql()  { "$BIN/mysql.exe" -uroot -h127.0.0.1 -P"$PORT" "$@" | tr -d '\r'; }
dump() { "$BIN/mysqldump.exe" -uroot -h127.0.0.1 -P"$PORT" --skip-comments --skip-dump-date "$@"; }
step() { echo; echo "== $*"; }
fail() { echo "FAILED: $1"; [ -n "${2:-}" ] && tail -40 "$2"; exit "${3:-1}"; }

step "1/10 server reachable, MySQL 8 timestamp behaviour"
sql -N -e "SELECT VERSION();" || fail "cannot reach the database server on 127.0.0.1:$PORT"
# MySQL 8 defaults explicit_defaults_for_timestamp to ON; MariaDB 10.4 to OFF.
# OFF breaks the queued_sales migration and silently adds ON UPDATE
# CURRENT_TIMESTAMP to timestamp columns, so the dump would not match prod.
[ "$(sql -N -e 'SELECT @@explicit_defaults_for_timestamp;')" = "1" ] \
  || fail "explicit_defaults_for_timestamp is OFF. Start MariaDB with --explicit-defaults-for-timestamp=ON" "" 1

step "2/10 create database $DB (MARIADB_COMPAT=$MARIADB_COMPAT)"
if [ "${RESET:-0}" = "1" ]; then
  case "$DB" in *_scratch) sql -e "DROP DATABASE IF EXISTS \`$DB\`;"; echo "dropped $DB (RESET=1)" ;;
    *) fail "RESET=1 only drops databases whose name ends in _scratch" "" 2 ;; esac
fi
if sql -N -e "SHOW DATABASES LIKE '$DB';" | grep -q .; then
  fail "database $DB already exists. Pick another name with DB=... (this script never drops databases)" "" 2
fi
sql -e "CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

step "3/10 point-filament .env"
cd "$PF"
if [ ! -f .env ]; then
  cp .env.example .env
  sed -i "s/^DB_DATABASE=.*/DB_DATABASE=$DB/" .env
  php artisan key:generate --force --no-interaction >/dev/null
  echo "created .env (DB_DATABASE=$DB, fresh local APP_KEY)"
else
  grep -q "^DB_DATABASE=$DB\$" .env || fail ".env exists but DB_DATABASE is not $DB. Fix .env by hand or pass DB=<its value>" "" 3
  echo ".env already present, DB_DATABASE=$DB"
fi
"${ART[@]}" config:clear --no-interaction >/dev/null

step "4/10 migrate"
SEED_STAGE=1 "${ART[@]}" migrate --force --no-interaction >"$LOG/migrate.$TAG.log" 2>&1 || fail "migrate" "$LOG/migrate.$TAG.log" 4
echo "ran $(grep -c 'DONE' "$LOG/migrate.$TAG.log" || true) migrations"

step "5/10 foundation seed (DatabaseSeeder)"
SEED_STAGE=2 "${ART[@]}" db:seed --force --no-interaction >"$LOG/seed-foundation.$TAG.log" 2>&1 || fail "db:seed" "$LOG/seed-foundation.$TAG.log" 5
grep -E "DONE|FAIL" "$LOG/seed-foundation.$TAG.log" | sed 's/\.\{3,\}/ /' || true

step "6/10 schema dump (no data)"
dump --no-data --routines --triggers --events "$DB" | sed -E 's/ AUTO_INCREMENT=[0-9]+//' >"$OUT/shared-schema.$TAG.sql"

EPHEMERAL=(cache cache_locks sessions jobs job_batches failed_jobs)
IGNORE=(); for t in "${EPHEMERAL[@]}"; do IGNORE+=("--ignore-table=$DB.$t"); done

step "7/10 reference data dump (rows after the foundation seed)"
dump --no-create-info --complete-insert --skip-extended-insert --order-by-primary "${IGNORE[@]}" "$DB" >"$OUT/reference-data.$TAG.sql"

step "8/10 demo seeders (Demo\\*) inside tenant 'vellix'"
SEED_STAGE=3 php "$MIG/tools/seed-demo.php" "$PF" >"$LOG/seed-demo.$TAG.log" 2>&1 || fail "demo seeding" "$LOG/seed-demo.$TAG.log" 8
cat "$LOG/seed-demo.$TAG.log"

step "9/10 demo data dump (all rows)"
dump --no-create-info --complete-insert --skip-extended-insert --order-by-primary "${IGNORE[@]}" "$DB" >"$OUT/demo-data.$TAG.sql"

step "10/10 exact row counts per table"
COUNTS="$OUT/table-counts.$TAG.txt"
COUNT_SQL="$(sql -N -e "SET SESSION group_concat_max_len = 1000000;
  SELECT GROUP_CONCAT(CONCAT('SELECT ''', table_name, ''', COUNT(*) FROM \`', table_name, '\`')
         ORDER BY table_name SEPARATOR ' UNION ALL ')
  FROM information_schema.tables WHERE table_schema = '$DB' AND table_type = 'BASE TABLE';")"
sql -N "$DB" -e "$COUNT_SQL" >"$COUNTS"
echo "tables: $(wc -l <"$COUNTS")   non-empty: $(awk -F'\t' '$2>0' "$COUNTS" | wc -l)   total rows: $(awk -F'\t' '{s+=$2} END {print s}' "$COUNTS")"
ls -la "$OUT"
echo; echo "ALL STEPS OK"
