<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Html;

use Storeframe\Rustprism\Model\Copy\Locator;

/**
 * Tells the product gallery which of its pictures have copies.
 *
 * The gallery script builds its pictures from data in the page: a list of items, each with the URLs
 * `thumb`, `img` and `full`. One cached page goes to every browser, so the data cannot name a copy:
 * a browser that cannot show the format would show nothing. Instead a URL whose picture has a copy
 * gets a mark behind it, `#rp=<formats>,<length>`: `a` for AVIF and `w` for WebP, and the length of
 * the URL up to the media directory, behind which the copy folder goes. The module's script on the
 * gallery reads the mark and names the copy the browser can show (web/js/gallery-copies.js).
 *
 * A mark is the fragment of the URL. A browser does not send it, so anything that loads a marked URL
 * without knowing the mark loads the original, as before.
 *
 * Only the values of the keys `thumb`, `img` and `full` are looked at, the shape of a gallery item,
 * and only a plain URL of a media picture gets a mark. Nothing else of the text changes, and a text
 * that is marked already is not marked again.
 */
class GalleryData
{
    /** The start of the mark; the script knows the same text. */
    public const MARK = '#rp=';

    /** The letter of each format in a mark. */
    public const LETTERS = ['avif' => 'a', 'webp' => 'w'];

    /**
     * The class of the picture the core gallery shows until its script has started. It is an image
     * of the page like any other and the first one a visitor sees of a product, so while the gallery
     * is offered copies it is treated as one, although it stands in the gallery's container.
     */
    public const PLACEHOLDER = 'gallery-placeholder__image';

    /** The type of a script element that holds data for the page's scripts. */
    public const DATA_SCRIPT = 'text/x-magento-init';

    /**
     * The hidden picture the gallery's script reads the browser's choice of format from: the browser
     * takes the first source whose type it can show. Nothing is loaded for it.
     */
    public const PROBE = '<picture data-rustprism-probe hidden><source type="image/avif" srcset="data:image/avif,a">'
        . '<source type="image/webp" srcset="data:image/webp,a"><img alt="" src="data:,"></picture>';

    /**
     * A gallery key with a string value that holds no quote and no backslash but the one of `\/`.
     */
    private const ITEM_URL = '~"(?:thumb|img|full)"\s*:\s*"((?:[^"\\\\]|\\\\/)+)(?=")~';

    /**
     * @param Locator $locator
     */
    public function __construct(
        private readonly Locator $locator
    ) {
    }

    /**
     * Whether an `<img>` is the picture the core gallery shows before its script starts.
     *
     * @param array<string,mixed> $tag
     * @return bool
     */
    public function placeholder(array $tag): bool
    {
        $classes = preg_split('/[ \t\n\r\f]+/', $tag['attributes']['class'] ?? '') ?: [];
        return in_array(self::PLACEHOLDER, $classes, true);
    }

    /**
     * The data scripts of a page whose gallery pictures get their marks: start tag and new text.
     *
     * A script that is written in a doubtful way or that stands in a container is left alone. The
     * first one that changes gets the hidden picture in front of it.
     *
     * @param string $html
     * @param list<array<string,mixed>> $tags every script tag that changes gets `until`, where its text ends
     * @param list<string> $formats
     * @return array<int, string> by the index of the tag
     */
    public function scripts(string $html, array &$tags, array $formats): array
    {
        $changed = [];
        foreach ($tags as $index => $tag) {
            $type = strtolower(trim($tag['attributes']['type'] ?? '', " \t\n\r\f"));
            if ($tag['name'] !== 'script' || $tag['doubtful'] || $tag['inContainer'] || $type !== self::DATA_SCRIPT) {
                continue;
            }
            $until = stripos($html, '</script', $tag['end']);
            if ($until === false) {
                continue;
            }
            $text = substr($html, $tag['end'], $until - $tag['end']);
            $marked = $this->marked($text, $formats);
            if ($marked !== $text) {
                $changed[$index] = ($changed === [] ? self::PROBE : '')
                    . substr($html, $tag['start'], $tag['end'] - $tag['start']) . $marked;
                $tags[$index]['until'] = $until;
            }
        }
        return $changed;
    }

    /**
     * The text of a data script with the pictures of gallery items marked.
     *
     * @param string $text
     * @param list<string> $formats
     * @return string
     */
    public function marked(string $text, array $formats): string
    {
        if ($formats === [] || !preg_match_all(self::ITEM_URL, $text, $found, PREG_OFFSET_CAPTURE)) {
            return $text;
        }
        $pieces = [];
        $from = 0;
        foreach ($found[1] as [$written, $at]) {
            $mark = $this->mark(str_replace('\\/', '/', $written), $formats);
            if ($mark === '') {
                continue;
            }
            $end = $at + strlen($written);
            $pieces[] = substr($text, $from, $end - $from) . $mark;
            $from = $end;
        }
        return $pieces === [] ? $text : implode('', $pieces) . substr($text, $from);
    }

    /**
     * The mark for a URL; '' when its picture has no copy or it is no plain URL of a media picture.
     *
     * @param string $url
     * @param list<string> $formats
     * @return string
     */
    private function mark(string $url, array $formats): string
    {
        $located = $this->locator->fromUrl($url);
        if ($located === null || $located['prefix'] . $located['rest'] !== $url) {
            return '';
        }
        $letters = '';
        foreach ($formats as $format) {
            if (isset(self::LETTERS[$format]) && $this->locator->offered($located['path'], $format)) {
                $letters .= self::LETTERS[$format];
            }
        }
        return $letters === '' ? '' : self::MARK . $letters . ',' . strlen($located['prefix']);
    }
}
