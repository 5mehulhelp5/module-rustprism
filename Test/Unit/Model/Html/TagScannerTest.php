<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Html;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Html\TagScanner;

/**
 * Which tags of a page the scanner reports, where, and with which attributes.
 */
class TagScannerTest extends TestCase
{
    private function traps(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/Fixture/html/traps.html');
    }

    /**
     * @param string $html
     * @param list<string> $names
     * @return list<array<string, mixed>>
     */
    private function scan(string $html, array $names = ['img'], array $containers = []): array
    {
        return (new TagScanner())->scan($html, $names, $containers);
    }

    /**
     * @param string $html
     * @return list<string> the alt of every reported img, with `(p)` inside a picture and `(d)` when in doubt
     */
    private function alts(string $html): array
    {
        return array_map(
            static fn (array $tag): string => ($tag['attributes']['alt'] ?? '-')
                . ($tag['inPicture'] ? '(p)' : '') . ($tag['doubtful'] ? '(d)' : ''),
            $this->scan($html)
        );
    }

    public function testTheTrapCorpusGivesExactlyTheRealImgTags(): void
    {
        $this->assertSame([
            'T01', 'T03', 'T05 a > b', 'T06', 'T07', 'T08', 'T09(p)', 'T10(p)', 'T11(p)', 'T16', 'T17', 'T18', 'T19',
            'T20', 'T21', 'T22', 'T25', 'T27', 'T29', 'T33', 'T34', 'T35', 'T37', 'T40', 'T41', 'T42', 'T45', 'T51/',
            'T52(d)', 'T53', 'T54', 'T55', 'T59', 'T60(p)', 'T61', 'T62', 'T63', 'T26(p)', 'T64(p)', 'T32(p)(d)',
        ], $this->alts($this->traps()));
    }

    public function testEveryReportedTagIsAtItsExactBytes(): void
    {
        $html = $this->traps();

        foreach ($this->scan($html, ['img', 'link']) as $tag) {
            $bytes = substr($html, $tag['start'], $tag['end'] - $tag['start']);
            $this->assertSame('<' . $tag['name'], strtolower(substr($bytes, 0, 1 + strlen($tag['name']))));
            $this->assertSame('>', substr($bytes, -1));
            if (!$tag['doubtful']) {
                $this->assertSame(1, substr_count($bytes, '<'), $bytes);
                $this->assertStringContainsString((string) ($tag['attributes']['alt'] ?? ''), $bytes);
            }
        }
    }

    public function testAttributesAreReadAsABrowserReadsThem(): void
    {
        $tags = [];
        foreach ($this->scan($this->traps()) as $tag) {
            $tags[$tag['attributes']['alt'] ?? '-'] = $tag['attributes'];
        }

        $this->assertSame(
            ['alt' => 'T05 a > b', 'title' => 'x>y', 'src' => '/media/wysiwyg/a.jpg'],
            $tags['T05 a > b']
        );
        $this->assertSame(['src' => '/media/wysiwyg/a.jpg', 'alt' => 'T06', 'width' => '300'], $tags['T06']);
        $this->assertSame(['src' => '/media/wysiwyg/a.jpg', 'alt' => 'T07', 'loading' => 'eager'], $tags['T07']);
        $this->assertSame('/media/wysiwyg/a.jpg?v=2&amp;x=1', $tags['T18']['src'], 'values are as written');
        $this->assertSame(
            ['src' => '/media/wysiwyg/a.jpg', 'alt' => 'T27', 'loading' => 'eager'],
            $tags['T27'],
            'the first of a name counts'
        );
        $this->assertSame("multi\n   line", $tags['T35']['class']);
        $this->assertSame(['src' => '/media/wysiwyg/a.jpg', 'alt' => 'T45', 'data-x' => ''], $tags['T45']);
        $this->assertSame(['alt' => 'T53', 'src' => '/media/wysiwyg/a.jpg'], $tags['T53']);
        $this->assertSame(['src' => '/media/wysiwyg/a.jpg', 'alt' => 'T54'], $tags['T54']);
        $this->assertSame('', $tags['T59']['data-rustprism-skip']);
        $this->assertArrayHasKey('<p', $tags['T32']);
    }

    public function testOtherTagsAreReportedWhenAskedFor(): void
    {
        $links = $this->scan($this->traps(), ['link']);

        $this->assertCount(1, $links);
        $this->assertSame(
            ['rel' => 'preload', 'as' => 'image', 'type' => 'image/jpeg', 'href' => '/media/wysiwyg/hero.jpg'],
            $links[0]['attributes']
        );
        $this->assertSame([], $this->scan($this->traps(), []));
    }

    public function testInputThatEndsInTheMiddleOfAnythingEndsTheScan(): void
    {
        $img = '<img src="/media/a.jpg" alt="first">';
        foreach ([
            '<img src="/media/b.jpg', '<img src=', '<img src', '<img', '<', '</', '</div', '<!', '<!--', '<!-- x --',
            '<script>var a = 1;', '<script', '<style>p{}', '<textarea>x', '<template><img src="x">', '<title>',
            '<div title="x', "<div title='x", '<?php', '<![CDATA[', '<plaintext><img src="x" alt="never">',
            '<script><!--<script></script>', "<\0", '<a <', '<img alt="x"<',
        ] as $ending) {
            $this->assertSame(['first'], $this->alts($img . $ending), $ending);
            $this->assertSame(['first'], $this->alts($img . $ending . '<img src="/media/c.jpg" alt="'), $ending);
        }
        $this->assertSame([], $this->alts(''));
        $this->assertSame([], $this->alts('no tags at all'));
        $this->assertSame([], $this->alts('<<<<>>>> < > <1 <- </ > <=>'));
    }

