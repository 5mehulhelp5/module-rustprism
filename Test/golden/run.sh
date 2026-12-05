#!/bin/sh
# Golden comparison: the same originals and rules drawn by the framework's GD image adapter and by the
# Rust program, compared against the limits in compare.php. Everything runs in capped containers.
#
# usage: Test/golden/run.sh             build, draw both sides, compare, print timings
#        Test/golden/run.sh --filters   compare every resampling filter of the Rust side (summary lines)
#
# Needs docker, curl and sha256sum, and GOLDEN_PHP_IMAGE: a PHP 8 CLI image with the gd and imagick
# extensions. The framework source and the photographs are fetched into .work/ (git-ignored) and
# checked against the checksums below; nothing fetched is committed.
set -eu
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../.." && pwd)
work="$here/.work"
php_image=${GOLDEN_PHP_IMAGE:?set GOLDEN_PHP_IMAGE to a PHP CLI image with the gd and imagick extensions}
mode=${1:-compare}

fetch() { # <url> <file> <sha256>
  if [ ! -f "$2" ] || ! echo "$3  $2" | sha256sum -c --status; then
    curl -fsSL --max-time 120 -A golden-harness -o "$2" "$1"
    echo "$3  $2" | sha256sum -c --status || { echo "checksum mismatch: $2" >&2; exit 1; }
  fi
}

mkdir -p "$work/core" "$work/photos" "$work/bin"
rm -rf "$work/src" "$work/out"

# The public framework source at the 3.6.0 tag: only the three adapter files are loaded.
core_url=https://raw.githubusercontent.com/mage-os/mageos-magento2/7399b6dc96ba9011c47bc512fda8bbab2dd1c2c4/lib/internal/Magento/Framework/Image/Adapter
fetch "$core_url/AdapterInterface.php" "$work/core/AdapterInterface.php" 6c646f4f9f636e91a2081edee159ed21511c5fcf494e017935ac6647010b6ce2
fetch "$core_url/AbstractAdapter.php" "$work/core/AbstractAdapter.php" 2e2ea3dfb8b010f2a86c78b889265d86e2350f3ad25e2adcb6d949324851698a
fetch "$core_url/Gd2.php" "$work/core/Gd2.php" dc2e628f57acd4d073c9387130a2da64360b787c2aab72753d31152e42228060

# Public-domain photographs (NASA image library).
photo_url=https://images-assets.nasa.gov/image
fetch "$photo_url/as11-40-5874/as11-40-5874~orig.jpg" "$work/photos/as11-40-5874.jpg" 9c93e64991da8c71352e8290f4faa57f1239bd87d74f956a8489a93d7201c8bb
fetch "$photo_url/PIA00342/PIA00342~orig.jpg" "$work/photos/PIA00342.jpg" 9215852f0c7b55ce421776791ffbfbb4b9eae995cbf4172bce9363a75c1481a1
fetch "$photo_url/PIA12235/PIA12235~orig.jpg" "$work/photos/PIA12235.jpg" d7bf7a42b5c602c6a0e9ca4629a300a090fd2aa1ada997e526b7c27fc2df422b

"$root/rust/dev/cargo.sh" release build --release --locked >&2
cp "${RUSTPRISM_RS_CACHE:-$HOME/.cache/rustprism-rs}/target-release/release/rustprism" "$work/bin/rustprism"

# Both sides see the work folder at the same path, so one set of job lists serves both.
in_php() {
  docker run --rm --user "$(id -u):$(id -g)" --cpus=2 --memory=3g --label rustprism-golden=1 \
    -v "$here:/golden:ro" -v "$work:$work" "$php_image" "$@"
}
php="php -d memory_limit=2G -d display_errors=stderr"

in_php $php /golden/cases.php "$work"
in_php $php /golden/core.php "$work/core" draw "$work/jobs-gd.json" > "$work/gd.json"
gd_seconds=$(sed -n 's/^{"seconds":\([0-9.]*\),.*/\1/p' "$work/gd.json")

draw_rust() { # <threads> <filter>: prints the wall time in seconds
  rm -rf "$work/out/rust"; mkdir -p "$work/out/rust"
  in_php sh -c 'start=$(date +%s%N); "$1/bin/rustprism" --threads "$2" --filter "$3" < "$1/jobs-rust.json" > "$1/rust.json"; end=$(date +%s%N); echo $(( (end - start) / 1000000 ))' sh "$work" "$1" "$2" \
    | awk '{ printf "%.3f\n", $1 / 1000 }'
}

if [ "$mode" = --filters ]; then
  for filter in nearest box bilinear hamming catmull-rom mitchell gaussian lanczos3; do
    draw_rust 2 "$filter" >/dev/null
    printf '%-12s ' "$filter"
    in_php $php /golden/compare.php "$work/gd.json" "$work/rust.json" --summary || true
  done
  exit 0
fi

default_filter=$(sed -n 's/^pub const DEFAULT_FILTER: &str = "\(.*\)";$/\1/p' "$root/rust/src/draw.rs")
rust_one=$(draw_rust 1 "$default_filter")
rust_two=$(draw_rust 2 "$default_filter")
status=0
in_php $php /golden/compare.php "$work/gd.json" "$work/rust.json" || status=$?
echo "timing, same job list in the same capped container: core GD $gd_seconds s; Rust $rust_one s on one thread, $rust_two s on two"
exit $status
