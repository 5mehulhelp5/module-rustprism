# rustprism (Rust program)

Writes AVIF and WebP copies of JPEG and PNG pictures from a job list, and draws resized pictures from
another. The PHP module decides which pictures and where the files go; this program only converts
and draws.

## Use

```
rustprism convert [--threads N] [--max-source-pixels N] < jobs.json
rustprism draw [--threads N] [--max-source-pixels N] < jobs.json
rustprism --version
```

`draw` takes `{"jobs":[{"source":"/abs/original","sizes":[{"target":"/abs/file","width":240,
"height":300,"keep_aspect_ratio":true,"keep_frame":true,"keep_transparency":true,
"constrain_only":true,"background":[255,255,255],"quality":80}]}]}`, decodes each original once and
draws every size with the geometry and pixel rules of the framework's GD image adapter, in the
original's own file type (a progressive JPEG, an interlaced PNG). It answers one result per size in
input order, `ok`, `refused` or `failed`; a size that is not `ok` writes no file and is for the
caller's own image code. Refused on purpose: a watermark, a size without a width and a height, a
quality below 24, a PNG with a palette, a transparent colour or a depth other than eight bits, a JPEG
without its end marker, and an unknown field. `Test/golden/run.sh` compares its pictures with the
adapter's. The rest of this file is about `convert`.

| Option | Default | Meaning |
|---|---|---|
| `--threads N` | every core | worker threads; a number above the cores this process may use is cut to them |
| `--max-source-pixels N` | 64,000,000 | an original with more pixels (width x height in its header) is refused; a value can lower the cap, not raise it, and 0 is a usage error |

One job is one copy:

```json
{"jobs": [{"source": "/abs/original.jpg", "target": "/abs/copies/original.jpg.avif", "format": "avif",
  "quality": 65, "min_saving_percent": 10}]}
```

| Field | Default | Meaning |
|---|---|---|
| `source`, `target` | required | absolute paths; the source is a regular file, the target folder must exist, and the target is not the source |
| `format` | required | `avif` or `webp` |
| `quality` | AVIF 65, WebP 80 | 1 to 100 |
| `min_saving_percent` | 10 | 0 to 99: the copy is written only when it is at least this much smaller than the original file (the module asks for 0: every copy that is not larger) |

