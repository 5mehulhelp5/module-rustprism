<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Html;

use Storeframe\Rustprism\Model\Copy\Locator;
use Storeframe\Rustprism\Model\Copy\Settings;

/**
 * Offers the copies of a page's pictures to the browsers that read them.
 *
 * An `<img>` whose picture has a good copy becomes
 * `<picture data-rustprism><source type="image/…" srcset="…copy…"><img …></picture>`: one source per
 * format that has a copy, the smaller format first, and the `<img>` itself byte for byte as it was.
 * A browser that cannot show a format takes the next source or the `<img>`. An `<img>` with a `srcset`
 * gets a source only for a format in which every picture of that `srcset` has a copy; the source
 * then lists the copies with the same descriptors and the same `sizes`. Nothing else is added, and no
 * byte outside the wrapped tags changes.
 *
 * Left exactly as they are: an `<img>` inside any `<picture>` (which also makes a second pass change
 * nothing), inside a script, template, noscript, textarea or comment (Model/Html/TagScanner), inside
 * an element whose content a page script replaces or that opts out, with one of the attributes that
 * say a script sets its picture or that opt it out, without a `src` that is a plain URL of a media
 * picture (a query string other than Magento's store code, another host, a data URI, a folder that gets
 * no copies), named by an image preload of the page that stays as it is, written in a way that leaves
 * any doubt, and every picture without a good copy.
 *
 * An image preload (`<link rel="preload" as="image">`) follows its picture: when every picture it
 * names has a copy, and every `<img>` that shows one of them is wrapped with that same format first,
 * the preload names the copies and their type, so the browser loads one file and not two. A preload
 * that already has a `type`, that names anything else or that is written in a doubtful way stays, and
 * so do the pictures it names.
 *
 * With the setting for background pictures, a `<style>` element of the page that names a media
 * picture as a background offers its copies too (Model/Html/Backgrounds).
 *
 * Whether a copy is good is read from the files (Model/Copy/Locator): one look per copy and one per
 * original, remembered for the request.
 *
 * Two more settings change the `<img>` itself, with or without copies. The pictures of the page are
 * counted in page order from the first `<main>` start tag (from the start of a page that has none).
 * Lazy loading: the first EAGER pictures lose a `loading="lazy"`, every later one that says nothing
 * about loading gets it. Priority: on a page with no `fetchpriority` on a picture and no image preload, the
 * first of those EAGER pictures that is at least LARGE pixels wide gets `fetchpriority="high"`. A
 * picture that a script sets, that opts out or that is written in a doubtful way is counted and left
 * as it is. Width and height: an `<img>` anywhere in the page that states neither gets both from the
 * header of its file, when it is a media picture on the local disk.
 */
class ImgRewriter
{
    /** The attribute that marks a picture element as made here. */
    public const MARKER = 'data-rustprism';

    /** The attribute that opts out an `<img>`, or every `<img>` inside the element that carries it. */
    public const OPT_OUT = 'data-rustprism-skip';

    /** An `<img>` with one of these is set by a script, or opted out. */
    public const SKIP_ATTRIBUTES = ['data-src', 'data-srcset', 'data-lazy', 'data-bind', ':src', 'x-bind:src',
        self::OPT_OUT];

    /**
     * An element with one of these is a container whose pictures are left alone: the roles of the
     * core gallery widget, whose script builds the gallery from its own data and loads the original
     * (a wrapped placeholder would make the browser load a copy and the original), and the opt-out.
     */
    public const CONTAINER_ATTRIBUTES = ['data-gallery-role', self::OPT_OUT];

    /** So many pictures at the start of the main content load at once. */
    public const EAGER = 2;

    /** A picture at least this many pixels wide can be the main picture of a page. */
    public const LARGE = 200;

    private const SPACE = " \t\n\r\f";

    /**
     * @param TagScanner $scanner
     * @param Locator $locator
     * @param Settings $settings
     * @param Preloads $preloads
     * @param Backgrounds $backgrounds
     */
    public function __construct(
        private readonly TagScanner $scanner,
        private readonly Locator $locator,
        private readonly Settings $settings,
        private readonly Preloads $preloads,
        private readonly Backgrounds $backgrounds
    ) {
    }

