<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Html;

use Psr\Log\LoggerInterface;
use Storeframe\Rustprism\Api\WorkListInterface;
use Storeframe\Rustprism\Model\Copy\Locator;
use Storeframe\Rustprism\Model\Copy\Settings;

/**
 * Offers the finished copies of a page's pictures to the browsers that read them.
 *
 * An `<img>` whose picture has a finished copy becomes
 * `<picture data-rustprism><source type="image/…" srcset="…copy…"><img …></picture>`: one source per
 * format that is finished, the smaller format first, and the `<img>` itself byte for byte as it was.
 * A browser that cannot show a format takes the next source or the `<img>`. An `<img>` with a `srcset`
 * gets a source only for a format in which every picture of that `srcset` is finished; the source
 * then lists the copies with the same descriptors and the same `sizes`. Nothing else is added, and no
 * byte outside the wrapped tags changes.
 *
 * Left exactly as they are: an `<img>` inside any `<picture>` (which also makes a second pass change
 * nothing), inside a script, template, noscript, textarea or comment (Model/Html/TagScanner), with one of
 * the attributes that say a script sets its picture or that opt it out, without a `src` that is a
 * plain URL of a media picture (a query string, another host, a data URI, a folder that gets no
 * copies), named by an image preload of the page, written in a way that leaves any doubt, and every
 * picture whose copy is not finished.
 *
 * The work list is read once for the whole page, and no file is looked at. Pictures the list does not
 * know can be added to it, a limited number per page, in one statement that can never fail the page.
 */
class ImgRewriter
{
    /** The attribute that marks a picture element as made here. */
    public const MARKER = 'data-rustprism';

    /** An `<img>` with one of these is set by a script, or opted out. */
    public const SKIP_ATTRIBUTES = ['data-src', 'data-srcset', 'data-lazy', 'data-bind', ':src', 'x-bind:src',
        'data-rustprism-skip'];

    /** Pictures one page may add to the work list. */
    public const QUEUE_PER_PAGE = 50;

    private const SPACE = " \t\n\r\f";

    /**
     * @var list<array{start:int, decision:string}> what was decided for every `<img>` of the last page
     */
    private array $decisions = [];

