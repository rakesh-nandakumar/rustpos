#!/usr/bin/env bash
# Downloads the official PCOV and Xdebug builds for PHP 8.2 TS VS16 x64 (XAMPP)
# into tools/.bin (git-ignored). They are loaded per run by parity/run-php.php;
# php.ini is never changed.
set -euo pipefail
cd "$(dirname "$0")"
mkdir -p .bin
get() { # <url> <file> <sha256>
  [ -f ".bin/$2" ] || curl -sS -L --fail --max-time 120 -o ".bin/$2" "$1/$2"
  echo "$3 *.bin/$2" | sha256sum -c -
}
# xdebug.org publishes this checksum; PECL publishes none for its Windows
# builds, so the PCOV one is the value seen on first download (2026-12-23).
get https://xdebug.org/files php_xdebug-3.5.3-8.2-ts-vs16-x86_64.dll 56a62ebd342a143ced245f30de375f5b907ba50efaacf42801a5dd280006e127
get https://downloads.php.net/~windows/pecl/releases/pcov/1.0.12 php_pcov-1.0.12-8.2-ts-vs16-x64.zip 0c2fd30246cfc01d6386e0cf317405285c9c7c28a5351dc19c5154cb09402c6c
unzip -o -q .bin/php_pcov-1.0.12-8.2-ts-vs16-x64.zip php_pcov.dll -d .bin
cp .bin/php_xdebug-3.5.3-8.2-ts-vs16-x86_64.dll .bin/php_xdebug.dll
echo "ready: tools/.bin/php_pcov.dll, tools/.bin/php_xdebug.dll"
