#!/usr/bin/env bash
# Makes a standalone binary (plan P6.3, docs/build/binary.md): micro.sfx with an application's phar appended and
# raphp.ini baked in. The result runs with no PHP installed.
#
#   RAPHP_PHP_BUILD_DIR=/the/php/build/dir bash build/binary/build.sh dist/hello-gui.phar dist/hello-gui
#
# RAPHP_PHP_BUILD_DIR  the work directory of build/php/build.sh: its spc and buildroot/bin/micro.sfx are used
# RAPHP_MICRO          another micro.sfx (default: $RAPHP_PHP_BUILD_DIR/buildroot/bin/micro.sfx)
# RAPHP_SPC            another spc (default: $RAPHP_PHP_BUILD_DIR/spc), checked against build/php/spc.sha256
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
phar="${1:?usage: build.sh <app.phar> <output binary>}"
output="${2:?usage: build.sh <app.phar> <output binary>}"
work="${RAPHP_PHP_BUILD_DIR:?set RAPHP_PHP_BUILD_DIR to the PHP build directory (build/php/build.sh)}"
micro="${RAPHP_MICRO:-$work/buildroot/bin/micro.sfx}"
spc="${RAPHP_SPC:-$work/spc}"

[ -f "$phar" ] || { echo "no phar at $phar (bash build/phar/build.sh makes one)" >&2; exit 2; }
[ -f "$micro" ] || { echo "no micro.sfx at $micro" >&2; exit 2; }
expected="$(cut -d' ' -f1 "$root/build/php/spc.sha256")"
[ "$(sha256sum "$spc" | cut -d' ' -f1)" = "$expected" ] || { echo "spc at $spc is not the pinned one" >&2; exit 2; }
chmod +x "$spc"

"$spc" micro:combine "$phar" --with-micro="$micro" --with-ini-file="$root/build/binary/raphp.ini" --output="$output" --no-interaction --no-motd --quiet
chmod +x "$output" 2>/dev/null || true
echo "$output: $(stat -c %s "$output") bytes, needs $(objdump -T "$micro" | grep -o 'GLIBC_[0-9.]*' | sort -uV | tail -1) (micro.sfx)"
