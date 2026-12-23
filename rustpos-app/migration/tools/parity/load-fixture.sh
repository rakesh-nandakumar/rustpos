#!/usr/bin/env bash
# Loads a frozen parity fixture into its own database, dropping it first.
# Usage: bash load-fixture.sh [fixture-name]      (default: demo)
#   PARITY_DB=name  target database (default vellix_point_parity; must end in _parity)
#   COPIES=n        also load n-1 numbered copies (vellix_point_2_parity, ...) so
#                   run-php.php can run n scenarios at once (default 4)
#   BIN=dir         folder with mysql.exe (default the private MySQL 8, tools/mysql8.sh)
set -euo pipefail
NAME="${1:-demo}"
PORT="${PORT:-3307}"
export DB_PORT="$PORT"
BIN="${BIN:-$(cd "$(dirname "$0")/.." && pwd)/.bin/mysql8/mysql-8.0.46-winx64/bin}"
DIR="$(cd "$(dirname "$0")/../../parity/fixtures/$NAME" && pwd)"
FIRST="${PARITY_DB:-vellix_point_parity}"
case "$FIRST" in *_parity) ;; *) echo "refusing: PARITY_DB must end in _parity"; exit 2 ;; esac
sql() { "$BIN/mysql.exe" -uroot -h127.0.0.1 -P"$PORT" "$@" | tr -d '\r'; }
(cd "$DIR" && sha256sum -c --quiet SHA256SUMS) || { echo "fixture $NAME does not match SHA256SUMS"; exit 3; }

load() {
  local db="$1"
  sql -e "DROP DATABASE IF EXISTS \`$db\`; CREATE DATABASE \`$db\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
  sql "$db" <"$DIR/schema.sql"
  sql "$db" <"$DIR/data.sql"
  echo "loaded fixture '$NAME' into $db: $(sql -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$db'") tables"
}
pids=()
load "$FIRST" & pids+=($!)
for ((n = 2; n <= ${COPIES:-4}; n++)); do load "${FIRST%_parity}_${n}_parity" & pids+=($!); done
status=0
for pid in "${pids[@]}"; do wait "$pid" || status=1; done
exit $status
