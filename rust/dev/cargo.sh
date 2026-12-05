#!/bin/sh
# Run cargo in a throwaway container with capped CPU/memory so it cannot starve the host.
# usage: dev/cargo.sh <target-dir-name> <cargo args...>; caches in $RUSTPRISM_RS_CACHE (~/.cache/rustprism-rs).
set -eu
T=$1; shift
here=$(cd "$(dirname "$0")/.." && pwd)
C=${RUSTPRISM_RS_CACHE:-$HOME/.cache/rustprism-rs}
mkdir -p "$C/cargo-home" "$C/target-$T"
# Toolchain image, built from dev/Dockerfile.dev.
dev_dir="$here/dev"
# RUSTPRISM_IMAGE overrides the image; the default is built if missing.
img=${RUSTPRISM_IMAGE:-rustprism-rs-dev:1.99}
[ "$img" != rustprism-rs-dev:1.99 ] || docker image inspect rustprism-rs-dev:1.99 >/dev/null 2>&1 || docker build -q -t rustprism-rs-dev:1.99 -f "$dev_dir/Dockerfile.dev" "$dev_dir" >&2
exec docker run --rm --user "$(id -u):$(id -g)" --cpus=2 --memory=3g --label rustprism-rs-build=1 \
  -e CARGO_HOME=/cargo -e CARGO_TARGET_DIR=/target -e HOME=/tmp -e TMPDIR=/var/tmp \
  -e CARGO_TARGET_AARCH64_UNKNOWN_LINUX_GNU_LINKER=aarch64-linux-gnu-gcc \
  -v "$C/cargo-home:/cargo" -v "$C/target-$T:/target" -v "$here:/src" -w /src \
  "$img" cargo "$@"