    /**
     * @param TagScanner $scanner
     * @param Locator $locator
     * @param WorkListInterface $workList
     * @param Settings $settings
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly TagScanner $scanner,
        private readonly Locator $locator,
        private readonly WorkListInterface $workList,
        private readonly Settings $settings,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * The page with its finished copies offered.
     *
     * @param string $html a whole HTML document
     * @param bool $queue whether pictures the work list does not know are added to it
     * @return string
     */
    public function rewrite(string $html, bool $queue = false): string
    {
        $this->decisions = [];
        $formats = $this->settings->formats();
        if ($formats === []) {
            return $html;
        }
        $tags = $this->scanner->scan($html, ['img', 'link']);
        $preloaded = $this->preloaded($tags);
        $candidates = [];
        $paths = [];
        foreach ($tags as $tag) {
            if ($tag['name'] !== 'img') {
                continue;
            }
            $picture = $this->picture($tag, $preloaded);
            if (is_string($picture)) {
                $this->decisions[] = ['start' => $tag['start'], 'decision' => $picture];
                continue;
            }
            $candidates[] = $picture + ['start' => $tag['start'], 'end' => $tag['end']];
            foreach ($picture['needs'] as $path) {
                $paths[$path] = true;
            }
        }
        if ($candidates === []) {
            return $html;
        }
        $paths = array_map('strval', array_keys($paths));
        $states = $this->workList->states($paths, $formats);
        if ($queue) {
            $this->queue($paths, $states, $formats);
        }
        $pieces = [];
        $from = 0;
        foreach ($candidates as $picture) {
            $sources = $this->sources($picture, $states, $formats);
            $this->decisions[] = ['start' => $picture['start'],
                'decision' => $sources === '' ? 'not-finished' : 'offered'];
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
     * What was decided for every `<img>` of the last page, by the offset of the tag: `offered`,
     * `not-finished`, or why the tag was left alone.
     *
     * @return list<array{start:int, decision:string}>
     */
    public function decisions(): array
    {
        $decisions = $this->decisions;
        usort($decisions, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        return $decisions;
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
     * What an `<img>` shows, when it is one whose copies may be offered; otherwise why it is left alone.
     *
     * @param array<string,mixed> $tag
     * @param array<string,true> $preloaded
     * @return array{src:array, srcset:list<array{0:array, 1:string}>|null, sizes:string, needs:list<string>}|string
     */
    private function picture(array $tag, array $preloaded): array|string
    {
        if ($tag['inPicture']) {
            return 'in-picture';
        }
        if ($tag['doubtful']) {
            return 'doubtful';
        }
        $attributes = $tag['attributes'];
        foreach (self::SKIP_ATTRIBUTES as $name) {
            if (isset($attributes[$name])) {
                return 'attribute ' . $name;
            }
        }
        if (!isset($attributes['src']) || trim($attributes['src'], self::SPACE) === '') {
            return 'no-src';
        }
        $src = $this->locator->fromUrl($attributes['src']);
        if ($src === null) {
            return 'not-a-media-picture';
        }
        $shown = [[$src, trim($attributes['src'], self::SPACE)]];
        $srcset = null;
        $sizes = '';
        if (isset($attributes['srcset'])) {
            $srcset = [];
            foreach (explode(',', $attributes['srcset']) as $candidate) {
                $parts = preg_split('/[ \t\n\r\f]+/', trim($candidate, self::SPACE)) ?: [];
                $located = count($parts) <= 2 ? $this->locator->fromUrl($parts[0]) : null;
                if ($located === null || !preg_match('/^(?:|\d+w|\d+(?:\.\d+)?x)$/', $parts[1] ?? '')) {
                    return 'srcset';
                }
                $srcset[] = [$located, $parts[1] ?? ''];
                $shown[] = [$located, $parts[0]];
            }
            $sizes = $attributes['sizes'] ?? '';
            if (strpbrk($sizes, '"<>') !== false) {
                return 'sizes';
            }
        }
        foreach ($shown as [$located, $url]) {
            if (isset($preloaded['url ' . $url]) || isset($preloaded['path ' . $located['path']])) {
                return 'preloaded';
            }
        }
        return ['src' => $src, 'srcset' => $srcset, 'sizes' => $sizes,
            'needs' => array_values(array_unique(array_map(static fn (array $s): string => $s[0]['path'], $shown)))];
    }

    /**
     * The `<source>` elements for a picture: one per format that is finished for everything it shows.
     *
     * @param array<string,mixed> $picture
     * @param array<string,array<string,string>> $states
     * @param list<string> $formats
     * @return string
     */
    private function sources(array $picture, array $states, array $formats): string
    {
        $done = static fn (array $located, string $format): bool
            => ($states[$located['path']][$format] ?? null) === WorkListInterface::STATE_DONE;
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

    /**
     * Adds pictures the work list does not know in every format; whatever goes wrong, the page goes on.
     *
     * @param list<string> $paths
     * @param array<string,array<string,string>> $states
     * @param list<string> $formats
     * @return void
     */
    private function queue(array $paths, array $states, array $formats): void
    {
        $unknown = [];
        foreach ($paths as $path) {
            if (count($states[$path] ?? []) < count($formats)) {
                $unknown[] = $path;
                if (count($unknown) >= self::QUEUE_PER_PAGE) {
                    break;
                }
            }
        }
        if ($unknown === []) {
            return;
        }
        try {
            $this->workList->add($unknown, $formats);
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Rustprism: pictures of a page could not be added to the work list: ' . $e->getMessage()
            );
        }
    }
}
