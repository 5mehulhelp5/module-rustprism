# Rustprism

Pictures for Magento 2 and Mage-OS, made by a small Rust program: resized product pictures drawn on all
processor cores, and AVIF and WebP copies of media pictures that storefront pages offer to the browsers
that read them. The two parts are separate settings, both off after installation.

**Resizing.** `bin/magento catalog:images:resize` and the first request of a missing picture (`pub/get.php`, and the
resize queue consumer) normally decode the original once per size and draw on one core. With this module
the resize service still decides everything it decides today: which originals and sizes, which files
already exist, every target path. Only the drawing moves: each original is decoded once and all its
sizes are drawn in parallel. Pictures are visually equal to the ones the GD adapter makes, not
byte-identical.

**Copies.** A background job writes a smaller AVIF or WebP copy of JPEG and PNG pictures into one folder
of its own, and storefront pages name a finished copy next to the original, which stays the fallback.
See [AVIF and WebP copies](#avif-and-webp-copies).

Requires Magento 2.4.8 to 2.4.9 or Mage-OS 3.5 to 4.x (the framework package `magento/framework`
103.0.8 or a later 103 release, which is what `composer.json` asks for), a PHP version that release
supports (the module's own code runs on PHP 8.1 to 8.5), a Linux host on x86_64 or aarch64 with glibc
2.34 or newer, and for resizing the GD2 image adapter (Magento's default). On releases whose GD2 adapter also reads
WebP and AVIF, those originals are drawn by the framework like every type but JPEG and PNG.

## How resizing works

| Part | What it does |
|---|---|
| `etc/di.xml` | gives `Magento\MediaStorage\Service\ImageResize`, and nothing else, the module's image factory and one plugin |
| `Model/Image/Factory.php` | hands out a recording image when the program may draw this file; otherwise it is the framework's factory |
| `Model/Image/RecordingImage.php` | records the rules, the resize and the target path instead of decoding and drawing |
| `Model/Batch.php` | makes the target folders, runs the program once over the recorded pictures, then fires the save hooks and the fallback |
| `Plugin/FlushBatch.php` | flushes the batch after one original (first request, queue message) or every 16 originals (command) |
| `Model/Image/Adapter.php` | an image adapter that draws nothing; its `save()` is called for every file the program made |
| `Model/Binary.php` | finds the binary for the host, checks its sha256 pin and exact version (again whenever the file changed), runs it without a shell |
| `Model/Readiness.php` | the conditions below |
| `Model/SourceLimit.php` | the pixel cap for an original, computed the way the GD adapter decides to refuse a file |
| `rust/` | the program's source, tests and build scripts (`rust/README.md`); not part of the installed package |

Other modules keep working without being named or detected:

- Target paths are the ones the resize service computes, with every plugin on them applied.
- **Hooks on the image adapter's save are supported.** After the program has written a file, the module
  calls `save($path)` on its own image adapter, built by the object manager. Plugins declared on the
  image adapter's `save()` (before, around, after; on `Magento\Framework\Image\Adapter\AdapterInterface`
  or `AbstractAdapter`) therefore run once for that file, with the finished file on disk, as they do
  after a picture drawn in PHP. The adapter knows the original's path, type and size and the rules that
  were set, and its protected `_prepareDestination()` answers the target path.
- **Hooks on the image object make the module step back.** A plugin on `Magento\Framework\Image` itself
  (on `save()`, `resize()` or any other method) expects the picture to be drawn inside the call it
  wraps, and here the file is made later. When the framework's interception configuration knows any
  plugin for that type, whatever module declared it, the module hands out the framework's normal image
  for every picture and the framework draws as if the module were off.
- Files get the mode a PHP-made file has (0666 less the umask), folders are made by the framework's own
  code.

## When the framework draws instead

The program draws a picture only when all of this holds; in every other case the framework's image code
draws it, in the same run, and nothing else changes:

| Condition | Otherwise |
|---|---|
| the setting is on | the module does nothing |
| the binary is present, executable, matches its sha256 pin and reports the accepted version | every picture by the framework |
| PHP can start a program (`proc_open` and its companions are not in `disable_functions`) | every picture by the framework |
| media files are plain files on the local file system (no database storage, no other storage driver) | every picture by the framework |
| the configured image adapter is GD2 | every picture by the framework |
| no module has a plugin on the image object `Magento\Framework\Image` | every picture by the framework; the status says `another module hooks the image object: core draws` |
| the original is a JPEG or a PNG by its content | that original by the framework |
| the original has no more pixels than the GD adapter would open under PHP's `memory_limit`, and no more than 64 million | that original by the framework, which reports a file it refuses in its own words |
| the size is a plain resize to a width and a height, without a watermark | that size by the framework |
| the program drew it and the file is there afterwards | that size by the framework, with the calls that were recorded, in their order |

The program refuses what it cannot reproduce exactly (for example palette PNGs and CMYK JPEGs; the list
is in `rust/README.md`) instead of approximating it.

A program that does not answer is stopped: after 60 seconds plus 5 per size on the command line (the
resize command, queue consumers), and after 5 seconds plus half a second per size, at most 20 seconds,
while a web request waits for a missing picture. The program normally needs well under a second for
the sizes of one original, and PHP's `max_execution_time` does not count time spent waiting for a
program, so 20 seconds is the longest a hung program can hold a PHP worker. After a stop or a crash
the module removes the temporary files that run left in the target folders (only names of the
program's own form with that run's process id) and the framework draws the pictures.

The module's own steps never fail a picture: whatever goes wrong in its checks, in running the program
or in reading its answer is caught, logged as a warning and the framework draws. Errors of the
framework's own drawing are not touched and are reported where the framework reports them: the resize command lists a failed original with
its message and goes on with the next one; a first request or a queue message gets the framework's
exception. If the resize service itself throws, the pictures recorded so far are dropped, so nothing
carries over into a later call.

## Settings

Stores > Configuration > Advanced > System > Rustprism. The two settings of resizing are set for the
whole shop; the settings of the copies are listed [below](#settings-of-the-copies).

| Setting | Path | Default |
|---|---|---|
| Resize product pictures with Rustprism | `rustprism/resize/enabled` | No |
| Processor cores for resizing | `rustprism/resize/threads` | `0` (see below) |

With `0` the resize command and queue consumers use every core, and a web request for a missing
picture uses one thread per size it draws, at most four, so that many such requests at the same time
stay a small load each. A number above zero is used everywhere. The program never starts more threads
than the cores it may use.

```
bin/magento config:set rustprism/resize/enabled 1
bin/magento cache:clean config
```

Long-running processes (queue consumers) read the setting when they start.

## The binary and its pin

`bin/rustprism-<arch>` is shipped with `bin/rustprism-<arch>.sha256` next to it. The module runs the
binary only when its sha256 equals that pin and `--version` answers the one version this module
release accepts. The pin is there to notice a damaged file or a build that does not belong to this
release. It is not a protection against tampering: whoever can write the module's folder can write
the pin as well.

The hash and the version are checked once for a file as it is, and the passed check is kept in
`var/rustprism/binary_check.json` so that a request does not start the program just to check it.
Before every run the size, the modification and change times and the inode of the binary and of its
pin are read again; when one of them changed, the kept check is not used and the full check is done
again before anything is run. A queue consumer that has been running for days therefore does not run
a file it has not checked. A file changed in place without a change of its size and times is not
noticed.

## Status

```
bin/magento rustprism:status
```

```
binary:        /var/www/html/vendor/storeframe/module-rustprism/bin/rustprism-x86_64
version:       rustprism 0.1.0 (accepted: rustprism 0.1.0)
binary check:  ok
setting:       on (rustprism/resize/enabled), threads: all cores, a web request at most 4
storage:       ok
image adapter: ok
image object:  ok
result:        ACTIVE: the program draws JPEG and PNG product pictures
last run:      2030-01-02T03:04:05+00:00: 960 pictures asked, 950 drawn by the program, 10 handed to the framework (4 refused, 5 failed, 1 missing), 2 originals with an error, 1.43 s in the program
compression:   on (rustprism/compression/enabled), formats: webp, quality: webp 80, threads: 2 (half of 4 cores)
conversion:    READY: a background job makes copies every five minutes
page output:   on (rustprism/output/enabled, as set for the default store), pictures seen in pages are added: yes
work list:     webp: 120 new, 9340 done, 310 skipped, 2 failed, 0 gone; 812.4 MB of originals as 371.9 MB of copies, 440.5 MB saved
last convert:  2030-01-02T03:05:00+00:00: 96 converted (9.1 MB of originals as 4.0 MB of copies), 3 skipped, 0 failed, 0 without an original, 1 changed originals queued again, 0 old copies removed, 31.20 s in the program
page cache:    last emptied 2030-01-01T22:10:41+00:00
```

`result` is `ACTIVE`, `OFF` (setting off) or `NOT ACTIVE` (setting on and a check failed; the line of
that check says why, for example `binary missing: …`). `last run` holds the totals of the last process
that handed pictures to the program for resizing, kept in `var/rustprism/last_run.json`.

`conversion` is `READY`, `OFF` or `NOT READY: <why>` (no format chosen, media not on the local disk, a
binary problem). `work list` counts the rows per format and state and what the finished copies save;
`last convert` is the last run of the background job or of `rustprism:convert`, kept in
`var/rustprism/last_convert.json`; `page cache` is the last time the whole page cache was seen being
emptied, which is what allows old copies to be removed (see [Removing copies](#removing-copies)).

The exit code is 1 when a setting is on and a check it needs fails (`NOT ACTIVE`, `NOT READY`), 0
otherwise.

## AVIF and WebP copies

| Part | What it does |
|---|---|
| `etc/db_schema.xml`, `Model/WorkList.php` | the work list: one row per media picture and format, with the state of its copy |
| `Model/Copy/Locator.php` | from a picture's URL to its media path, its file, and the path and URL of its copy |
| `Cron/Convert.php`, `Model/Copy/Run.php` | the background job: every five minutes, one at a time, four minutes at most |
| `Model/Copy/Converter.php` | hands a few pictures to the program's `convert` mode and records what came of each |
| `Model/Copy/SourceCheck.php` | notices changed and removed originals |
| `Model/Copy/Cleaner.php` | removes a copy when no page can name it any more |
| `Plugin/RewritePictures.php`, `Model/Html/` | offers finished copies in storefront pages |
| `view/frontend/` | one CSS rule and one small script, loaded only while page output is on |
| `Api/WorkListInterface.php` | for other modules: add pictures to the work list, ask what it knows |

**Where copies live.** The copy of `pub/media/<path>` in a format is `pub/media/rustprism/<path>.<format>`,
for example `pub/media/rustprism/catalog/product/a/b/ab.jpg.webp`. Nothing is written next to an
original, no original is ever changed, and the web server needs no change: the copies are plain media
files.

**Which pictures.** JPEG and PNG files under the configured media folders, including the resized
pictures under `catalog/product/cache`. Never the copy folder itself, temporary folders (`tmp`), or
the folders of captchas, imports, customers and downloadable products. The program converts only
what it can reproduce faithfully: animated PNGs, pictures with an Exif rotation, pictures with a
colour profile other than sRGB and the kinds listed in `rust/README.md` are left as they are.

**A copy is kept only when it is at least 10 % smaller** than its original. Otherwise the picture is
noted as skipped and is not tried again until its original changes.

### The work list

Every picture and format has one row with a state:

| State | Meaning |
|---|---|
| `new` | waiting for the background job |
| `done` | the copy is written; pages may name it |
| `skipped` | no copy: not at least 10 % smaller (`not_smaller`), or a kind the program does not convert (the reason is kept). Tried again only when the original changes |
| `failed` | three attempts failed (the reason is kept). Tried again only when the original changes |
| `gone` | the original was removed; the copy file is still there until it can be removed safely |

The row keeps the size and modification time of the original it was decided for. Each run looks again
at originals that were last looked at more than an hour ago (2,000 per run): one whose size or time
differs is queued again, and from that moment pages stop naming its copy until the new one is written.
The new copy takes the old one's name in one step (the program writes a temporary file and renames
it), so a page never meets a half-written copy.

### The background job

`storeframe_rustprism_convert` runs every five minutes in a cron group of its own
(`storeframe_rustprism`, in a separate process, so it does not hold up other cron jobs; its timings
are under Stores > Configuration > Advanced > System > Cron like every group's). One run:

- holds a lock, so a second run (or `rustprism:convert`) started meanwhile ends at once;
- converts the largest originals first, in lists of four pictures per thread, and checks its
  four-minute budget before every list; the program is stopped at the latest half a minute after
  the budget;
- uses half the processor cores (at least one) unless a number is set, and starts the program through
  `nice` at the lowest priority where the system has `/usr/bin/nice` or `/bin/nice`;
- tries a picture that failed before in a list of its own, three times at most.

No copy is ever made while a visitor waits for a page.

### What pages get

While page output is on for a store, a full storefront HTML page is rewritten after it is rendered and
before the page cache keeps it. An `<img>` whose picture has a finished copy becomes

```html
<picture data-rustprism><source type="image/webp" srcset="…/media/rustprism/wysiwyg/a.jpg.webp"><img src="…/media/wysiwyg/a.jpg" alt="…"></picture>
```

with one `<source>` per finished format, AVIF before WebP, and the `<img>` byte for byte as it was. A
browser that cannot show a format loads the original. An `<img>` that has a `srcset` gets a source only
when every picture of that `srcset` has a finished copy in the format; the source lists the copies
with the same descriptors and the same `sizes`. Nothing else is added or changed, no other byte of the
page changes, and a page that was rewritten is not changed by a second pass.

Left exactly as they are:

- everything that is not a whole storefront HTML page: fragments, JSON, admin pages, emails;
- an `<img>` inside any `<picture>`, or inside a script, template, noscript, textarea or comment;
- an `<img>` with `data-src`, `data-srcset`, `data-lazy`, `data-bind`, `:src` or `x-bind:src` (a script
  sets its picture), or with **`data-rustprism-skip`**, the opt-out for a single picture:
  `<img src="…" data-rustprism-skip>`;
- an `<img>` whose `src` is not a plain URL of a media picture of the store: a query string, another
  host, a data URI, a folder that gets no copies;
- a picture that an image preload of the page names (`<link rel="preload" as="image">`), which would
  otherwise be downloaded twice;
- a tag that is written in a way that leaves a doubt about its attributes;
- every picture whose copy is not finished.

With page output on, pages also load one CSS rule, `picture[data-rustprism]{display:contents}`, so that
the image inside is laid out as it was without the wrapper, and one small script without dependencies
(`view/frontend/web/js/picture-sources.js`). When other code changes the `src` or `srcset` of a wrapped
image (an option picker that swaps the product picture, for example), the script removes the sources
so that the image shows what that code set; it does the same when a copy cannot be loaded, so the
original is shown.

The page reads the work list once (one query for all its pictures) and looks at no file. Whatever
goes wrong while rewriting, the page goes out as it was rendered and the reason is logged once.

### Removing copies

A page kept by the page cache may name a copy, so a copy is not removed just because its original is
gone or changed. Its row notes the moment from which no newly rendered page names it, and the file is
removed only after the whole page cache was emptied at least 15 minutes after that moment (longer than
any page takes to render). The module notes an emptying when Magento announces one: `cache:clean` of
all types or of `full_page`, `cache:flush`, and the two "flush" buttons of the cache management page.
Until then the file stays; `rustprism:status` shows the last emptying it saw. Deleting the folder
`pub/media/rustprism` by hand is not needed for anything and has a price. Visitors keep seeing every
picture (the script above shows the originals), but pages go on naming the copies until the
background job looks at their originals again, up to an hour later, and writes them anew. Until then
every named copy is a request the web server hands to PHP for a 404, and a page can shift while its
pictures fall back to the originals.

### Settings of the copies

Stores > Configuration > Advanced > System > Rustprism.

| Setting | Path | Scope | Default |
|---|---|---|---|
| Make AVIF and WebP copies of pictures | `rustprism/compression/enabled` | shop | No |
| Formats of the copies | `rustprism/compression/formats` | shop | `webp` (`avif`, `webp` or both) |
| WebP quality | `rustprism/compression/quality_webp` | shop | `80` |
| AVIF quality | `rustprism/compression/quality_avif` | shop | `65` |
| Media folders with pictures to copy | `rustprism/compression/roots` | shop | `catalog/product,catalog/category,wysiwyg` |
| Most pictures in the work list | `rustprism/compression/row_cap` | shop | `500000` rows (one per picture and format); `0` is no limit |
| Processor cores for making copies | `rustprism/compression/threads` | shop | `0`: half the cores, at least one |
| Offer the copies in storefront pages | `rustprism/output/enabled` | website, store | No |
| Add pictures seen in pages to the work list | `rustprism/output/queue` | website, store | No |

The defaults for quality were measured (`rust/README.md`): a WebP at 80 is about 0.43 of the bytes of a
quality-85 JPEG, an AVIF at 65 about 0.29, and an AVIF takes about ten times the processor time of a
WebP. A changed quality applies to copies made from then on; copies that exist are not made again.

"Add pictures seen in pages" lets a rendered page add the pictures it shows and the list does not
know: at most 50 pictures per page, in one statement, and only from pages that the page cache may keep
for everybody (`Cache-Control: public`), so a page of one visitor adds nothing. It works only while
page output and the making of copies are both on. The row limit is checked against a count that is
refreshed every five minutes.

### Commands

```
bin/magento rustprism:convert [--all] [--path=<folder or file>] [--budget=<seconds>] [--format=avif|webp]
```

Works on the list like the background job, under the same lock. Without options it converts what is
waiting, until the list is done.

| Option | Meaning |
|---|---|
| `--all` | first add every picture of the configured media folders to the list (folders are read one at a time; pictures in the list stay as they are) |
| `--path=wysiwyg/banners` | first add the pictures of one folder or one file under the media directory, also outside the configured folders |
| `--budget=600` | end after that many seconds; the rest waits for the next run |
| `--format=avif` | only this format, also when it is not among the configured ones (to prepare copies before switching a format on) |
| `-v` | a line after every list |

It does nothing while making copies is switched off or a condition fails, and says why; the exit code
is then 1. `bin/magento rustprism:status` shows the list in numbers (above).

### Switching on safely

1. Install, run `setup:upgrade` (the work list table) and deploy as usual. Everything is off: pages
   and pictures are exactly as before.
2. Switch the copies on and fill the list:
   ```
   bin/magento config:set rustprism/compression/enabled 1
   bin/magento cache:clean config
   bin/magento rustprism:status          # conversion: READY
   bin/magento rustprism:convert --all --budget=600
   ```
   From here the background job goes on by itself. Nothing on the storefront has changed yet.
3. Let it run until `rustprism:status` shows few `new` rows, and look at some copies under
   `pub/media/rustprism`.
4. Switch page output on, for one store first if there are several, and clean the page cache so that
   pages are rendered again:
   ```
   bin/magento config:set --scope=stores --scope-code=<code> rustprism/output/enabled 1
   bin/magento cache:clean config full_page
   ```
   Look at the storefront: category, product and content pages, and a product whose picture changes
   with an option. A style sheet that addresses an image as the direct child of its parent
   (`a > img`) no longer matches a wrapped image; that is the one thing the CSS rule cannot make
   up for, and the reason page output is a switch of its own.
5. Optionally switch on "Add pictures seen in pages" so that new pictures find their way into the list
   without `--all`.

Pages rendered before a copy was finished show the original until they are rendered again; the module
never cleans the page cache. To switch off, set `rustprism/output/enabled` to 0 and clean the config
and page caches: pages are as before. The copies can stay.

### Not covered yet

- No narrower widths: the module adds no `srcset`, `sizes`, `width`, `height`, `loading` or
  `fetchpriority` of its own.
- Pictures that scripts put into the page: the pictures the product gallery loads (only its
  placeholder, a plain `<img>`, gets its copy), cart and wishlist pictures, content loaded later.
- Pictures named in style sheets and inline styles (backgrounds).
- GIF, SVG and pictures that already are WebP or AVIF.
- Media in the database or on remote storage: no copies are made and pages are not rewritten.
- HTML kept outside Magento's page cache, or by a cache that is emptied in ways Magento does not
  announce: such a cache can keep a page that names a copy longer than the module can know.
- A replaced original keeps showing its old copy until the background job notices the change. It
  looks at an original again an hour after its last look, 2,000 rows per run, so a list of more than
  about 24,000 rows takes longer than an hour to go round.
- The main picture of a product page is loaded twice: the gallery's placeholder gets its copy, and
  the gallery script then loads the original it knows from its own data.
- WebKit (measured with 18.2) fetches the copy of a wrapped `loading="lazy"` image while it reads the
  page, whether or not the image is near the viewport, and asks for it again when the image comes
  into view. Other engines keep loading such images lazily.

## For developers

PHP unit tests are PHPUnit tests (PHPUnit 9.6 to 12) in the Magento layout. They need no binary, no GD
and no database: the program is replaced by a stand-in script with the same interface, originals
are files with a header only, and the work list table is kept in memory. Two tests,
`Test/Unit/Model/RealProgramTest.php` and `Test/Unit/Model/Copy/RealConvertTest.php`, join the classes to a
real build of the program when they find one (`RUSTPRISM_TEST_BINARY`, the shipped `bin/` file, or the
build the golden comparison leaves in `Test/golden/.work/bin`) and are skipped with a message otherwise;
the second needs a build that has the `convert` mode. The page rewriter is tested on a corpus of markup
that only looks like pictures (`Test/Unit/Fixture/html/traps.html`). Run them from a Magento or Mage-OS project that has the module in
`app/code/Storeframe/Rustprism` (or in `vendor/`), with Magento's unit test configuration:

```
cd dev/tests/unit && ../../../vendor/bin/phpunit -c phpunit.xml.dist ../../../app/code/Storeframe/Rustprism/Test/Unit
```

The Rust tests, the release build and the comparison against the real GD adapter (`Test/golden`) are
described in `rust/README.md`.
