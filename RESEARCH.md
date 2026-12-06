# Rustprism: what was investigated

What was considered, what was measured, what works and what does not. The README says how to use
the module; this file says why it looks the way it does. Numbers come from two places: a throwaway
Mage-OS 3.6 shop in production mode with a sample catalog, and one real shop with a custom theme, a
front cache and about 450,000 pictures (15.5 GB).

## The problem

1. Shop pictures are served as JPEG and PNG only. WebP and AVIF copies of the same pictures are
   much smaller.
2. A full `catalog:images:resize` is slow: PHP works on one core and decodes the original again
   for every size.

## Ideas, and what became of each

| Idea | Result | Kept? |
|---|---|---|
| Smaller copies made in a background job, next to the originals | WebP 31 % and AVIF 21 % of the original bytes on a sample catalog; 24 % (WebP) on the real shop | **Yes**, the core of the module |
| Offer the copies with `<picture>` and keep the original as the fallback | One cached page serves every browser; nothing to configure in the web server | **Yes** |
| Choose the format in the web server from the `Accept` header | Needs web server and cache changes on every installation, and a cache that varies by header | No |
| An image service in front of the web server | Same objection, plus a new service to run | No, not built |
| A database table that records every copy | The files already say everything: a copy with content, or an empty file meaning "tried, not worth it" | No: the files are the truth |
| Faster catalog resize in Rust (PHP decides, Rust draws) | 960 resized files from 40 originals: PHP 33.3 s on one core, a Rust prototype 6.9 s on one core and 1.4 s on eight | Parked: works as a prototype, not part of this module yet |
| AVIF for every resized size at resize time | 43.7 s for the same 960 files on eight cores | No: too slow to do in the request path, hence the background job |
| Rewrite pictures that scripts control (gallery, sliders bound to script) | A script that swaps `src` would fight the `<source>` elements | No: such pictures are left alone, and a small script removes the sources when `src` changes |
| `srcset` width ladder, lazy loading, priority for the first picture | Not built | Later, each needs its own proof |

## What was tested, and the result

**Nothing changes while it is off.** With every setting off, pages were identical to the module
being absent.

**Bytes saved.** Sample catalog: 31.7 MB → 9.8 MB as WebP, 6.4 MB as AVIF. Real shop: 15.2 GB of
originals → 3.8 GB of WebP copies; about 6,100 pictures kept only their original (the copy was not
at least 10 % smaller, or the picture is of a kind that is left alone). The first full pass took
about 55 minutes by cron on that shop.

**What a visitor downloads** (phone viewport, cold cache, WebP):

| Page | Sample shop | Real shop |
|---|---|---|
| Home | 126 → 62 KB | 1,314 → 720 KB |
| Category | 276 → 106 KB | 306 → 274 KB |
| Product | 123 KB, unchanged | 527 → 456 KB |
| Content page | 928 → 679 KB | not measured |

The product page of the sample shop did not change because its gallery is script-driven.

**Lighthouse score.** Unchanged on the real shop (26 with page output off and on, four runs per
state). Pictures were not what held that score down; scripts, stylesheets and fonts were. Smaller
pictures save transfer, they do not by themselves make a slow page fast.

**Browsers.** Chromium, Firefox and WebKit: no broken picture, layout and swatches unchanged, the
original shown when a copy is missing. Replacing a picture, deleting one and deleting the whole
copy folder were each handled.

**When the program is not usable.** Program missing, wrong checksum, `proc_open` disabled: pages
unchanged, no fatal error, the status command says why.

**Cost.** A run with nothing to do over 100,000 pictures takes about 5 s on one core. Rewriting a
page takes 3–7 ms on an uncached render and nothing on a cached one. See "What it costs" in the
README.

**Other code on the same pages.** The real shop runs another extension that lazy-loads pictures
and adds `srcset`; both worked together. The module survived several later deploys of unrelated
code without attention.

## What did not work, or not at first

| Finding | What happened | State |
|---|---|---|
| Palette PNGs, PNGs with named transparency, 16-bit and low-depth PNGs | The first version refused them, so many logos and icons got no copy | Converted since the first release |
| Flat logos and icons | The WebP is often not 10 % smaller | They keep their PNG; by design |
| AVIF speed | 257 s against 23 s for WebP on the same 1,326 pictures | WebP is the default; AVIF is a choice |
| Memory budget | The first budget counted decoding only. Measured: one 12-megapixel picture peaked at 337 MB for AVIF and 136 MB for WebP against 38 MB assumed, and more cores meant more work done one at a time | Since 0.2.1 each job is weighed by its format (about 32 bytes per pixel for AVIF, 13 for WebP, more with transparency) and admitted against the whole budget: a batch that peaked at 1.37 GiB peaks at 0.54 GiB |
| Freed memory kept per thread by the C library | A batch grew to 1.10 GiB where 0.71 GiB was in use | The program starts itself once more with a trim threshold set |
| Damaged JPEG check | It refused a healthy JPEG with bytes after its end and accepted a truncated one | Since 0.2.1 trailing bytes are fine and a decoder warning fails the picture |
| A job whose target is its source | Would have overwritten the original (the module never sends such a job) | Refused |
| A pipe or other special file as a source | Blocked the whole run | Refused without blocking |
| A lone picture stopped by the run's time limit | Was marked "not worth it" and not tried again until its original changed | Handed over again, no marker |
| WebKit in the test | Fetched each lazy copy twice | Open: not seen in other engines, real Safari not checked |
| A theme rule that targets a picture as a direct child | Loses its match when the picture is wrapped | Open: opt out with `data-rustprism-skip` |
| A folder protected only by a web server rule | Its copies under `media/rustprism/` are not protected by that rule | Documented: mirror the rule |

After the stricter checks of 0.2.1, the old and the new program were run over the same 1,500
pictures of the real shop: every picture got the same outcome.

## Not tested

- Real Safari, on a desktop or a phone.
- A Hyvä storefront, and Magento's application-server mode.
- The ARM build on a real shop (it is built and its tests pass).
- AVIF over a whole real shop (only WebP ran there).
- A JPEG cut exactly at a scan boundary is not detected as damaged.
- Pure-noise pictures can use more memory than their weight (AVIF by up to a quarter).
