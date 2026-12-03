#!/usr/bin/env bash
# Packs examples/hello-gui into dist/hello-gui.phar (plan P6.2): now a shortcut for the build command (P6.6).
#
#   bash build/phar/build.sh    ->  dist/hello-gui.phar (the portable shim inside, if built; RAPHP_EMBED_SHIM as there)
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
exec bash "$root/build/raphp-build.sh" --app=examples/hello-gui --layout=phar --out="$root/dist"
