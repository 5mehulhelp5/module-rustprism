#!/bin/sh
# Release builds of the two binaries from this source and lock file, in the capped cargo container
# (dev/cargo.sh). Linked against glibc, not musl: musl's allocator is slow under many threads. The
# binaries need glibc 2.34 or newer on the host (the newest symbol version they import).
# Writes <out>/rustprism-x86_64 and <out>/rustprism-aarch64, each with a .sha256.
# usage: dev/release.sh <out-dir>
set -eu
[ $# -eq 1 ] || { echo "usage: dev/release.sh <out-dir>" >&2; exit 2; }
here=$(cd "$(dirname "$0")" && pwd)
out=$1
mkdir -p "$out"
out=$(cd "$out" && pwd)
for pair in x86_64:x86_64-unknown-linux-gnu aarch64:aarch64-unknown-linux-gnu; do
  arch=${pair%%:*}; triple=${pair#*:}
  "$here/cargo.sh" release build --release --locked --target "$triple" >&2
  cache=${RUSTPRISM_RS_CACHE:-$HOME/.cache/rustprism-rs}
  cp "$cache/target-release/$triple/release/rustprism" "$out/rustprism-$arch"
  (cd "$out" && sha256sum "rustprism-$arch" > "rustprism-$arch.sha256")
done
