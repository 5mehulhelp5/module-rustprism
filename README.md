# Rustprism

Plug-and-play image compression for Magento 2 and Mage-OS, written in Rust. Converts images to WebP and AVIF automatically with cron, and serves them with picture tags and the original as fallback. Includes background images, lazy loading and main image first. Originals are never changed.

## The problem

A shop serves its pictures as JPEG and PNG. The same pictures as WebP or AVIF are a third to a
quarter of the bytes, and current browsers show them. Magento does not make such copies,
and its own templates mark every product picture to load late, also the first one a visitor sees.

## What the module does

1. **Makes smaller copies.** A background job writes a WebP or AVIF copy of every JPEG and PNG
   under `pub/media` into a folder of its own (`pub/media/optimized`). A small Rust program does the
   pixel work. Every copy that is smaller than its original is kept. Originals are never changed.
   Every picture gets a WebP copy first, because that is quick, and then its AVIF copy. The WebP
   only stands in: a day after a picture has its AVIF copy, the WebP is removed.
2. **Offers the copies in storefront pages.** A picture that has a copy is wrapped in a `<picture>`
   element. The original stays the fallback, so a browser that cannot show the copy shows the
   picture as before. The product gallery of Magento gets the copies of its pictures as well.
3. **Loads pictures in a sensible order** (optional). The main picture first, pictures further down
   the page later.

4. **Makes Magento's own resize faster.** `catalog:images:resize` and
   the first view of a new product picture draw every size in PHP on one core. With this on, Magento
   still decides every size and path, and the Rust program draws them on all cores. Whatever it does
   not handle, Magento draws as before.

With everything switched off, pages are exactly as without the module.
The module adds no database table and replaces no Magento class. If anything is wrong with the
program, the shop behaves as if the module were not there.

## What it brings

Measured on a production shop with about 450,000 pictures:

| | Before | After (WebP) |
|---|---|---|
| All pictures together: originals against their copies | 15.2 GB | 3.8 GB |
| Picture bytes of the home page, on a phone | 1,314 KB | 720 KB |
| Picture bytes of a product page, on a phone | 527 KB | 456 KB |

The resize, on a production shop with 8 cores: the same 1,184 resized product pictures took
66 seconds with PHP and 12 seconds with the program.

Smaller pictures save transfer. They do not by themselves make a page fast that is held back by
scripts and style sheets: the Lighthouse score of that shop did not change.

## Requirements

- Magento 2.4.8 to 2.4.9, or Mage-OS 3.5 to 4.x
- PHP 8.1 to 8.5, allowed to start programs (`proc_open`)
- Linux on x86_64 or aarch64, glibc 2.34 or newer
- Media as plain files on the local disk

## Install

```
composer require storeframe/module-rustprism
bin/magento setup:upgrade
bin/magento rustprism:status
```

Everything but one setting is on from the start. The background job begins to make the copies with its next run
(every five minutes), and a page offers a copy as soon as it exists; until then it shows the original
as before. `rustprism:status` says whether the program and the storage pass their checks, and how
many pictures are waiting.

Look at the storefront when few pictures are waiting: a category, a product, a content page, and a
product whose picture changes with an option.

To start one step at a time instead, switch off before the first run and switch on per step:

```
bin/magento config:set rustprism/output/enabled 0
bin/magento config:set --scope=stores --scope-code=<code> rustprism/output/enabled 1
bin/magento cache:clean config full_page
```

Updating from 0.3.0 or older: the copies move from `pub/media/rustprism` to `pub/media/optimized`
by themselves with the next run. Clean the page cache afterwards.

To switch off, set the setting to 0 and clean the same caches. The copies can stay, or the
folder `pub/media/optimized` can be deleted as a whole (clean the page cache afterwards).

## Settings

Stores > Configuration > Advanced > System > Rustprism. All are on by default except width and height; a shop
that updates keeps what it had set and gets the new defaults for the rest.

| Setting | Path | Scope |
|---|---|---|
| Make smaller copies of pictures | `rustprism/compression/enabled` | shop |
| Offer the copies in storefront pages | `rustprism/output/enabled` | website, store |
| Offer the copies for background pictures named in the page's style blocks | `rustprism/output/backgrounds` | website, store |
| Offer the copies in the product gallery | `rustprism/output/gallery` | website, store |
| Load pictures further down the page later | `rustprism/output/lazy` | website, store |
| Load the main picture first | `rustprism/output/priority` | website, store |
| Give pictures their width and height (off by default) | `rustprism/output/dimensions` | website, store |
| Draw resized product pictures with the program | `rustprism/resize/enabled` | shop |

The copies end up as AVIF, the smallest format current browsers show. An AVIF copy takes about ten
times the processor time of a WebP, so the first pass over a large catalog takes hours in the
background (measured: 46,000 pictures, 2.4 GB, in 8 hours 11 minutes on a four-core server where
the job uses two cores). That is why the job makes a WebP copy of every picture first: on that same
server every picture had its WebP copy after 45 minutes. Then it adds the AVIF copies, and a page names each
one as soon as it exists. The WebP only stands in. Once a picture has its AVIF copy, pages name
that alone; a day later the WebP file is removed, so no page the cache kept still asks for it (a
page cache set to keep pages longer than a day sets that wait instead). A browser that
cannot show AVIF, a few percent of visitors on old versions, then gets the original picture. A
picture whose AVIF copy would be larger than the original keeps its WebP. A picture added later
gets its AVIF copy directly, with the next run of the job. There is no format to
choose. Clean the page cache after changing a setting of the five that begin with
`rustprism/output`.

## Commands

| Command | What it does |
|---|---|
| `bin/magento rustprism:status` | says whether the module can work, how many pictures have a copy, and what the last run did |
| `bin/magento rustprism:convert` | does by hand what the background job does; options `--path=`, `--budget=<seconds>`, `--format=` |

## Leaving a picture alone

Put `data-rustprism-skip` on an `<img>`, or on any element around it:

```html
<img src="…" data-rustprism-skip>
```

## Limits

- A wrapped picture has one more element around it. A style or script that addresses the picture
  as a direct child (`a > img`) no longer matches it. Use the attribute above, or change the
  selector.
- Not covered: pictures that other scripts put into the page (a gallery that is not Magento's own,
  cart and wishlist), pictures named in style sheets, GIF and SVG, media on remote storage.
- Width and height is off by default: where a style caps a picture's height without freeing its
  width (`max-height` on a logo), the picture would be shown squeezed. Check such pictures before
  switching it on.
- The module does not make narrower pictures for phones. That was investigated and not built.
- The program draws resized pictures the way Magento's standard GD2 adapter does, also on a shop
  set to another adapter, where only what the program leaves is drawn by that adapter. Switch
  `rustprism/resize/enabled` off to keep that adapter's pictures.

## More

- [RESEARCH.md](https://github.com/Storeframe/module-rustprism/blob/main/RESEARCH.md): how the
  module works in detail, what it costs, what was investigated and measured (also the faster catalog
  resize and narrower pictures for phones), what did not work, and what was not tested.
- `rust/README.md` in the repository: the program, its tests and the release build.

Tests: `cd dev/tests/unit && ../../../vendor/bin/phpunit -c phpunit.xml.dist ../../../app/code/Storeframe/Rustprism/Test/Unit`
from a Magento project that has the module in `app/code/Storeframe/Rustprism`. They need no
database and no program.

Architected by **Laurentius Judhianto** at [StoreFrame](https://www.storeframe.io).