A copy has the size of its original. An AVIF is written at speed 6, 8 bits deep and marked as sRGB,
its alpha channel at the colour quality; a WebP is lossy (the library's method 4) and stores an alpha
channel exactly. Every kind of PNG is read and expanded to 8 bits of RGB or RGBA first: a palette
becomes its colours, transparency named for palette entries or for one colour becomes an alpha
channel, greyscale of 1, 2 or 4 bits is widened and 16 bits are reduced. An alpha channel is kept in
both formats, and left out when every pixel is opaque. Result on stdout, one
entry per job in input order:

```json
{"version": "0.2.1", "results": [{"source": "...", "target": "...", "status": "ok",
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

A `refused` picture or job is left alone on purpose and would be refused again; `failed` means the
copy was tried and not made. Every `reason`:

| `status` | `reason` | When |
|---|---|---|
| `refused` | `unknown_field:<name>` | the job has a field this program does not know |
| `refused` | `path_not_absolute` | `source` or `target` does not start with `/` |
| `refused` | `unsupported_target_format` | `format` is not `avif` or `webp` |
| `refused` | `quality_out_of_range`, `min_saving_out_of_range` | the value is outside its range |
| `refused` | `unsupported_format` | the original is not a JPEG or PNG by its content, whatever its name |
| `refused` | `already_modern_format` | the original is a WebP or AVIF, whatever its name |
| `refused` | `cmyk_jpeg` | a JPEG of four colour components |
| `refused` | `jpeg_not_exact` | a JPEG the decoder is not known to read faithfully: not 8-bit baseline or progressive (lossless, arithmetic coding, 12 bits), not one or three components, stored as plain RGB, or without a frame header |
| `refused` | `animated` | a PNG with more than one frame |
| `refused` | `orientation` | an Exif orientation other than upright: a browser turns the original and would not turn the copy |
| `refused` | `colour_profile` | colours that are not sRGB (see below) |
| `refused` | `source_too_large` | more pixels than the cap, or a file larger than 1 GiB |
| `refused` | `output_too_large` | a WebP would be wider or higher than 16,383 pixels, by the original's header |
| `failed` | `target_is_source` | writing the target would replace the original (see Writing) |
| `failed` | `read: <system error>`, `read: not a regular file`, `read: file changed while it was read` | the original cannot be opened or read, or is a folder, a pipe or a device |
| `failed` | `jpeg header unreadable`, `png header unreadable` | the file is cut off or damaged before its picture data |
| `failed` | `decode: jpeg damaged` | the JPEG library warned: picture data that is cut off, written over or out of order |
| `failed` | `decode: jpeg unreadable`, `decode: <decoder message>`, `decode: unexpected picture size`, `decode: unexpected pixel format` | the decoder gave up, or found another picture than the header describes |
| `failed` | `avif: <encoder message>`, `webp: <encoder message>`, `encode: no data` | the encoder gave up |
| `failed` | `write: <system error>` | the copy could not be written |
| `failed` | `internal error` | a fault in this program or a library, caught for this one job |

A JPEG is whole when the library decodes it without a warning. Bytes behind its end marker are not
read and do no harm; a file that was cut off fails, also when an end marker was put behind what is
left. An Exif block counts wherever a PNG carries it, also behind the picture data, and its
orientation entry counts as browsers read it: one short value.

**Colours.** A copy carries no colour profile, so only sRGB originals are converted: no profile at
all, an embedded profile that is sRGB (a matrix profile whose three colorants are within 0.005 of
sRGB's and whose tone curves are within 0.004 of the sRGB curve at 0.2, 0.5 and 0.8, or a greyscale
profile with that curve), or a PNG that says so itself (its sRGB mark, or else a gamma of 0.45455
within 0.005 and, where named, the primaries of sRGB within 0.01). Any other profile is refused, not
converted: these pictures stay as they are. So does a PNG that names its colour space by code points
(`cICP`) other than those of sRGB (1, 13, 0, full range), whatever else it carries.

**Writing.** A copy is written under a temporary name in the target folder,
`.<target name>.<process id>-<number>.tmp`, and then renamed, with mode 0664 less the umask. A link at
the target is replaced by the copy, never followed. A job that fails or is refused leaves no file, and
never stops the other jobs. A run that is killed can leave temporary files of that form; the caller
knows the process id and removes them. A copy is not synced to the disk: it can be made again from
its original.

A target that is the original is never written (`target_is_source`): the same folder entry by
another spelling or through a linked folder, the file a link at `source` leads to, or the original
under a second name (a hard link).

**Threads and memory.** A job is read and encoded by one worker thread, and the encoders start no
threads of their own, so `--threads` is the most processor cores in use. Fewer jobs run at the same
time when their memory would not fit the budget (see Memory).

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

The jobs running at the same time may take 1 GiB together (a fixed budget), whatever the number of
threads. Every job has a weight in bytes, known from the header of its original before anything is
decoded, and starts when its weight fits next to the jobs already running; until then its worker
thread waits. Jobs are let in in the order they ask. A job heavier than the whole budget starts when
no other is running and runs alone: with the default cap that is one AVIF of 64 million pixels,
which by the measurements below takes about 1.5 GB (2 GB with an alpha channel). Lower
`--max-source-pixels` where that is too much: 26 million pixels keep every job inside the budget.

The weight is the larger of two moments, because the file and the decoder's memory are let go before
the encoder starts:

| Moment | Counted, per pixel |
|---|---|
| decoding | the file, plus 3 bytes for a baseline JPEG, 9 for a progressive JPEG (the library keeps its coefficients), 4 for a PNG and 6 for a PNG with an alpha channel (9 and 12 for a 16-bit PNG, not measured) |
| encoding | the decoded pixels (3 bytes, 4 with an alpha channel), plus for an AVIF 29 bytes (36 with an alpha channel) and for a WebP 10 bytes (32 with an alpha channel) |

So a job weighs 32 bytes per pixel as AVIF and 13 as WebP (40 and 36 with an alpha channel), unless
its decoding weighs more.

Measured: the peak memory of the whole program (release build, x86_64) for one job on one thread,
less the 4 to 6 MB a run takes for a picture of a few pixels, in bytes per pixel. The drawn pictures
are colour gradients with a fine grain; their alpha channel is a disc with a grain of its own.

| Original | AVIF | WebP |
|---|---|---|
| photographs of 2.8 and 3.7 million pixels (JPEG) | 27.0, 25.6 | 9.9, 9.3 |
| photograph of 15 million pixels (JPEG) | 25.1 | 10.3 |
| drawn, 12 million pixels: baseline JPEG, progressive JPEG, PNG | 24.2, 24.9, 23.9 | 9.5, 9.6, 9.7 |
| drawn, 24 million pixels (baseline JPEG) | 23.5 | 9.6 |
| drawn, 0.25 and 1 million pixels (baseline JPEG) | 30.0, 28.7 | 8.9, 9.4 |
| drawn with alpha, 0.25, 1 and 12 million pixels (PNG) | 37.9, 36.7, 30.4 | 32.6, 33.4, 30.9 |
| pure noise, 12 million pixels: JPEG, PNG with alpha | 39.4, 44.4 | 24.3, 40.8 |

The weights cover every row but the last: a picture of pure noise, which no photograph comes near,
takes up to a quarter more than its AVIF weight and up to twice its WebP weight.

Whole runs on four threads, peak memory with the budget of 1 GiB: twelve AVIF jobs from the
photograph of 15 million pixels (two fit at a time) peak at 0.70 GiB; three AVIF jobs of 24 million
pixels (one at a time) at 0.54 GiB; four WebP jobs of 12 million pixels with alpha (two at a time)
at 0.69 GiB.

**The allocator.** The C library keeps the freed memory of each thread for that thread, so idle
worker threads would hold what their last jobs took: the twelve jobs above then peak at 1.10 GiB. A
run therefore starts itself a second time, in the same process, with `MALLOC_TRIM_THRESHOLD_=131072`
in its environment, which makes the library give large blocks back when they are freed. A caller
that sets `MALLOC_TRIM_THRESHOLD_` itself is not overruled.

The width and height are read from the file's header and weighed before anything is decoded, so a
small file that claims a huge picture costs nothing. A file is weighed by its length before it is
read. A decoder that then finds another size than the header gave stops before it takes memory for
the pixels.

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
needed at run time beyond libc, libm and libgcc_s. The binaries are about 3.7 MB (x86_64) and 2.8 MB
(aarch64). The dev image carries nasm for the x86 SIMD of the JPEG library and of the AVIF encoder.
