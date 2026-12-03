#!/usr/bin/env bash
# The reproducible PHP build of Raphp (plan P6.1, docs/build/php.md): `php` and `micro.sfx`, glibc-dynamic, for the
# glibc floor 2.17, with exactly the extensions Raphp needs. Run it through bash (the project disk may not let files
# be executed):
#
#   RAPHP_PHP_BUILD_DIR=/some/exec/dir bash build/php/build.sh
#
# RAPHP_PHP_BUILD_DIR  where spc works: its downloads, sources, tools and output. It must be on a filesystem that can
#                      execute programs (not the NTFS project disk). Kept between runs: a rebuild reuses the
#                      downloads and the tools (Zig, pkg-config) and only compiles again.
# RAPHP_SPC            the static-php-cli binary (default: $RAPHP_PHP_BUILD_DIR/spc), checked against spc.sha256.
#
# Never runs `spc doctor` (it may try sudo, F10). Output: $RAPHP_PHP_BUILD_DIR/buildroot/bin/{php,micro.sfx}, and
# the highest GLIBC symbol version each needs, printed at the end.
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
work="${RAPHP_PHP_BUILD_DIR:?set RAPHP_PHP_BUILD_DIR to a directory on a filesystem that can run programs}"
spc="${RAPHP_SPC:-$work/spc}"

# The pinned recipe. Change these and the checksum together, and record why in docs/build/php.md.
export SPC_TARGET="native-native-gnu.2.17"   # glibc-dynamic, symbols no newer than glibc 2.17 (D21)
PHP_VERSION="8.5"
EXTENSIONS="ffi,pcntl,posix,sockets,mbstring,openssl,zlib,sodium,phar,ctype,filter"   # ctype, filter: F84

mkdir -p "$work"
probe="$work/.raphp-exec-probe"
printf '#!/bin/sh\nexit 0\n' > "$probe"
chmod +x "$probe"
if ! "$probe" 2>/dev/null; then
    echo "RAPHP_PHP_BUILD_DIR=$work cannot run programs (a noexec or NTFS mount?); choose another directory" >&2
    exit 2
fi
rm -f "$probe"

if [ ! -f "$spc" ]; then
    echo "no static-php-cli binary at $spc (copy the pinned one there, or set RAPHP_SPC)" >&2
    exit 2
fi
expected="$(cut -d' ' -f1 "$here/spc.sha256")"
actual="$(sha256sum "$spc" | cut -d' ' -f1)"
if [ "$expected" != "$actual" ]; then
    echo "static-php-cli at $spc is not the pinned one (sha256 $actual, expected $expected)" >&2
    exit 2
fi
chmod +x "$spc"

cd "$work"
# Tools copied from another disk (or a cache restored from an archive) may have lost their execute bits; spc's Zig
# wrappers (zig-cc and the rest) then fail with "C compiler cannot create executables" (found in P6.1).
chmod +x pkgroot/*/zig/zig pkgroot/*/zig/zig-* pkgroot/*/bin/* 2>/dev/null || true
# And the previous build's output: spc copies the new php and micro.sfx onto them, and `cp` onto an existing file keeps
# that file's mode, so a non-executable old php fails spc's sanity check (found in the F84 rebuild).
chmod +x buildroot/bin/* 2>/dev/null || true
# The same for the unpacked sources' scripts (php-src's buildconf, the libraries' configure): every file there that
# starts with "#!" and has lost its execute bit gets it back (found when the F84 rebuild began from a copied directory).
if [ -d source ]; then
    while IFS= read -r -d '' file; do
        if [ "$(head -c 2 "$file" | tr -d '\0')" = '#!' ]; then chmod +x "$file"; fi   # an if: a false test must not end the script (set -e)
    done < <(find source -type f ! -perm -u+x -size -1024k -print0)
fi
started=$(date +%s)
echo "== $(date -u +%T) download (only what is not cached) =="
"$spc" download --for-extensions="$EXTENSIONS" --with-php="$PHP_VERSION" --no-interaction
echo "== $(date -u +%T) build =="
"$spc" build "$EXTENSIONS" --build-micro --build-cli --no-interaction
echo "== $(date -u +%T) done in $(( $(date +%s) - started )) s =="

for binary in buildroot/bin/php buildroot/bin/micro.sfx; do
    floor="$(objdump -T "$binary" | grep -o 'GLIBC_[0-9.]*' | sort -uV | tail -1)"
    echo "$binary: $(stat -c %s "$binary") bytes, needs ${floor:-no versioned glibc symbol}"
done
