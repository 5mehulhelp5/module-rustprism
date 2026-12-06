# Rustprism

Smaller WebP and AVIF copies of the pictures of a Magento 2 or Mage-OS shop, and storefront pages that
offer them. A background job writes the copies with a small Rust program; pages name a copy next to
its original, which stays the fallback. Everything is off after installation.

Requires Magento 2.4.8 to 2.4.9 or Mage-OS 3.5 to 4.x (the framework package `magento/framework`
103.0.8 or a later 103 release, which is what `composer.json` asks for), a PHP version that release
supports (the module's own code runs on PHP 8.1 to 8.5), and a Linux host on x86_64 or aarch64 with
glibc 2.34 or newer. Media files must be plain files on the local disk.

The module adds no database table, no observer and no preference. It has one plugin (on the page
result of the storefront), one cron job in a group of its own, two commands and five settings.

## How it works

| Part | What it does |
|---|---|
| `Model/Copy/Locator.php` | from a picture's URL to its media path, and the path, URL and state of its copy |
| `Model/Copy/Walker.php` | walks the media directory for pictures, and the copy folder for what is left of removed originals |
| `Model/Copy/Converter.php` | hands a few pictures to the program and leaves a copy or a marker for each |
| `Model/Copy/Run.php` | one run: lock, time budget, the place the next run goes on from |
| `Cron/Convert.php` | the background job: every five minutes, with a budget of four minutes |
| `Plugin/RewritePictures.php`, `Model/Html/` | offers the copies in storefront pages |
| `view/frontend/` | one CSS rule and one small script, loaded only while page output is on |
| `Model/Binary.php`, `Model/Readiness.php` | finds the binary, checks it, runs it without a shell; any problem means the module does nothing |
| `rust/` | the program's source, tests and build scripts (`rust/README.md`); not part of the installed package |

**Where copies live.** The copy of `pub/media/<path>` in a format is `pub/media/rustprism/<path>.<format>`,
for example `pub/media/rustprism/catalog/product/a/b/ab.jpg.webp`. Nothing is written next to an
original, no original is ever changed, and the web server needs no change: the copies are plain media
files.

**The files are all there is to know.** There is no list of copies anywhere else.

| At the copy's path | Meaning |
|---|---|
| a file with content, not older than the original | a good copy; pages offer it |
| an empty file, not older than the original | a marker: this original was tried and gets no copy (not at least 10 % smaller, a kind the program does not convert, or a failed conversion) |
| a file older than the original, or nothing | work for the next run |

A copy gets the modification time of the original it was made from. An original that is replaced has
a newer time than its copy, so pages rendered from then on stop offering the old copy at once, and
the next run makes a new one. A page the page cache already holds goes on naming the copy and shows
the old picture until that run has written the new copy to the same path, five minutes later at
most while the job keeps up. A marker is tried again only when the original becomes newer. The
comparison is by modification time: an original replaced by a file with an older time (a restore
that keeps old times, for example) keeps its copy until the copy is removed by hand.

**Which pictures.** Every JPEG and PNG file under the media directory, by its name, including the
resized pictures under `catalog/product/cache`. Never the copy folder itself, a folder named `tmp`
at any depth, or the first-level folders `captcha`, `import`, `importexport`, `downloadable`,
`customer`, `customer_address` and `custom_options` (Magento's temporary and import folders and the
ones a web server does not hand out). A folder below the media directory that holds a `.htaccess`
file is taken as private and is not entered either, whichever module made it. A folder that is a link
is not entered. A picture of more than 25 million pixels gets a marker, so that one huge upload
cannot use up the memory of a small server. A copy that could not be written (a full disk) leaves no
marker and is tried again by the next run. The program converts
only what it reproduces faithfully. Every kind of PNG is read (palette PNGs as PNG optimisers write
them, with their transparency; 16-bit and low-depth ones), but animated PNGs, pictures with an Exif
rotation, pictures with a colour profile other than sRGB and the other kinds listed in
`rust/README.md` get a marker and stay as they are.

### The background job

`storeframe_rustprism_convert` runs every five minutes in a cron group of its own
(`storeframe_rustprism`, in a separate process, so it does not hold up other cron jobs; its timings
are under Stores > Configuration > Advanced > System > Cron like every group's). One run:

- holds a lock, so a second run (or `rustprism:convert`) started meanwhile ends at once;
- walks the media directory in the order of the names and looks at each entry once (one `stat`), and
  once at each copy;
- converts what has neither a good copy nor a marker, in lists of four pictures per thread, and checks
  its four-minute budget before every list. The program may take what is left of the budget and half
  a minute for a list, so a run ends half a minute after its budget as a rule. At the very latest it
  ends three and a half minutes after it: when the program ends badly on a list right at the end, one
  picture of that list is still handed over alone, with the three minutes one copy may take. A list
  of one picture that is stopped because the budget ended is handed over once more in the same way,
  so only a picture that had those three minutes gets a marker for taking too long;
- uses half the processor cores (at least one), and starts the program through `nice` at the lowest
  priority where the system has `/usr/bin/nice` or `/bin/nice`;
- when the budget ends, writes the picture it stopped behind to `var/rustprism/cursor.json`; the next
  run goes on from there;
- when the walk is through, walks the copy folder and removes copies and markers whose original is
  gone, and the folders that are empty afterwards. A removed original is a broken picture on any page
  that still names it, so its copy does not wait for anything.

When the program ends badly on a list, its pictures are handed over one at a time, and the picture it
cannot get through alone gets a marker. No copy is ever made while a visitor waits for a page.

### What pages get

While page output is on for a store, a full storefront HTML page is rewritten after it is rendered and
before the page cache keeps it. An `<img>` whose picture has a good copy becomes

```html
<picture data-rustprism><source type="image/webp" srcset="…/media/rustprism/wysiwyg/a.jpg.webp"><img src="…/media/wysiwyg/a.jpg" alt="…"></picture>
```

with one `<source>` per format that has a copy, AVIF before WebP, and the `<img>` byte for byte as it
was. A browser that cannot show a format loads the original. An `<img>` that has a `srcset` gets a
source only when every picture of that `srcset` has a copy in the format; the source lists the copies
with the same descriptors and the same `sizes`. Nothing else is added or changed, no other byte of
the page changes, and a page that was rewritten is not changed by a second pass.

Whether a copy is good is read from the files while the page is rendered: one `stat` per copy and one
per original that has a copy, each remembered for the request. Whatever goes wrong while rewriting,
the page goes out as it was rendered and the reason is logged once.

Left exactly as they are:

- everything that is not a whole storefront HTML page: fragments, JSON, admin pages, emails;
- an `<img>` inside any `<picture>`, or inside a script, template, noscript, textarea or comment;
- an `<img>` inside an element that carries `data-gallery-role`: the core gallery widget builds the
  gallery from its own data and loads the original, so a wrapped placeholder would make the browser
  load a copy and then the original as well;
- an `<img>` with `data-src`, `data-srcset`, `data-lazy`, `data-bind`, `:src` or `x-bind:src` (a script
  sets its picture);
- an `<img>` with **`data-rustprism-skip`**, or inside any element that carries it: the opt-out for a
  picture or for a part of a template, `<img src="…" data-rustprism-skip>` or
  `<a href="…" data-rustprism-skip><img src="…"></a>`;
- an `<img>` whose `src` is not a plain URL of a media picture of the store: a query string, another
  host, a data URI, a folder that gets no copies;
- a picture that an image preload of the page names (`<link rel="preload" as="image">`), which would
  otherwise be downloaded twice;
- a tag that is written in a way that leaves a doubt about its attributes;
- every picture without a good copy.

With page output on, pages also load one CSS rule, `picture[data-rustprism]{display:contents}`, so that
the image inside is laid out as it was without the wrapper, and one small script without dependencies
(`view/frontend/web/js/picture-sources.js`). When other code changes the `src` or `srcset` of a wrapped
image (an option picker that swaps the product picture, for example), the script removes the sources
so that the image shows what that code set; it does the same when a copy cannot be loaded, so the
original is shown.

**Known limit: selectors that count on the image's parent.** A wrapped image has one more element
around it. The CSS rule keeps its box where it was, but a selector that addresses the image through
its place in the tree no longer matches it: `a > img` (direct child), `a > img:first-child`,
`img + span` and the like, in a style sheet or in a script. A theme that styles images that way
loses that style on wrapped images (a border, a width). There is no way to offer another format with
the original as the fallback without the wrapper, so this is not worked around: use the opt-out
attribute on the image or on its container, or change the selector to `a img` or
`a > picture > img`. This is the reason page output is a switch of its own, per store.

## Settings

Stores > Configuration > Advanced > System > Rustprism.

| Setting | Path | Scope | Default |
|---|---|---|---|
| Make smaller copies of pictures | `rustprism/compression/enabled` | shop | No |
| Formats of the copies | `rustprism/compression/formats` | shop | `webp` (WebP, AVIF, or both: `avif,webp`) |
| Offer the copies in storefront pages | `rustprism/output/enabled` | website, store | No |
| Load pictures further down the page later | `rustprism/output/lazy` | website, store | No |
| Load the main picture first | `rustprism/output/priority` | website, store | No |

Fixed values: WebP quality 80, AVIF quality 65, a copy at least 10 % smaller than its original, half
the processor cores, four minutes per run. The qualities were measured (`rust/README.md`): a WebP at
80 is about 0.43 of the bytes of a quality-85 JPEG, an AVIF at 65 about 0.29, and an AVIF takes about
ten times the processor time of a WebP.

Pages offer the formats that are set, when their copies exist. A format that is switched off stays
on disk and is not offered.

### How pictures load

The last two settings change the `<img>` tags themselves. They need no copies and work with media on
any storage. Pictures are counted in page order from the first `<main>` start tag, or from the start
of a page that has none; pictures before it (a logo in the header) are not touched.

- **Load pictures further down the page later.** The first two pictures lose a `loading="lazy"`
  (Magento's own templates put it on every product picture, also the first). Every later picture
  that has no `loading` and no `fetchpriority` attribute gets `loading="lazy"`.
- **Load the main picture first.** On a page where no picture has `fetchpriority` and none is preloaded,
  the first of those two pictures that is at least 200 pixels wide gets `fetchpriority="high"`, and
  loses a `loading="lazy"`. The width is the `width` attribute when it is a plain number, otherwise
  the width of the file when it is a media picture on the local disk; a picture of unknown width is
  not taken.

Pictures that a script sets (the attributes and containers listed under "How it works"), that carry
`data-rustprism-skip` or that are written in a doubtful way are counted and left as they are. Pages
in the page cache change when they are rendered again: clean the page cache after switching.

Limits: position is all the module knows. Two pictures of which the theme shows one on phones and
one on desktops both load at once when they come first. A picture that a script measures before it
is shown (some sliders) can need `data-rustprism-skip` on it or on its container.

## Commands

```
bin/magento rustprism:status
```

```
binary:        /var/www/html/vendor/storeframe/module-rustprism/bin/rustprism-x86_64
version:       rustprism 0.2.1 (accepted: rustprism 0.2.1)
binary check:  ok
storage:       ok
compression:   on (rustprism/compression/enabled), formats: webp
conversion:    READY: a background job makes copies every five minutes
page output:   on (rustprism/output/enabled, as set for the default store)
pictures:      9772 (812.4 MB)
webp:          9340 copies (790.1 MB of originals as 371.9 MB), 312 markers, 120 waiting
last run:      2030-01-02T03:05:00+00:00: 9772 pictures seen, 96 converted (9.1 MB of originals as 4.0 MB), 3 skipped, 0 failed (3 not_smaller), 0 copies of removed originals removed, 31.20 s in the program; the walk is through
```

`conversion` is `READY`, `OFF` or `NOT READY: <why>` (no format chosen, media not on the local disk, a
binary problem). The numbers are counted from the files in one walk of the media directory. `last
run` is the last run of the background job or of `rustprism:convert`, kept in
`var/rustprism/last_run.json`. The exit code is 1 when making copies is on and a check fails, 0
otherwise.

```
bin/magento rustprism:convert [--path=<folder or file>] [--budget=<seconds>] [--format=avif|webp]
```

Does what the background job does, under the same lock. Without options it walks the whole media
directory until it is through.

| Option | Meaning |
|---|---|
| `--path=wysiwyg/banners` | only this folder or file under the media directory (the copy folder is then not cleared, and the place of the background job stays as it is) |
| `--budget=600` | end after that many seconds; the next run goes on |
| `--format=avif` | only this format, also when it is not among the configured ones (to prepare copies before switching a format on) |
| `-v` | a line after every list |

It does nothing while making copies is switched off or a condition fails, and says why; the exit code
is then 1. Neither command ends with an uncaught error.

## The binary and its pin

`bin/rustprism-<arch>` is shipped with `bin/rustprism-<arch>.sha256` next to it. The module runs the
binary only when its sha256 equals that pin and `--version` answers the one version this module
release accepts. The pin is there to notice a damaged file or a build that does not belong to this
release. It is not a protection against tampering: whoever can write the module's folder can write
the pin as well.

The hash and the version are checked once per process that uses the program (a run of the cron job
or of a command), before anything is run. Requests for pages never check or start the program.

A missing binary, a wrong checksum, another version, or a PHP that may not start programs
(`proc_open` in `disable_functions`) all mean the same: no copies are made, `rustprism:status` says
why, the cron job logs one warning per run, and pages go on offering the copies that exist.

## Switching on safely

1. Install, run `setup:upgrade` and deploy as usual. Everything is off: pages and pictures are exactly
   as before.
2. Switch the copies on:
   ```
   bin/magento config:set rustprism/compression/enabled 1
   bin/magento cache:clean config
   bin/magento rustprism:status          # conversion: READY
   ```
   The background job starts with its next run; `bin/magento rustprism:convert --budget=600` does the
   same by hand. Nothing on the storefront has changed yet.
3. Let it run until `rustprism:status` shows few pictures waiting, and look at some copies under
   `pub/media/rustprism`.
4. Switch page output on, for one store first if there are several, and clean the page cache so that
   pages are rendered again:
   ```
   bin/magento config:set --scope=stores --scope-code=<code> rustprism/output/enabled 1
   bin/magento cache:clean config full_page
   ```
   Look at the storefront: category, product and content pages, and a product whose picture changes
   with an option. Look for images that lost a style (the known limit above).

Pages rendered before a copy was written show the original until they are rendered again; the module
never cleans the page cache. To switch off, set `rustprism/output/enabled` to 0 and clean the config
and page caches: pages are as before. The copies can stay, or `pub/media/rustprism` can be deleted
as a whole: pages rendered afterwards name no copy that is not there, and the background job makes
the copies again while making copies is on. A page the page cache kept from before the deletion names
copies that are gone; the script above shows the originals, at the price of a failed request per
picture and a layout that can shift while the pictures fall back, until that page is rendered again.
Clean the page cache after deleting the folder.

## What it costs

Measured in a Mage-OS 3.6 shop in production mode (nginx, php-fpm 8.4 with opcache, the built-in page
cache; 4 cores, files on a local disk and in the system's file cache).

**The background job with nothing to do.** A run over 100,000 pictures that all have their copies
(a synthetic tree of 250 folders) took 4.4 s with one format and 6.0 s with two, on one core, with a
peak of 109 MB of memory: about three quarters of it the walk with its looks at the copies, the rest
the clearing of the copy folder. That is every five minutes, so about 1.5 to 2 % of one core per
100,000 pictures. When the originals of 200,000 copies were deleted, the run that removed the copies
took 13 s. `rustprism:status` counts by the same walk: 4.0 s and 5.8 s.

**Making the copies.** 1,326 pictures of a sample catalog (32 MB, most of them resized product
pictures) on 2 threads: 23 s in the program for WebP (9.8 MB, 31 % of the originals) and 257 s for
AVIF (6.4 MB, 21 %). 7 pictures got a WebP marker and 24 an AVIF marker (damaged files, copies that were not
10 % smaller, and palette PNGs, which the program did not convert yet when this was measured).

**Rendering a page.** The rewriter takes 3 to 7 ms for pages of 40 to 138 KB with 2 to 17 images,
most of it reading the tags; a look at a file is about a hundredth of a millisecond.
Uncached renders with page output off and on did not differ beyond the spread of the measurement
(category 614 to 641 ms off, 614 to 629 ms on; content page 274 to 304 ms off, 296 ms on; home 451 to
470 ms off, 442 to 457 ms on, medians of ten). A page served from the page cache costs nothing.

**What visitors download** (Chromium, phone viewport, cold cache, all image responses of a page):

| Page | Off | WebP | WebP and AVIF |
|---|---|---|---|
| home | 126 KB | 62 KB | 49 KB |
| category, 24 products | 276 KB | 106 KB | 72 KB |
| product (pictures loaded by the gallery script) | 123 KB | 123 KB | 123 KB |
| content page with large pictures | 928 KB | 679 KB | 635 KB |

The number of requests, the layout shift score and the position and size of every image were the
same in all three states, in Chromium, Firefox and WebKit, with one exception: WebKit asks twice for
the copy of a lazily loaded image (see below), which made 30 requests of 17 on the category page,
still fewer bytes than without the copies (189 KB against 276 KB).

## Not covered

- No narrower widths: the module adds no `srcset`, `sizes`, `width` or `height` of its own.
- Pictures that scripts put into the page: the pictures the product gallery loads, cart and wishlist
  pictures, content loaded later.
- Pictures named in style sheets and inline styles (backgrounds).
- GIF, SVG and pictures that already are WebP or AVIF.
- Media in the database or on remote storage: no copies are made and pages are not rewritten.
- Access rules that exist only in the web server's configuration: a folder that is protected by a
  rule of the server (an nginx `location`, for example) and not by a `.htaccess` file gets copies
  under `pub/media/rustprism/`, and the rule does not cover them there. Give the same path under the
  copy folder the same rule.
- A cache in front of Magento that keeps a page longer than Magento's own page cache does can keep a
  page that names a copy that was removed meanwhile; the original is then shown by the script.
- WebKit (measured with 18.2) fetches the copy of a wrapped `loading="lazy"` image while it reads the
  page, whether or not the image is near the viewport, and asks for it again when the image comes
  into view. Other engines keep loading such images lazily.

What was investigated, what was measured and what did not work: [RESEARCH.md](RESEARCH.md).

## For developers

PHP unit tests are PHPUnit tests (PHPUnit 9.6 to 12) in the Magento layout. They need no binary and
no database: the program is replaced by a stand-in script with the same interface, and the media
directory is a temporary folder. One test, `Test/Unit/Model/Copy/RealConvertTest.php`, joins the
classes to a real build of the program when it finds one (`RUSTPRISM_TEST_BINARY`, or the shipped
`bin/` file) and is skipped with a message otherwise. The page rewriter is tested on a corpus of
markup that only looks like pictures (`Test/Unit/Fixture/html/traps.html`). Run them from a Magento
or Mage-OS project that has the module in `app/code/Storeframe/Rustprism` (or in `vendor/`), with
Magento's unit test configuration:

```
cd dev/tests/unit && ../../../vendor/bin/phpunit -c phpunit.xml.dist ../../../app/code/Storeframe/Rustprism/Test/Unit
```

The Rust tests and the release build are described in `rust/README.md`.
