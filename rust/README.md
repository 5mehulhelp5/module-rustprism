# rustprism (Rust program)

Draws resized pictures from a job list with the geometry and pixel rules of the framework's GD image
adapter. The PHP module decides what to draw and where; this program only draws.

## Use

```
rustprism [--threads N] [--max-source-pixels N] [--memory-budget BYTES] < jobs.json
rustprism --version
```

| Option | Default | Meaning |
|---|---|---|
| `--threads N` | every core | worker threads; a number above the cores this process may use is cut to them |
| `--max-source-pixels N` | 64,000,000 | an original with more pixels (width x height in its header) is refused; a value can lower the cap, not raise it |
| `--memory-budget BYTES` | 1,073,741,824 | what the originals decoded at the same time may take together |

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

Each original is decoded once. A file is written under a temporary name in the target folder,
`.<target name>.<process id>-<number>.tmp`, and then renamed, with mode 0664 less the umask. Target
folders must exist. A run that is killed can leave temporary files of that form; the caller knows the
process id and removes them.

Refused: a watermark, a size without both width and height, an unknown rule, a relative path, JPEG
quality outside 24 to 100 (0 or none means 75), file types other than JPEG and PNG, palette PNGs, PNGs
with a transparent colour key or a bit depth other than 8, CMYK JPEGs, JPEGs that are not 8-bit baseline
or progressive, JPEGs stored as plain RGB, JPEGs without their end marker, originals with more pixels
than the cap or a file larger than the memory budget (`source_too_large`), and outputs larger than
65,535 pixels a side or 64 million pixels.

## Memory

The width and height are read from the file's header and weighed before anything is decoded, so a
small file that claims a huge picture costs nothing. A decoder that then finds another size than the
header gave stops before it takes memory for the pixels.

Decoding an original is counted as its file plus, per pixel, 3 bytes for a baseline JPEG, 9 for a
progressive JPEG (the library keeps its coefficients), 4 for a PNG and 6 for a PNG with an alpha
channel. Measured peaks for 24 million pixels: 71, 139, 70 and 93 MiB. Originals are decoded as many
at a time as there are threads, and the sizes of those are drawn before the next ones are decoded.
Each of them may take the budget divided by the threads, so together they stay inside the budget. An
original that needs more than that share is decoded after the others, alone; at the default cap that
is at most 576 MB for one progressive JPEG. Drawing takes memory per size on top (the scaled picture,
the frame and the encoded file), bounded by the output limit above.

## Build and test

Everything runs in a capped container; nothing is installed on the host.

```
dev/cargo.sh test test                      # unit and end-to-end tests
dev/cargo.sh test clippy --all-targets
dev/cargo.sh test fmt --check
dev/release.sh <out-dir>                    # rustprism-x86_64, rustprism-aarch64 and their .sha256
GOLDEN_PHP_IMAGE=<image> ../Test/golden/run.sh   # comparison against the real adapter
```

The comparison's limits are written down in `Test/golden/compare.php`. One of them is literal: every
frame pixel outside the picture area equal after decoding. Three JPEG cases do not meet it, and the
cause is known. Before encoding the two frames are equal outside the picture, and inside it some
scaled pixels differ by one level (rounding). The JPEG encoder gives the same pixels as the adapter's
for the same input, and it works in blocks of 8 and 16 pixels: where a block lies across the picture's
edge, a one-level difference inside the picture changes that block's frame pixels too, by up to 4
levels within 9 pixels in these cases. No encoder or decoder setting is involved; only scaling that
rounds exactly as the adapter's does would remove it.

The release binaries are linked against glibc and need **glibc 2.34 or newer** on the host. The JPEG
library is compiled into the binary, and PNG data is packed by a Rust implementation of the zlib
library's deflate, which gives the file sizes of the adapter's PNG encoder; no other library is needed at run time beyond libc, libm and
libgcc_s. The dev image carries nasm for the JPEG library's x86 SIMD.
