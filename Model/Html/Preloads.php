<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Html;

use Storeframe\Rustprism\Model\Copy\Locator;
use Storeframe\Rustprism\Model\Copy\Settings;

/**
 * The image preloads of a page (`<link rel="preload" as="image">`) and the pictures they name.
 *
 * A preload follows its picture: when every picture it names has a copy, and every `<img>` that shows
 * one of them is wrapped with that same format first, the preload names the copies and their type, so
 * the browser loads one file and not two. A preload that already has a `type`, that names anything
 * else or that is written in a doubtful way stays as it is; the pictures it names are then left alone
 * (Model/Html/ImgRewriter).
 */
class Preloads
{
    private const SPACE = " \t\n\r\f";

    /**
     * @param Locator $locator
     */
    public function __construct(
        private readonly Locator $locator
    ) {
    }

    /**
     * The image preloads that follow their pictures to the copies: the new tag by its index in the tags.
     *
     * @param string $html
     * @param list<array<string,mixed>> $tags
     * @param list<string> $formats
     * @param callable $picture what an `<img>` tag shows when it can be wrapped, null when it stays
     * @return array<int, string>
     */
    public function moved(string $html, array $tags, array $formats, callable $picture): array
    {
        $moved = [];
        foreach ($formats === [] ? [] : $tags as $index => $tag) {
            $named = $this->pictures($tag);
            $format = $named === null ? null : $this->complete(array_column($named['shown'], 0), $formats);
            if ($format === null || !$this->followed($tags, $named['shown'], $format, $formats, $picture)) {
                continue;
            }
            $values = $this->values($tag['attributes'], $named, $format);
            if (strpbrk(implode('', $values), '"\'<>&') !== false) {
                // cannot happen: the locator only answers URLs of plain characters
                continue;
            }
            $link = substr($html, $tag['start'], $tag['end'] - $tag['start']);
            $moved[$index] = $this->valued($link, $values, ' type="' . Settings::MIME[$format] . '"');
        }
        return $moved;
    }

    /**
     * The pictures an image preload names, when it is one that can follow them; null otherwise.
     *
     * @param array<string,mixed> $tag
     * @return array|null the pictures with their URLs as written (shown) and those of the srcset
     */
    private function pictures(array $tag): ?array
    {
        $attributes = $tag['attributes'];
        if (!$this->imagePreload($tag) || $tag['doubtful'] || isset($attributes['type'])) {
            return null;
        }
        $shown = [];
        if (isset($attributes['href'])) {
            $located = $this->locator->fromUrl($attributes['href']);
            if ($located === null) {
                return null;
            }
            $shown[] = [$located, trim($attributes['href'], self::SPACE)];
        }
        $srcset = isset($attributes['imagesrcset']) ? $this->candidates($attributes['imagesrcset'], $shown) : [];
        return $srcset === null || $shown === [] ? null : ['shown' => $shown, 'srcset' => $srcset];
    }

    /**
     * The new values of the attributes of a preload that names copies.
     *
     * @param array<string,string> $attributes
     * @param array $named what pictures() answered
     * @param string $format
     * @return array<string, string>
     */
    private function values(array $attributes, array $named, string $format): array
    {
        $values = [];
        if (isset($attributes['href'])) {
            $values['href'] = $this->locator->copyUrl($named['shown'][0][0], $format);
        }
        $copies = [];
        foreach ($named['srcset'] as [$located, $descriptor]) {
            $copies[] = $this->locator->copyUrl($located, $format) . ($descriptor === '' ? '' : ' ' . $descriptor);
        }
        return $values + ($copies === [] ? [] : ['imagesrcset' => implode(', ', $copies)]);
    }

    /**
     * Whether a tag is an image preload.
     *
     * @param array<string,mixed> $tag
     * @return bool
     */
    private function imagePreload(array $tag): bool
    {
        $attributes = $tag['attributes'];
        $relations = preg_split('/[ \t\n\r\f]+/', strtolower($attributes['rel'] ?? '')) ?: [];
        return $tag['name'] === 'link' && strtolower(trim($attributes['as'] ?? '', self::SPACE)) === 'image'
            && in_array('preload', $relations, true);
    }

