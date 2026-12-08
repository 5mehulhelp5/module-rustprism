<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Html;

use Storeframe\Rustprism\Model\Copy\Locator;
use Storeframe\Rustprism\Model\Copy\Settings;

/**
 * Offers the copies of the background pictures that a `<style>` element of a page names.
 *
 * A declaration `background-image: url(…)` or `background: … url(…) …` with one media picture that
 * has a good copy stays as it is and gets a second declaration right behind it:
 * `background-image: image-set(url(copy) type("image/…"), url(original))`, one copy per format, the
 * smaller format first. A browser that knows `image-set()` with `type()` loads the first copy it can
 * show; any other browser drops the second declaration and loads the original as before. Each
 * browser loads one file.
 *
 * Left exactly as they are: a declaration with more than one picture or with a function next to the
 * picture (a gradient, a colour function, another layer), a URL that is no plain URL of a media
 * picture, a picture without a good copy, a picture named by an image preload of the page that stays
 * as it is, and a declaration that already has its second declaration (a second pass changes
 * nothing). Style attributes and style sheets in files are not read.
 */
class Backgrounds
{
    /**
     * One declaration: the property, what stands before the picture, the picture, what stands after
     * it, and `!important`. Nothing in it may hold a bracket, a quote, a comma or a backslash except
     * the one `url(…)`.
     */
    private const DECLARATION = '~(?<![\w-])background(-image)?\s*:([^;{}"\'()\\\\,!:]*)'
        . 'url\(\s*(["\']?)([^"\'()\s\\\\]+)\3\s*\)([^;{}"\'()\\\\,!:]*)(!\s*important\s*)?(?=[;}])~i';

    /**
     * @param Locator $locator
     */
    public function __construct(
        private readonly Locator $locator
    ) {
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
    public function styles(string $html, array &$tags, array $formats, array $preloaded): array
    {
        $changed = [];
        foreach ($tags as $index => $tag) {
            $type = strtolower(trim($tag['attributes']['type'] ?? 'text/css', " \t\n\r\f"));
            if ($tag['name'] !== 'style' || $tag['doubtful'] || $tag['inContainer'] || $type !== 'text/css') {
                continue;
            }
            $until = stripos($html, '</style', $tag['end']);
            if ($until === false) {
                continue;
            }
            $css = substr($html, $tag['end'], $until - $tag['end']);
            $offered = $this->offered($css, $formats, $preloaded);
            if ($offered !== $css) {
                $changed[$index] = substr($html, $tag['start'], $tag['end'] - $tag['start']) . $offered;
                $tags[$index]['until'] = $until;
            }
        }
        return $changed;
    }

    /**
     * The text of a `<style>` element with the copies of its background pictures offered.
     *
     * @param string $css
     * @param list<string> $formats
     * @param array<string,true> $preloaded the pictures an image preload of the page names
     * @return string
     */
    public function offered(string $css, array $formats, array $preloaded): string
    {
        if ($formats === [] || stripos($css, 'url(') === false) {
            return $css;
        }
        $pieces = [];
        $from = 0;
        $at = 0;
        while (preg_match(self::DECLARATION, $css, $found, PREG_OFFSET_CAPTURE, $at)) {
            $at = $found[0][1] + strlen($found[0][0]);
            $longhand = $found[1][0] !== '';
            if ($longhand && trim($found[2][0] . $found[5][0]) !== '') {
                continue;
            }
            $set = $this->set($found[4][0], $formats, $preloaded);
            if ($set === null) {
                continue;
            }
            $added = ';background-image:' . $set . (($found[6][0] ?? '') === '' ? '' : ' !important');
            if (substr_compare($css, $added, $at, strlen($added)) === 0) {
                continue;
            }
            $pieces[] = substr($css, $from, $at - $from) . $added;
            $from = $at;
        }
        return $pieces === [] ? $css : implode('', $pieces) . substr($css, $from);
    }

    /**
     * The `image-set()` for a picture: its copies and the picture itself; null when it stays alone.
     *
     * @param string $url the URL as written
     * @param list<string> $formats
     * @param array<string,true> $preloaded
     * @return string|null
     */
    private function set(string $url, array $formats, array $preloaded): ?string
    {
        $located = $this->locator->fromUrl($url);
        if ($located === null || isset($preloaded['url ' . $url]) || isset($preloaded['path ' . $located['path']])) {
            return null;
        }
        $copies = [];
        foreach ($formats as $format) {
            if ($this->locator->offered($located['path'], $format)) {
                $copies[] = 'url("' . $this->locator->copyUrl($located, $format) . '") type("'
                    . Settings::MIME[$format] . '")';
            }
        }
        return $copies === [] ? null : 'image-set(' . implode(',', $copies) . ',url("' . $url . '"))';
    }
}
