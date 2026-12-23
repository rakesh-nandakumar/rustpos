#!/usr/bin/env bash
# A private MySQL 8 for tests, on 127.0.0.1:3307. It's a portable copy in tools/.bin (not
# committed) and touches nothing else on the computer: not XAMPP, no Windows service.
#
#   bash mysql8.sh start    downloads it the first time, then starts it (user root, no password)
#   bash mysql8.sh stop
set -euo pipefail
VERSION=8.0.46
MD5=003f527d5df61b663ff191038cd676bd
HERE="$(cd "$(dirname "$0")" && pwd)/.bin"
HOME8="$HERE/mysql8/mysql-$VERSION-winx64"
DATA="$HERE/mysql8/data"
PORT=3307
case "${1:-}" in
  start)
    if [ ! -x "$HOME8/bin/mysqld.exe" ]; then
      ZIP="$HERE/mysql-$VERSION-winx64.zip"
      mkdir -p "$HERE/mysql8"
      [ -f "$ZIP" ] || curl -sSL --retry 3 -o "$ZIP" "https://cdn.mysql.com/Downloads/MySQL-8.0/mysql-$VERSION-winx64.zip"
      echo "$MD5 *$ZIP" | md5sum -c --quiet
      (cd "$HERE/mysql8" && powershell -NoProfile -Command "Add-Type -A System.IO.Compression.FileSystem; [IO.Compression.ZipFile]::ExtractToDirectory('$(cygpath -w "$ZIP")', '$(cygpath -w "$HERE/mysql8")')")
    fi
    WIN="$(cygpath -m "$HOME8")"; WINDATA="$(cygpath -m "$DATA")"
    [ -d "$DATA/mysql" ] || "$HOME8/bin/mysqld.exe" --no-defaults --initialize-insecure --basedir="$WIN" --datadir="$WINDATA" --console
    if ! "$HOME8/bin/mysqladmin.exe" -uroot -h127.0.0.1 -P$PORT ping >/dev/null 2>&1; then
      # Test data is disposable, so writes aren't flushed one by one. Small buffers: memory is short.
      "$HOME8/bin/mysqld.exe" --no-defaults --basedir="$WIN" --datadir="$WINDATA" --port=$PORT --bind-address=127.0.0.1 --mysqlx=OFF \
        --innodb-buffer-pool-size=192M --innodb-flush-log-at-trx-commit=0 --sync-binlog=0 --skip-log-bin --innodb-doublewrite=0 \
        --performance-schema=OFF --max-connections=60 --innodb-lock-wait-timeout=20 >"$HERE/mysql8/server.log" 2>&1 &
      for _ in $(seq 60); do "$HOME8/bin/mysqladmin.exe" -uroot -h127.0.0.1 -P$PORT ping >/dev/null 2>&1 && break; sleep 0.5; done
    fi
    "$HOME8/bin/mysql.exe" -uroot -h127.0.0.1 -P$PORT -N -e "SELECT CONCAT('MySQL ', VERSION(), ' is ready on 127.0.0.1:$PORT')"
    ;;
  stop) "$HOME8/bin/mysqladmin.exe" -uroot -h127.0.0.1 -P$PORT shutdown && echo stopped ;;
  *) echo "Usage: bash mysql8.sh start|stop"; exit 64 ;;
esac