    /**
     * The page with the copies of its pictures offered and its pictures told how to load.
     *
     * @param string $html a whole HTML document
     * @param bool $copies whether copies may be offered at all
     * @return string
     */
    public function rewrite(string $html, bool $copies = true): string
    {
        $formats = $copies ? $this->settings->formats() : [];
        if ($formats === [] && !$this->settings->hintsEnabled()) {
            return $html;
        }
        $lazy = $this->settings->lazyEnabled();
        $priority = $this->settings->priorityEnabled();
        $names = $formats !== [] && $this->settings->backgroundsEnabled() ? ['style'] : [];
        $tags = $this->scanner->scan($html, ['img', 'link', 'main', ...$names], self::CONTAINER_ATTRIBUTES);
        $moved = $this->preloads->moved($html, $tags, $formats, fn (array $tag): ?array => $this->picture($tag, []));
        $preloaded = $this->preloads->named($tags, $moved);
        $hints = $this->hints($tags, $lazy, $priority && $preloaded === [] && $moved === []);
        $hints = $this->settings->dimensionsEnabled() ? $this->sized($tags, $hints) : $hints;
        $moved += $this->styles($html, $tags, $formats, $preloaded);
        return $this->changed($html, $tags, $formats, $preloaded, $hints, $moved);
    }

    /**
     * The page with its `<img>` tags wrapped and changed.
     *
     * @param string $html
     * @param list<array<string,mixed>> $tags
     * @param list<string> $formats
     * @param array<string,true> $preloaded
     * @param array<int,array<string,string|null>> $hints
     * @param array<int,string> $moved the image preloads that name copies and the style elements that
     *     offer copies, by their index in the tags: what stands in the page from `start` to `until`
     * @return string
     */
    private function changed(
        string $html,
        array $tags,
        array $formats,
        array $preloaded,
        array $hints,
        array $moved
    ): string {
        $pieces = [];
        $from = 0;
        foreach ($tags as $index => $tag) {
            if (isset($moved[$index])) {
                $pieces[] = substr($html, $from, $tag['start'] - $from);
                $pieces[] = $moved[$index];
                $from = $tag['until'] ?? $tag['end'];
                continue;
            }
            $sources = $formats === [] ? '' : $this->sources($this->picture($tag, $preloaded), $formats);
            if ($sources === '' && !isset($hints[$index])) {
                continue;
            }
            $img = $this->hinted(substr($html, $tag['start'], $tag['end'] - $tag['start']), $hints[$index] ?? []);
            $pieces[] = substr($html, $from, $tag['start'] - $from);
            $pieces[] = $sources === '' ? $img : '<picture ' . self::MARKER . '>' . $sources . $img . '</picture>';
            $from = $tag['end'];
        }
        return $pieces === [] ? $html : implode('', $pieces) . substr($html, $from);
    }

    /**
     * The style elements of a page that offer copies of background pictures: start tag and new text.
     *
     * A style element that states a type other than CSS, that is written in a doubtful way or that
     * stands in a container is left alone.
     *
     * @param string $html
     * @param list<array<string,mixed>> $tags every style tag that changes gets `until`, where its text ends
     * @param list<string> $formats
     * @param array<string,true> $preloaded
     * @return array<int, string>
     */
    private function styles(string $html, array &$tags, array $formats, array $preloaded): array
    {
        $changed = [];
        foreach ($tags as $index => $tag) {
            $type = strtolower(trim($tag['attributes']['type'] ?? 'text/css', self::SPACE));
            if ($tag['name'] !== 'style' || $tag['doubtful'] || $tag['inContainer'] || $type !== 'text/css') {
                continue;
            }
            $until = stripos($html, '</style', $tag['end']);
            if ($until === false) {
                continue;
            }
            $css = substr($html, $tag['end'], $until - $tag['end']);
            $offered = $this->backgrounds->offered($css, $formats, $preloaded);
            if ($offered !== $css) {
                $changed[$index] = substr($html, $tag['start'], $tag['end'] - $tag['start']) . $offered;
                $tags[$index]['until'] = $until;
            }
        }
        return $changed;
    }

