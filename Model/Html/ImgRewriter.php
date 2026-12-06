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
 * picture (a query string, another host, a data URI, a folder that gets no copies), named by an image
 * preload of the page, written in a way that leaves any doubt, and every picture without a good copy.
 *
 * Whether a copy is good is read from the files (Model/Copy/Locator): one look per copy and one per
 * original, remembered for the request.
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

    private const SPACE = " \t\n\r\f";

    /**
     * @param TagScanner $scanner
     * @param Locator $locator
     * @param Settings $settings
     */
    public function __construct(
        private readonly TagScanner $scanner,
        private readonly Locator $locator,
        private readonly Settings $settings
    ) {
    }

    /**
     * The page with the copies of its pictures offered.
     *
     * @param string $html a whole HTML document
     * @return string
     */
    public function rewrite(string $html): string
    {
        $formats = $this->settings->formats();
        if ($formats === []) {
            return $html;
        }
        $tags = $this->scanner->scan($html, ['img', 'link'], self::CONTAINER_ATTRIBUTES);
        $preloaded = $this->preloaded($tags);
        $candidates = [];
        foreach ($tags as $tag) {
            if ($tag['name'] !== 'img') {
                continue;
            }
            $picture = $this->picture($tag, $preloaded);
            if ($picture !== null) {
                $candidates[] = $picture + ['start' => $tag['start'], 'end' => $tag['end']];
            }
        }
        $pieces = [];
        $from = 0;
        foreach ($candidates as $picture) {
            $sources = $this->sources($picture, $formats);
            if ($sources === '') {
                continue;
            }
            $pieces[] = substr($html, $from, $picture['start'] - $from);
            $pieces[] = '<picture ' . self::MARKER . '>' . $sources;
            $pieces[] = substr($html, $picture['start'], $picture['end'] - $picture['start']);
            $pieces[] = '</picture>';
            $from = $picture['end'];
        }
        if ($pieces === []) {
            return $html;
        }
        $pieces[] = substr($html, $from);
        return implode('', $pieces);
    }

    /**
     * The pictures an image preload of the page names: URLs as written, and media paths.
     *
     * @param list<array<string,mixed>> $tags
     * @return array<string, true>
     */
    private function preloaded(array $tags): array
    {
        $named = [];
        foreach ($tags as $tag) {
            $attributes = $tag['attributes'];
            $relations = preg_split('/[ \t\n\r\f]+/', strtolower($attributes['rel'] ?? '')) ?: [];
            if ($tag['name'] !== 'link' || strtolower(trim($attributes['as'] ?? '', self::SPACE)) !== 'image'
                || !in_array('preload', $relations, true)) {
                continue;
            }
            $urls = [trim($attributes['href'] ?? '', self::SPACE)];
            foreach (explode(',', $attributes['imagesrcset'] ?? '') as $candidate) {
                $urls[] = (string) strtok(trim($candidate, self::SPACE), self::SPACE);
            }
            foreach ($urls as $url) {
                if ($url === '') {
                    continue;
                }
                $named['url ' . $url] = true;
                $located = $this->locator->fromUrl($url);
                if ($located !== null) {
                    $named['path ' . $located['path']] = true;
                }
            }
        }
        return $named;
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
        if ($this->leftAlone($tag)) {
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
            $srcset = $this->candidates($attributes['srcset'], $shown);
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
        if ($tag['inPicture'] || $tag['inContainer'] || $tag['doubtful']) {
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
     * The pictures of a `srcset` with their descriptors.
     *
     * Null when one of them is no media picture that gets copies or is not written plainly.
     *
     * @param string $value the attribute as written
     * @param array $shown every picture is added to this list with its URL as written
     * @return list<array{0:array, 1:string}>|null
     */
    private function candidates(string $value, array &$shown): ?array
    {
        $srcset = [];
        foreach (explode(',', $value) as $candidate) {
            $parts = preg_split('/[ \t\n\r\f]+/', trim($candidate, self::SPACE)) ?: [];
            $located = count($parts) <= 2 ? $this->locator->fromUrl($parts[0]) : null;
            if ($located === null || !preg_match('/^(?:|\d+w|\d+(?:\.\d+)?x)$/', $parts[1] ?? '')) {
                return null;
            }
            $srcset[] = [$located, $parts[1] ?? ''];
            $shown[] = [$located, $parts[0]];
        }
        return $srcset;
    }

    /**
     * The `<source>` elements for a picture: one per format that has a copy of everything it shows.
     *
     * @param array<string,mixed> $picture
     * @param list<string> $formats
     * @return string
     */
    private function sources(array $picture, array $formats): string
    {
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