    public function testEveryPrefixOfTheCorpusIsScannedWithoutErrorAndNeverReportsMoreThanTheWhole(): void
    {
        $html = $this->traps();
        $scanner = new TagScanner();
        $whole = array_column($scanner->scan($html, ['img']), 'start');

        $end = strlen($html);
        for ($length = 0; $length <= $end; $length += 7) {
            $starts = array_column($scanner->scan(substr($html, 0, $length), ['img']), 'start');
            $this->assertSame($starts, array_slice($whole, 0, count($starts)), 'prefix of ' . $length . ' bytes');
        }
    }

    public function testNoiseNeverLoopsOrThrows(): void
    {
        $alphabet = ['<', '>', '/', '"', "'", '=', '-', '!', ' ', "\n", 'img', 'script', 'picture', 'template', 'a', '?',
            'style', 'src', '<!--', '-->', '</', "\0", "\xff", 'é'];
        $seed = 20240229;
        $next = static function (int $below) use (&$seed): int {
            $seed = ($seed * 1103515245 + 12345) % 2147483648;
            return intdiv($seed, 65536) % $below;
        };
        $scanner = new TagScanner();
        for ($n = 0; $n < 400; $n++) {
            $html = '';
            for ($k = 1 + $next(120); $k > 0; $k--) {
                $html .= $alphabet[$next(count($alphabet))];
            }
            $last = -1;
            foreach ($scanner->scan($html, ['img', 'picture', 'a']) as $tag) {
                $this->assertGreaterThan($last, $tag['start']);
                $this->assertGreaterThan($tag['start'], $tag['end']);
                $this->assertLessThanOrEqual(strlen($html), $tag['end']);
                $last = $tag['start'];
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testScriptContentFollowsTheRulesOfScripts(): void
    {
        $img = '<img alt="after">';
        foreach ([
            '<script>a</script>',
            '<script>"</script"</script>',
            '<script><!-- </script>',
            '<script><!-- <script> </script> --></script>',
            '<script><!-- <script> </script> <script> </script> --> </script>',
            '<script><!--<script>--></script>',
            '<script><!--> <script> </script>',
            "<script>// <img alt=\"in\"> </scriptx> </script\t>",
            '<SCRIPT type="text/x-magento-init">{"a":"<img alt=\"in\">"}</ScRiPt>',
        ] as $script) {
            $this->assertSame(['after'], $this->alts($script . $img), $script);
        }
        $this->assertSame([], $this->alts('<script><!-- <script> </script>' . $img), 'the script never ends');
    }

    public function testAPageOfManyTagsIsScannedInOnePassQuickly(): void
    {
        $block = '<div class="item" data-mage-init=\'{"a":{"b":">"}}\'><a href="/x.html"><img src="/media/x.jpg" alt="x"></a>'
            . '<span>text &amp; more</span><script>var a = "<img>";</script></div>' . "\n";
        $html = '<html><body>' . str_repeat($block, 5000) . '</body></html>';

        $start = microtime(true);
        $tags = $this->scan($html);

        $this->assertCount(5000, $tags);
        $this->assertLessThan(2.0, microtime(true) - $start, strlen($html) . ' bytes');
    }

    public function testATagKnowsWhetherAContainerIsOpenAroundIt(): void
    {
        $html = '<img alt="before"><div class="g" data-gallery-role="gallery-placeholder"><img alt="direct">'
            . '<div><div><img alt="nested"></div></div><br><p><img alt="deeper"></p></div><img alt="after">'
            . '<SECTION DATA-GALLERY-ROLE><img alt="capitals"></SECTION><img alt="after capitals">'
            . '<span data-role="gallery"><img alt="another attribute"></span>'
            . '<input data-gallery-role="x"><img alt="behind a tag without content">'
            . '<template><div data-gallery-role="t"></template><img alt="behind a template">'
            . '<script>var s = "<div data-gallery-role=\'s\'>";</script><img alt="behind a script">'
            . '<ul data-gallery-role="open"><li><img alt="in a container that never ends">';
        $inside = [];
        foreach ($this->scan($html, ['img'], ['data-gallery-role']) as $tag) {
            $inside[$tag['attributes']['alt']] = $tag['inContainer'];
        }

        $this->assertSame([
            'before' => false, 'direct' => true, 'nested' => true, 'deeper' => true, 'after' => false,
            'capitals' => true, 'after capitals' => false, 'another attribute' => false,
            'behind a tag without content' => false, 'behind a template' => false, 'behind a script' => false,
            'in a container that never ends' => true,
        ], $inside);
    }

    public function testWithoutContainerAttributesNoTagIsInsideOne(): void
    {
        $html = '<div data-gallery-role="x"><img alt="a"></div>';

        $this->assertSame([false], array_column($this->scan($html), 'inContainer'));
        $this->assertSame([false], array_column($this->scan($html, ['img'], ['data-other']), 'inContainer'));
        $this->assertSame(
            [true],
            array_column($this->scan($html, ['img'], ['data-other', 'data-gallery-role']), 'inContainer')
        );
    }

    public function testFollowingContainersChangesNothingElseAboutTheTags(): void
    {
        $html = (string) file_get_contents(dirname(__DIR__, 2) . '/Fixture/html/traps.html');
        $strip = static fn (array $tags): array => array_map(static function (array $tag): array {
            unset($tag['inContainer']);
            return $tag;
        }, $tags);

        $this->assertSame(
            $strip($this->scan($html, ['img', 'link'])),
            $strip($this->scan($html . '<p data-gallery-role></p>', ['img', 'link'], ['data-gallery-role']))
        );
    }
}