    /**
     * What to change on the `<img>` tags of a page, by their index in the tags.
     *
     * A value of null takes the attribute away; any other value adds it.
     *
     * @param list<array<string,mixed>> $tags
     * @param bool $lazy whether lazy loading is set
     * @param bool $priority whether the main picture may get priority
     * @return array<int, array<string, string|null>>
     */
    private function hints(array $tags, bool $lazy, bool $priority): array
    {
        $names = array_column($tags, 'name');
        $counting = !in_array('main', $names, true);
        $named = fn (array $tag): bool => $tag['name'] === 'img' && isset($tag['attributes']['fetchpriority']);
        $priority = $priority && array_filter($tags, $named) === [];
        $position = 0;
        $hints = [];
        foreach ($tags as $index => $tag) {
            $counting = $counting || $tag['name'] === 'main';
            if ($tag['name'] !== 'img' || !$counting) {
                continue;
            }
            $position++;
            $first = $position <= self::EAGER;
            $hint = $this->scripted($tag) ? [] : $this->hint($tag['attributes'], $first, $lazy, $priority);
            if ($hint !== []) {
                $hints[$index] = $hint;
                $priority = $priority && !isset($hint['fetchpriority']);
            }
        }
        return $hints;
    }

    /**
     * What to change on one `<img>`.
     *
     * @param array<string,string> $attributes
     * @param bool $first whether it is one of the pictures that load at once
     * @param bool $lazy whether lazy loading is set
     * @param bool $priority whether the main picture is still to be found
     * @return array<string, string|null>
     */
    private function hint(array $attributes, bool $first, bool $lazy, bool $priority): array
    {
        if (!$first) {
            $silent = !isset($attributes['loading']) && !isset($attributes['fetchpriority']);
            return $lazy && $silent ? ['loading' => 'lazy'] : [];
        }
        $waits = strtolower(trim($attributes['loading'] ?? '', self::SPACE)) === 'lazy';
        if ($priority && $this->large($attributes)) {
            return ['fetchpriority' => 'high'] + ($waits ? ['loading' => null] : []);
        }
        return $lazy && $waits ? ['loading' => null] : [];
    }

    /**
     * Whether a picture is wide enough to be the main picture of a page.
     *
     * Its `width` attribute says so when it is a plain number; otherwise the file does, when it is a
     * media picture on the local disk. A picture nothing is known about is not taken for large.
     *
     * @param array<string,string> $attributes
     * @return bool
     */
    private function large(array $attributes): bool
    {
        $width = trim($attributes['width'] ?? '', self::SPACE);
        if ($width !== '' && ctype_digit($width)) {
            return (int) $width >= self::LARGE;
        }
        $size = $this->size($attributes['src']);
        return $size !== null && $size[0] >= self::LARGE;
    }

    /**
     * The width and the height of a media picture on the local disk, in pixels; null when unknown.
     *
     * Read from the header of the file.
     *
     * @param string $url
     * @return array{0:int, 1:int}|null
     */
    private function size(string $url): ?array
    {
        $located = $this->locator->fromUrl($url);
        $source = $located === null ? null : $this->locator->source($located['path']);
        if ($source === null) {
            return null;
        }
        try {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- reads the header of a local media file
            $size = getimagesize($source['file']);
        } catch (\Throwable $e) {
            return null;
        }
        return is_array($size) && $size[0] > 0 && $size[1] > 0 ? [$size[0], $size[1]] : null;
    }

    /**
     * The hints with a width and a height for every `<img>` that states neither and whose file tells.
     *
     * The browser then keeps the place of the picture free before it has loaded, so the page does
     * not jump. A picture a script sets, one that opts out, one written in a doubtful way and one
     * that states a width or a height itself are left as they are.
     *
     * @param list<array<string,mixed>> $tags
     * @param array<int,array<string,string|null>> $hints
     * @return array<int, array<string, string|null>>
     */
    private function sized(array $tags, array $hints): array
    {
        foreach ($tags as $index => $tag) {
            $attributes = $tag['attributes'];
            if ($tag['name'] !== 'img' || isset($attributes['width']) || isset($attributes['height'])
                || $this->scripted($tag)) {
                continue;
            }
            $size = $this->size($attributes['src']);
            if ($size !== null) {
                $hints[$index] = ($hints[$index] ?? []) + ['width' => (string) $size[0], 'height' => (string) $size[1]];
            }
        }
        return $hints;
    }

