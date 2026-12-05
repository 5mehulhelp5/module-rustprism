# rustprism (Rust program)

Writes AVIF and WebP copies of JPEG and PNG pictures from a job list. The PHP module decides which
pictures and where the copies go; this program only converts.

## Use

```
rustprism convert [--threads N] [--max-source-pixels N] [--memory-budget BYTES] < jobs.json
rustprism --version
```

| Option | Default | Meaning |
|---|---|---|
| `--threads N` | every core | worker threads; a number above the cores this process may use is cut to them |
| `--max-source-pixels N` | 64,000,000 | an original with more pixels (width x height in its header) is refused; a value can lower the cap, not raise it |
| `--memory-budget BYTES` | 1,073,741,824 | what the originals decoded at the same time may take together |

One job is one copy:

```json
{"jobs": [{"source": "/abs/original.jpg", "target": "/abs/copies/original.jpg.avif", "format": "avif",
  "quality": 65, "alpha_quality": 65, "speed": 6, "min_saving_percent": 10}]}
```

| Field | Default | Meaning |
|---|---|---|
| `source`, `target` | required | absolute paths; the target folder must exist |
| `format` | required | `avif` or `webp` |
| `quality` | AVIF 65, WebP 80 | 1 to 100 |
| `alpha_quality` | AVIF: the quality; WebP: 100 | 1 to 100, for the alpha channel of a PNG that has one; at 100 a WebP stores it exactly |
| `speed` | 6 | AVIF only: 1 (slowest, smallest) to 10. A WebP is always written with the library's method 4 |
| `min_saving_percent` | 10 | 0 to 99: the copy is written only when it is at least this much smaller than the original file |

A copy has the size of its original. An AVIF is 8 bits deep and marked as sRGB; a WebP is lossy. A
PNG's alpha channel is kept in both, and left out when every pixel is opaque. Result on stdout, one
entry per job in input order:

```json
{"version": "0.2.0", "results": [{"source": "...", "target": "...", "status": "ok",
  "bytes_in": 60213, "bytes_out": 17480, "width": 700, "height": 525}]}
```

| `status` | File | Other fields |
|---|---|---|
| `ok` | written | `bytes_in` (the original file), `bytes_out` (the copy), `width` and `height` of the copy |
| `not_smaller` | not written; what was at the target stays | the same four |
| `refused` | not written | `reason` |
| `failed` | not written | `reason` |

Exit status 0 means the list was processed, 2 a usage error or an unreadable job list. A missing
field or a field of the wrong type makes the whole list unreadable.

Refused in an original: file types other than JPEG and PNG by their content (`unsupported_format`;
`already_modern_format` for a WebP or AVIF, whatever its name), palette PNGs, PNGs with a transparent
colour key or a bit depth other than 8, CMYK JPEGs, JPEGs that are not 8-bit baseline or progressive,
JPEGs stored as plain RGB, JPEGs without their end marker, `animated` (a PNG with more than one
frame), `orientation` (an Exif orientation other than upright: a browser turns the original and would
not turn the copy), `colour_profile` (see below), and originals with more pixels than the cap or a
file larger than the memory budget (`source_too_large`). Refused in a job: `unsupported_target_format`,
`quality_out_of_range`, `speed_out_of_range`, `min_saving_out_of_range`, `output_too_large` (a WebP
wider or higher than 16,383 pixels), `path_not_absolute` and `unknown_field:<name>`.

**Colours.** A copy carries no colour profile, so only sRGB originals are converted: no profile at
all, an embedded profile that is sRGB (a matrix profile whose three colorants are within 0.005 of
sRGB's and whose tone curves are within 0.004 of the sRGB curve at 0.2, 0.5 and 0.8, or a greyscale
profile with that curve), or a PNG that says so itself (its sRGB mark, or else a gamma of 0.45455
within 0.005 and, where named, the primaries of sRGB within 0.01). Any other profile is refused, not
converted: these pictures stay as they are.

**Writing.** A copy is written under a temporary name in the target folder,
`.<target name>.<process id>-<number>.tmp`, and then renamed, with mode 0664 less the umask. A link at
the target is replaced by the copy, never followed. A job that fails or is refused leaves no file, and
never stops the other jobs. A run that is killed can leave temporary files of that form; the caller
knows the process id and removes them.

**Threads and memory.** A job is read and encoded by one worker thread, and the encoders start no
threads of their own, so `--threads` is the number of processor cores in use. Encoding takes memory
on top of the decoded original.

**The same job gives the same bytes** on every run and with any number of threads.

### Measured defaults

