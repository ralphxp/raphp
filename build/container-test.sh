#!/usr/bin/env bash
# The clean-container test of a standalone binary (plan P6.7, docs/build/containers.md): in each image, with no PHP,
# no project files and no network, the binary's libraries resolve (ldd), and the application starts its master and
# its worker and completes a scan of a folder of the image (`--headless --scan-once`).
#
#   bash build/container-test.sh /dir/with/hello-gui docker.io/library/debian:bookworm-slim docker.io/library/centos:7
set -euo pipefail

dir="$(cd "${1:?usage: container-test.sh <dir holding the binary> <image>...}" && pwd)"
shift
[ -x "$dir/hello-gui" ] || { echo "no executable $dir/hello-gui" >&2; exit 2; }
failed=0

# A private copy to mount: the ",z" label then changes only this copy, never the folder given (P8.4).
copy="$(mktemp -d)"
trap 'rm -rf "$copy"' EXIT
cp "$dir/hello-gui" "$copy/hello-gui"

for image in "$@"; do
    echo "################ $image"
    if podman run --rm --network=none --volume "$copy:/app:ro,z" "$image" sh -c '
        set -e
        echo "== system"
        head -n 1 /etc/os-release 2>/dev/null || cat /etc/redhat-release
        ldd --version 2>&1 | head -n 1
        if command -v php >/dev/null 2>&1; then echo "php is installed: not a clean image"; exit 3; fi
        echo "no php on this system"
        echo "== ldd"
        ldd /app/hello-gui
        if ldd /app/hello-gui | grep -q "not found"; then echo "a library is missing"; exit 4; fi
        echo "== run: a scan of /usr/share, through the screen and the worker"
        cd /tmp
        HOME=/tmp /app/hello-gui --headless --scan-once --path=/usr/share 2>/tmp/log
        code=$?
        grep -E "the shim is loaded|worker event.*(ready|exited)|ERROR|CRITICAL" /tmp/log | cut -c1-160 || true
        echo "exit $code"
        exit $code
    '; then
        echo "== $image: PASS"
    else
        echo "== $image: FAIL"
        failed=1
    fi
done

exit $failed