    /**
     * An `<img>` tag with attributes taken away and added.
     *
     * New attributes go right behind the tag name; the rest of the tag stays byte for byte.
     *
     * @param string $img the tag as written, not doubtful
     * @param array<string,string|null> $hint
     * @return string
     */
    private function hinted(string $img, array $hint): string
    {
        $added = '';
        foreach ($hint as $name => $value) {
            if ($value !== null) {
                $added .= ' ' . $name . '="' . $value . '"';
                continue;
            }
            $at = 4;
            $attribute = '~\G[\s/]*([^\s/>=]+)(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]*))?~';
            while (preg_match($attribute, $img, $found, PREG_OFFSET_CAPTURE, $at)) {
                $at = $found[0][1] + strlen($found[0][0]);
                if (strtolower($found[1][0]) === $name) {
                    $img = rtrim(substr($img, 0, $found[1][1]), self::SPACE) . substr($img, $at);
                    break;
                }
            }
        }
        return substr($img, 0, 4) . $added . substr($img, 4);
    }

    /**
     * What an `<img>` shows, when it is one whose copies may be offered; null when it is left alone.
     *
     * @param array<string,mixed> $tag
     * @param array<string,true> $preloaded
     * @return array{src:array, srcset:list<array{0:array, 1:string}>|null, sizes:string}|null
     */
    private function picture(array $tag, array $preloaded): ?array
    {
        if ($tag['name'] !== 'img' || $this->leftAlone($tag)) {
            return null;
        }
        $attributes = $tag['attributes'];
        $src = $this->locator->fromUrl($attributes['src']);
        if ($src === null) {
            return null;
        }
        $shown = [[$src, trim($attributes['src'], self::SPACE)]];
        $srcset = null;
        $sizes = '';
        if (isset($attributes['srcset'])) {
            $srcset = $this->preloads->candidates($attributes['srcset'], $shown);
            $sizes = $attributes['sizes'] ?? '';
            if ($srcset === null || strpbrk($sizes, '"<>') !== false) {
                return null;
            }
        }
        foreach ($shown as [$located, $url]) {
            if (isset($preloaded['url ' . $url]) || isset($preloaded['path ' . $located['path']])) {
                return null;
            }
        }
        return ['src' => $src, 'srcset' => $srcset, 'sizes' => $sizes];
    }

    /**
     * Whether an `<img>` is left alone for what the tag itself says, before any URL is looked at.
     *
     * @param array<string,mixed> $tag
     * @return bool
     */
    private function leftAlone(array $tag): bool
    {
        return $tag['inPicture'] || $this->scripted($tag);
    }

    /**
     * Whether an `<img>` is one a script sets, one that opts out or one written in a doubtful way.
     *
     * @param array<string,mixed> $tag
     * @return bool
     */
    private function scripted(array $tag): bool
    {
        if ($tag['inContainer'] || $tag['doubtful']) {
            return true;
        }
        $attributes = $tag['attributes'];
        foreach (self::SKIP_ATTRIBUTES as $name) {
            if (isset($attributes[$name])) {
                return true;
            }
        }
        return !isset($attributes['src']) || trim($attributes['src'], self::SPACE) === '';
    }

    /**
     * The `<source>` elements for a picture: one per format that has a copy of everything it shows.
     *
     * @param array<string,mixed>|null $picture what picture() answered
     * @param list<string> $formats
     * @return string
     */
    private function sources(?array $picture, array $formats): string
    {
        if ($picture === null) {
            return '';
        }
        $done = fn (array $located, string $format): bool => $this->locator->offered($located['path'], $format);
        $sources = '';
        foreach ($formats as $format) {
            if ($picture['srcset'] === null) {
                if (!$done($picture['src'], $format)) {
                    continue;
                }
                $srcset = $this->locator->copyUrl($picture['src'], $format);
            } else {
                $copies = [];
                foreach ($picture['srcset'] as [$located, $descriptor]) {
                    if (!$done($located, $format)) {
                        continue 2;
                    }
                    $copies[] = $this->locator->copyUrl($located, $format)
                        . ($descriptor === '' ? '' : ' ' . $descriptor);
                }
                $srcset = implode(', ', $copies);
            }
            if (strpbrk($srcset, '"\'<>&') !== false) {
                // cannot happen: the locator only answers URLs of plain characters
                continue;
            }
            $sources .= '<source type="' . Settings::MIME[$format] . '" srcset="' . $srcset . '"'
                . ($picture['sizes'] === '' ? '' : ' sizes="' . $picture['sizes'] . '"') . '>';
        }
        return $sources;
    }
}