The defaults were chosen on 25 public photographs (20 opaque, 5 with a transparent background), each
at 1200, 700 and 300 pixels wide, against quality-85 JPEGs of the opaque ones and PNGs of the
transparent ones. Size is the copy's bytes over the original's; the score is SSIMULACRA2 against
the original's pixels (higher is closer; about 70 is "high quality"); time is the encoding time in
the measuring tool.

| Setting | Originals | Size, median | Size, worst | Score, median | Score, lowest tenth | Score, worst | Time per megapixel, median |
|---|---|---|---|---|---|---|---|
| **WebP 80** (default) | 60 JPEG | 0.43 | 0.88 | 76.7 | 70.2 | 55.8 | 0.18 s |
| **AVIF 65, speed 6, 8-bit** (default) | 60 JPEG | 0.29 | 0.52 | 71.1 | 61.5 | 45.5 | 2.2 s |
| WebP 70 | 60 JPEG | 0.33 | 0.76 | 71.9 | 63.1 | 46.5 | 0.17 s |
| WebP 90 | 60 JPEG | 0.69 | 1.14 (4 not smaller) | 84.5 | 81.2 | 78.4 | 0.20 s |
| AVIF 55, speed 6, 10-bit | 60 JPEG | 0.22 | 0.41 | 66.1 | 51.2 | 34.6 | 1.8 s |
| AVIF 65, speed 6, 10-bit | 60 JPEG | 0.29 | 0.52 | 72.2 | 62.4 | 46.7 | 3.5 s |
| AVIF 65, speed 9, 10-bit | 60 JPEG | 0.30 | 0.50 | 70.5 | 60.0 | 44.3 | 1.6 s |
| AVIF 75, speed 6, 10-bit | 60 JPEG | 0.35 | 0.60 | 76.6 | 68.9 | 55.6 | 3.6 s |
| **WebP 80** (default) | 15 PNG with alpha | 0.21 | 0.48 | 86.0 | 76.2 | 74.0 | 0.33 s |
| **AVIF 65, speed 6, 8-bit** (default) | 15 PNG with alpha | 0.10 | 0.22 | 82.4 | 65.6 | 63.3 | 2.8 s |

At equal measured quality (WebP 70 against AVIF 65) the two are about the same size, and the AVIF
costs about ten times the processor time. Eight bits against ten at AVIF 65: the same size, a score
about 1 lower, and a third less time. The AVIF rows were measured with the alpha channel at the
colour quality, which is why that is the default. For 10,000 pictures on 2 threads the measured
times add up to about 21, 8 and 2 minutes as WebP at 1200, 700 and 300 pixels wide, and about 240,
85 and 21 minutes as AVIF.

### Benchmark

This program, release build, `--threads 2`, in a container held to 2 processor cores and 3 GB: 20
photographs up to 1,920 pixels wide (18 JPEG, 2 PNG with alpha; 68 megapixels and 9.6 MB together),
read, converted and written with the defaults: 6.0 s as WebP (5.2 MB written), 67 s as AVIF (3.0 MB
written).

With `--threads 1` and four cores free, four AVIF copies with alpha took 5.0 s on the clock and 4.9 s
of processor time: one core. Of 25 real photographs, one was refused (`colour_profile`: a wide-gamut
display profile); the four different embedded sRGB profiles among the others were accepted.

## Memory

The width and height are read from the file's header and weighed before anything is decoded, so a
small file that claims a huge picture costs nothing. A decoder that then finds another size than the
header gave stops before it takes memory for the pixels.

Decoding an original is counted as its file plus, per pixel, 3 bytes for a baseline JPEG, 9 for a
progressive JPEG (the library keeps its coefficients), 4 for a PNG and 6 for a PNG with an alpha
channel. Measured peaks for 24 million pixels: 71, 139, 70 and 93 MiB. Each of the originals decoded
at the same time may take the budget divided by the threads, so together they stay inside the budget.
An original that needs more than that share is converted after the others, alone; at the default cap
that is at most 576 MB for one progressive JPEG.

## Build and test

Everything runs in a capped container; nothing is installed on the host.

```
dev/cargo.sh test test                      # unit and end-to-end tests (the first build takes about ten minutes)
dev/cargo.sh test clippy --all-targets
dev/cargo.sh test fmt --check
dev/release.sh <out-dir>                    # rustprism-x86_64, rustprism-aarch64 and their .sha256
```

The release binaries are linked against glibc and need **glibc 2.34 or newer** on the host. The JPEG
library, the WebP library and the AVIF encoder are compiled into the binary; no other library is
needed at run time beyond libc, libm and libgcc_s. The binaries are about 4.6 MB (x86_64) and 3.3 MB
(aarch64). The dev image carries nasm for the x86 SIMD of the JPEG library and of the AVIF encoder.