    /**
     * The first format in which every one of some pictures has a good copy; null when there is none.
     *
     * @param list<array> $pictures what fromUrl() answered
     * @param list<string> $formats
     * @return string|null
     */
    private function complete(array $pictures, array $formats): ?string
    {
        foreach ($formats as $format) {
            foreach ($pictures as $located) {
                if (!$this->locator->offered($located['path'], $format)) {
                    continue 2;
                }
            }
            return $format;
        }
        return null;
    }

    /**
     * Whether the pictures a preload names are shown by `<img>` tags that all get that format first.
     *
     * One `<img>` that shows such a picture and stays as it is, or that gets another format first,
     * would make the browser load the copy and the original.
     *
     * @param list<array<string,mixed>> $tags
     * @param array $shown the pictures of the preload, each with its URL as written
     * @param string $format
     * @param list<string> $formats
     * @param callable $picture
     * @return bool
     */
    private function followed(array $tags, array $shown, string $format, array $formats, callable $picture): bool
    {
        $named = [];
        foreach ($shown as [$located, $url]) {
            $named['url ' . $url] = true;
            $named['path ' . $located['path']] = true;
        }
        $some = false;
        foreach ($tags as $tag) {
            if ($tag['name'] !== 'img' || array_intersect_key($this->names($tag['attributes']), $named) === []) {
                continue;
            }
            $wrapped = $picture($tag);
            $all = $wrapped === null ? [] : [$wrapped['src'], ...array_column($wrapped['srcset'] ?? [], 0)];
            if ($wrapped === null || $this->complete($all, $formats) !== $format) {
                return false;
            }
            $some = true;
        }
        return $some;
    }

    /**
     * What the `src` and the `srcset` of an `<img>` name: URLs as written, and media paths.
     *
     * @param array<string,string> $attributes
     * @return array<string, true>
     */
    private function names(array $attributes): array
    {
        $urls = [trim($attributes['src'] ?? '', self::SPACE)];
        foreach (explode(',', $attributes['srcset'] ?? '') as $candidate) {
            $urls[] = (string) strtok(trim($candidate, self::SPACE), self::SPACE);
        }
        $named = [];
        foreach (array_filter($urls, 'strlen') as $url) {
            $named['url ' . $url] = true;
            $located = $this->locator->fromUrl($url);
            if ($located !== null) {
                $named['path ' . $located['path']] = true;
            }
        }
        return $named;
    }

    /**
     * A tag with the values of some of its attributes replaced and text added behind its name.
     *
     * The rest of the tag stays byte for byte.
     *
     * @param string $tag the tag as written, not doubtful
     * @param array<string,string> $values new values by attribute name
     * @param string $added
     * @return string
     */
    private function valued(string $tag, array $values, string $added): string
    {
        $at = (int) strcspn($tag, self::SPACE . '/>');
        $out = substr($tag, 0, $at) . $added;
        $attribute = '~\G([\s/]*)([^\s/>=]+)(?:(\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s>]*))?~';
        while (preg_match($attribute, $tag, $found, 0, $at)) {
            $name = strtolower($found[2]);
            $out .= isset($values[$name], $found[4])
                ? $found[1] . $found[2] . $found[3] . '"' . $values[$name] . '"'
                : $found[0];
            $at += strlen($found[0]);
        }
        return $out . substr($tag, $at);
    }

    /**
     * The pictures an image preload of the page names: URLs as written, and media paths.
     *
     * @param list<array<string,mixed>> $tags
     * @param array<int,string> $moved the preloads that name copies and hold no picture back
     * @return array<string, true>
     */
    public function named(array $tags, array $moved): array
    {
        $named = [];
        foreach ($tags as $index => $tag) {
            $attributes = $tag['attributes'];
            if (isset($moved[$index]) || !$this->imagePreload($tag)) {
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
     * The pictures of a `srcset` with their descriptors.
     *
     * Null when one of them is no media picture that gets copies or is not written plainly.
     *
     * @param string $value the attribute as written
     * @param array $shown every picture is added to this list with its URL as written
     * @return list<array{0:array, 1:string}>|null
     */
    public function candidates(string $value, array &$shown): ?array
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
}
