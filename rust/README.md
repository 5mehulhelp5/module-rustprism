# rustprism (Rust program)

Draws resized pictures from a job list with the geometry and pixel rules of the framework's GD image
adapter. The PHP module decides what to draw and where; this program only draws.

## Use

```
rustprism [--threads N] < jobs.json
rustprism --version
```

Job list on stdin:

```json
{"jobs": [{"source": "/abs/original.jpg", "sizes": [{
  "target": "/abs/cache/file.jpg", "width": 240, "height": 300,
  "keep_aspect_ratio": true, "keep_frame": true, "keep_transparency": true, "constrain_only": true,
  "background": [255, 255, 255], "quality": 80}]}]}
```

Result on stdout, one entry per size in input order:

```json
{"version": "0.1.0", "results": [{"source": "...", "target": "...", "status": "ok"}]}
```

`status` is `ok`, `refused` (not drawn on purpose, with a `reason`) or `failed` (tried and not written,
with a `reason`). A refused or failed size writes no file; the caller draws it with its own image code.
Exit status 0 means the list was processed, 2 a usage error or an unreadable job list.

Each original is decoded once. A file is written under a temporary name in the target folder and then
renamed, with mode 0664 less the umask. Target folders must exist.

Refused: a watermark, a size without both width and height, an unknown rule, a relative path, JPEG
quality outside 24 to 100 (0 or none means 75), file types other than JPEG and PNG, palette PNGs, PNGs
with a transparent colour key or a bit depth other than 8, CMYK JPEGs, JPEGs that are not 8-bit baseline
or progressive, JPEGs stored as plain RGB, JPEGs without their end marker, and outputs larger than
65,535 pixels a side or 64 million pixels.

## Build and test

Everything runs in a capped container; nothing is installed on the host.

```
dev/cargo.sh test test                      # unit and end-to-end tests
dev/cargo.sh test clippy --all-targets
dev/cargo.sh test fmt --check
dev/release.sh <out-dir>                    # rustprism-x86_64, rustprism-aarch64 and their .sha256
GOLDEN_PHP_IMAGE=<image> ../Test/golden/run.sh   # comparison against the real adapter
```

The release binaries are linked against glibc and need **glibc 2.34 or newer** on the host. The JPEG
library is compiled into the binary; no other library is needed at run time beyond libc, libm and
libgcc_s. The dev image carries nasm for the JPEG library's x86 SIMD.
