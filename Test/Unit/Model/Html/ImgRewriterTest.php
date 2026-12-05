<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Html;

use Magento\Framework\Filesystem;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Storeframe\Rustprism\Model\Copy\Locator;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\Html\ImgRewriter;
use Storeframe\Rustprism\Model\Html\TagScanner;
use Storeframe\Rustprism\Model\WorkList;
use Storeframe\Rustprism\Test\Unit\Fixture\FixedClock;
use Storeframe\Rustprism\Test\Unit\Fixture\MemoryCache;
use Storeframe\Rustprism\Test\Unit\Fixture\MemoryWorkList;
use Storeframe\Rustprism\Test\Unit\Fixture\Shop;

/**
 * Which pictures of a page get their copies offered, how, and that nothing else changes.
 */
class ImgRewriterTest extends TestCase
{
    private const WEBP_A = '<source type="image/webp" srcset="/media/rustprism/wysiwyg/a.jpg.webp">';

    /**
     * @var MemoryWorkList
     */
    private MemoryWorkList $table;

    protected function setUp(): void
    {
        $this->table = new MemoryWorkList();
    }

    /**
     * A rewriter whose locator fails the test when it touches a file.
     *
     * @param array<string, mixed> $settings
     * @return ImgRewriter
     */
    private function rewriter(array $settings = []): ImgRewriter
    {
        $settings = Shop::settings($settings);
        $filesystem = $this->createStub(Filesystem::class);
        $touched = new \LogicException('a page never looks at a file');
        $filesystem->method('getDirectoryRead')->willThrowException($touched);
        $filesystem->method('getDirectoryWrite')->willThrowException($touched);
        return new ImgRewriter(
            new TagScanner(),
            new Locator(Shop::stores(), $filesystem, $settings),
            new WorkList($this->table, $settings, new MemoryCache(), new FixedClock()),
            $settings,
            new NullLogger()
        );
    }

    /**
     * Rows in the state `done`.
     *
     * @param string $format
     * @param string ...$paths
     * @return void
     */
    private function done(string $format, string ...$paths): void
    {
        foreach ($paths as $path) {
            $this->table->seed($path, $format, ['state' => 'done']);
        }
    }

    private function page(string $body): string
    {
        return '<!DOCTYPE html><html><head><title>t</title></head><body>' . $body . '</body></html>';
    }

    private function traps(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/Fixture/html/traps.html');
    }

    /**
     * @param ImgRewriter $rewriter
     * @param string $html the page that was rewritten last
     * @return array<string, string> decision by the alt of the img
     */
    private function decisionsByAlt(ImgRewriter $rewriter, string $html): array
    {
        $alts = [];
        foreach ((new TagScanner())->scan($html) as $tag) {
            $alts[$tag['start']] = $tag['attributes']['alt'] ?? '-';
        }
        $decisions = [];
        foreach ($rewriter->decisions() as $decision) {
            $decisions[$alts[$decision['start']]] = $decision['decision'];
        }
        return $decisions;
    }

    public function testAPictureWithAFinishedCopyIsWrappedAndItsTagStaysByteForByte(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        $img = '<img class="b" src="/media/wysiwyg/a.jpg" alt="a &amp; b" width=10 />';

        $this->assertSame(
            $this->page('<p>é <picture data-rustprism>' . self::WEBP_A . $img . '</picture> ü</p>'),
            $this->rewriter()->rewrite($this->page('<p>é ' . $img . ' ü</p>'))
        );
    }

    public function testEveryFinishedFormatGetsATypedSourceTheSmallerFormatFirst(): void
    {
        $settings = [Settings::XML_PATH_FORMATS => 'webp,avif'];
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/b.jpg');
        $this->done('avif', 'wysiwyg/a.jpg', 'wysiwyg/c.jpg');
        $a = '<img src="/media/wysiwyg/a.jpg">';
        $b = '<img src="/media/wysiwyg/b.jpg">';
        $c = '<img src="/media/wysiwyg/c.jpg">';

        $this->assertSame(
            $this->page(
                '<picture data-rustprism><source type="image/avif" srcset="/media/rustprism/wysiwyg/a.jpg.avif">' . self::WEBP_A . $a . '</picture>'
                . '<picture data-rustprism><source type="image/webp" srcset="/media/rustprism/wysiwyg/b.jpg.webp">' . $b . '</picture>'
                . '<picture data-rustprism><source type="image/avif" srcset="/media/rustprism/wysiwyg/c.jpg.avif">' . $c . '</picture>'
            ),
            $this->rewriter($settings)->rewrite($this->page($a . $b . $c))
        );
    }

    public function testAFormatThatIsNotSwitchedOnIsNotOfferedEvenWhenItsCopyIsFinished(): void
    {
        $this->done('avif', 'wysiwyg/a.jpg');
        $page = $this->page('<img src="/media/wysiwyg/a.jpg">');

        $this->assertSame($page, $this->rewriter([Settings::XML_PATH_FORMATS => 'webp'])->rewrite($page));
        $this->assertSame($page, $this->rewriter([Settings::XML_PATH_FORMATS => ''])->rewrite($page));
    }

    public function testOnlyTheStateDoneIsOffered(): void
    {
        foreach (['new', 'skipped', 'failed', 'gone'] as $state) {
            $this->table->seed('wysiwyg/' . $state . '.jpg', 'webp', ['state' => $state]);
        }
        $page = $this->page('<img src="/media/wysiwyg/new.jpg"><img src="/media/wysiwyg/skipped.jpg">'
            . '<img src="/media/wysiwyg/failed.jpg"><img src="/media/wysiwyg/gone.jpg"><img src="/media/wysiwyg/unknown.jpg">');
        $rewriter = $this->rewriter();

        $this->assertSame($page, $rewriter->rewrite($page));
        $this->assertSame(array_fill(0, 5, 'not-finished'), array_column($rewriter->decisions(), 'decision'));
    }

    public function testTheUrlOfTheCopyIsWrittenTheWayTheOriginalsWas(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/my banner.jpg');
        $out = $this->rewriter()->rewrite($this->page(
            '<img src="https://shop.test/media/wysiwyg/a.jpg"><img src="//shop.test/media/wysiwyg/a.jpg">'
            . '<img src=" /media/wysiwyg/my%20banner.jpg ">'
        ));

        $this->assertStringContainsString('srcset="https://shop.test/media/rustprism/wysiwyg/a.jpg.webp"', $out);
        $this->assertStringContainsString('srcset="//shop.test/media/rustprism/wysiwyg/a.jpg.webp"', $out);
        $this->assertStringContainsString('srcset="/media/rustprism/wysiwyg/my%20banner.jpg.webp"', $out);
    }

    public function testAnExistingSrcsetIsMirroredWithItsDescriptorsAndSizesWhenEveryCandidateIsFinished(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/a-600.jpg', 'wysiwyg/a-1200.jpg');
        $img = '<img src="/media/wysiwyg/a.jpg" srcset="/media/wysiwyg/a-600.jpg 600w,/media/wysiwyg/a-1200.jpg  1200w"'
            . ' sizes="(max-width: 600px) 100vw, 600px">';

        $this->assertSame(
            $this->page('<picture data-rustprism><source type="image/webp" srcset="/media/rustprism/wysiwyg/a-600.jpg.webp 600w, '
                . '/media/rustprism/wysiwyg/a-1200.jpg.webp 1200w" sizes="(max-width: 600px) 100vw, 600px">' . $img . '</picture>'),
            $this->rewriter()->rewrite($this->page($img))
        );

        $density = '<img src="/media/wysiwyg/a.jpg" srcset="/media/wysiwyg/a.jpg, /media/wysiwyg/a-1200.jpg 2x">';
        $this->assertStringContainsString(
            '<source type="image/webp" srcset="/media/rustprism/wysiwyg/a.jpg.webp, /media/rustprism/wysiwyg/a-1200.jpg.webp 2x">',
            $this->rewriter()->rewrite($this->page($density))
        );
    }

    public function testASrcsetWithOneUnfinishedCandidateLeavesTheTagAlone(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/a-600.jpg');
        $this->table->seed('wysiwyg/a-1200.jpg', 'webp', ['state' => 'new']);
        $page = $this->page('<img src="/media/wysiwyg/a.jpg" srcset="/media/wysiwyg/a-600.jpg 600w, /media/wysiwyg/a-1200.jpg 1200w">');

        $this->assertSame($page, $this->rewriter()->rewrite($page));
    }

    public function testASrcsetIsMirroredPerFormat(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/b.jpg');
        $this->done('avif', 'wysiwyg/a.jpg');
        $out = $this->rewriter([Settings::XML_PATH_FORMATS => 'avif,webp'])->rewrite(
            $this->page('<img src="/media/wysiwyg/a.jpg" srcset="/media/wysiwyg/a.jpg 1x, /media/wysiwyg/b.jpg 2x">')
        );

        $this->assertStringContainsString('<picture data-rustprism><source type="image/webp" srcset="', $out);
        $this->assertStringNotContainsString('image/avif', $out);
    }

    public function testASrcsetOrSizesThatLeavesADoubtLeavesTheTagAlone(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        $rewriter = $this->rewriter();
        foreach ([
            'srcset="/media/wysiwyg/a.jpg 1x, https://cdn.example.com/a.jpg 2x"' => 'srcset',
            'srcset="/media/wysiwyg/a.jpg?v=1 1x"' => 'srcset',
            'srcset="/media/wysiwyg/a.jpg 100w 2x"' => 'srcset',
            'srcset="/media/wysiwyg/a.jpg 100h"' => 'srcset',
            'srcset="/media/wysiwyg/a.jpg 1x,"' => 'srcset',
            'srcset=""' => 'srcset',
            'srcset="data:image/gif;base64,AAAA 1x"' => 'srcset',
            'srcset="/media/wysiwyg/a.jpg 1x" sizes=\'calc("x")\'' => 'sizes',
            'srcset="/media/wysiwyg/a.jpg 1x" sizes="(min-width: 5px) and (a>b) 1px"' => 'sizes',
        ] as $attributes => $decision) {
            $page = $this->page('<img src="/media/wysiwyg/a.jpg" ' . $attributes . '>');

            $this->assertSame($page, $rewriter->rewrite($page), $attributes);
            $this->assertSame([$decision], array_column($rewriter->decisions(), 'decision'), $attributes);
        }
    }

    public function testEveryReasonToLeaveATagAloneLeavesItAlone(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'logo/x.png', 'rustprism/wysiwyg/a.jpg', 'wysiwyg/a.gif');
        $rewriter = $this->rewriter();
        $cases = [
            '<picture><img src="/media/wysiwyg/a.jpg"></picture>' => 'in-picture',
            '<picture><source srcset="/x.webp"><span><img src="/media/wysiwyg/a.jpg"></span></picture>' => 'in-picture',
            '<img src="/media/wysiwyg/a.jpg" title=a"b>' => 'doubtful',
            '<img src="/media/wysiwyg/a.jpg" <b>>' => 'doubtful',
            '<img src="/media/wysiwyg/a.jpg" data-src="/media/wysiwyg/b.jpg">' => 'attribute data-src',
            '<img src="/media/wysiwyg/a.jpg" data-srcset="/media/wysiwyg/b.jpg 2x">' => 'attribute data-srcset',
            '<img src="/media/wysiwyg/a.jpg" data-lazy="/media/wysiwyg/b.jpg">' => 'attribute data-lazy',
            '<img src="/media/wysiwyg/a.jpg" data-bind="attr: {src: url}">' => 'attribute data-bind',
            '<img src="/media/wysiwyg/a.jpg" :src="url">' => 'attribute :src',
            '<img src="/media/wysiwyg/a.jpg" x-bind:src="url">' => 'attribute x-bind:src',
            '<img src="/media/wysiwyg/a.jpg" data-rustprism-skip>' => 'attribute data-rustprism-skip',
            '<img src="/media/wysiwyg/a.jpg" DATA-RUSTPRISM-SKIP="1">' => 'attribute data-rustprism-skip',
            '<img alt="no source">' => 'no-src',
            '<img src="">' => 'no-src',
            '<img src="/media/wysiwyg/a.jpg?v=3">' => 'not-a-media-picture',
            '<img src="/media/wysiwyg/a.jpg#x">' => 'not-a-media-picture',
            '<img src="data:image/png;base64,AAAA">' => 'not-a-media-picture',
            '<img src="https://cdn.example.com/media/wysiwyg/a.jpg">' => 'not-a-media-picture',
            '<img src="/static/frontend/a.jpg">' => 'not-a-media-picture',
            '<img src="/media/wysiwyg/../wysiwyg/a.jpg">' => 'not-a-media-picture',
            '<img src="/media/logo/x.png">' => 'not-a-media-picture',
            '<img src="/media/rustprism/wysiwyg/a.jpg">' => 'not-a-media-picture',
            '<img src="/media/wysiwyg/a.gif">' => 'not-a-media-picture',
            '<img src="{{media url=wysiwyg/a.jpg}}">' => 'not-a-media-picture',
            '<img src="/media/wysiwyg/a.jpg&amp;x">' => 'not-a-media-picture',
            '<link rel="preload" as="image" href="/media/wysiwyg/a.jpg"><img src="/media/wysiwyg/a.jpg">' => 'preloaded',
            '<img src="/media/wysiwyg/a.jpg"><link rel="preload" as="image" href="/media/wysiwyg/a.jpg">' => 'preloaded',
            '<link rel="prefetch PRELOAD" as="IMAGE" href="https://shop.test/media/wysiwyg/a.jpg"><img src="/media/wysiwyg/a.jpg">' => 'preloaded',
            '<link rel="preload" as="image" imagesrcset="/media/wysiwyg/x.jpg 1x, /media/wysiwyg/a.jpg 2x"><img src="/media/wysiwyg/a.jpg">' => 'preloaded',
            '<img src="/media/wysiwyg/unknown.jpg">' => 'not-finished',
        ];
        foreach ($cases as $body => $decision) {
            $page = $this->page($body);

            $this->assertSame($page, $rewriter->rewrite($page), $body);
            $this->assertSame([$decision], array_column($rewriter->decisions(), 'decision'), $body);
        }
        foreach ([
            '<script type="text/x-magento-template"><img src="/media/wysiwyg/a.jpg"></script>',
            '<template><img src="/media/wysiwyg/a.jpg"></template>',
            '<noscript><img src="/media/wysiwyg/a.jpg"></noscript>',
            '<textarea><img src="/media/wysiwyg/a.jpg"></textarea>',
            '<!-- <img src="/media/wysiwyg/a.jpg"> -->',
            '<div data-content="<img src=\'/media/wysiwyg/a.jpg\'>"></div>',
        ] as $body) {
            $page = $this->page($body);

            $this->assertSame($page, $rewriter->rewrite($page), $body);
            $this->assertSame([], $rewriter->decisions(), $body);
        }
    }

    public function testAPreloadOfAnotherPictureOrAnotherKindChangesNothing(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        foreach ([
            '<link rel="preload" as="image" href="/media/wysiwyg/other.jpg">',
            '<link rel="preload" as="font" href="/media/wysiwyg/a.jpg">',
            '<link rel="stylesheet" href="/media/wysiwyg/a.jpg">',
            '<link rel="preloads" as="image" href="/media/wysiwyg/a.jpg">',
        ] as $link) {
            $out = $this->rewriter()->rewrite($this->page($link . '<img src="/media/wysiwyg/a.jpg">'));

            $this->assertStringContainsString($link . '<picture data-rustprism>', $out, $link);
        }
    }

    public function testInTheTrapCorpusOnlyTheWrappedTagsChangeAndEveryOtherByteStays(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/b.jpg', 'wysiwyg/c.png', 'wysiwyg/hero.jpg');
        $this->table->seed('wysiwyg/zzz.jpg', 'webp', ['state' => 'new']);
        $html = $this->traps();
        $rewriter = $this->rewriter();

        $out = $rewriter->rewrite($html);

        $offered = ['T01', 'T05 a > b', 'T06', 'T07', 'T16', 'T17', 'T25', 'T27', 'T29', 'T34', 'T35', 'T37', 'T40',
            'T41', 'T42', 'T45', 'T51/', 'T53', 'T54', 'T55', 'T62', 'T63'];
        $decisions = $this->decisionsByAlt($rewriter, $html);
        $this->assertSame($offered, array_keys(array_filter($decisions, static fn (string $d): bool => $d === 'offered')));
        $this->assertSame([
            'T03' => 'attribute data-bind', 'T08' => 'attribute data-src', 'T09' => 'in-picture', 'T10' => 'in-picture',
            'T11' => 'in-picture', 'T18' => 'not-a-media-picture', 'T19' => 'not-finished', 'T20' => 'not-finished',
            'T21' => 'no-src', 'T22' => 'not-a-media-picture', 'T33' => 'not-a-media-picture', 'T52' => 'doubtful',
            'T59' => 'attribute data-rustprism-skip', 'T60' => 'in-picture', 'T61' => 'preloaded', 'T26' => 'in-picture',
            'T64' => 'in-picture', 'T32' => 'in-picture',
        ], array_filter($decisions, static fn (string $d): bool => $d !== 'offered'));

        $expected = '';
        $from = 0;
        foreach ((new TagScanner())->scan($html) as $tag) {
            $alt = $tag['attributes']['alt'] ?? '-';
            if (!in_array($alt, $offered, true)) {
                continue;
            }
            $source = match ($alt) {
                'T25', 'T34' => '<source type="image/webp" srcset="/media/rustprism/wysiwyg/c.png.webp">',
                'T29' => '<source type="image/webp" srcset="/media/rustprism/wysiwyg/a.jpg.webp 100w" sizes="100px">',
                default => self::WEBP_A,
            };
            $expected .= substr($html, $from, $tag['start'] - $from) . '<picture data-rustprism>' . $source
                . substr($html, $tag['start'], $tag['end'] - $tag['start']) . '</picture>';
            $from = $tag['end'];
        }
        $expected .= substr($html, $from);
        $this->assertSame($expected, $out);
        $this->assertSame(
            strlen($html) + 22 * strlen('<picture data-rustprism></picture>') + 19 * strlen(self::WEBP_A)
            + 2 * strlen('<source type="image/webp" srcset="/media/rustprism/wysiwyg/c.png.webp">')
            + strlen('<source type="image/webp" srcset="/media/rustprism/wysiwyg/a.jpg.webp 100w" sizes="100px">'),
            strlen($out)
        );
    }

    public function testASecondPassChangesNothing(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/b.jpg', 'wysiwyg/c.png', 'wysiwyg/hero.jpg');
        $rewriter = $this->rewriter();
        $once = $rewriter->rewrite($this->traps());

        $this->assertNotSame($this->traps(), $once);
        $this->assertSame($once, $rewriter->rewrite($once));

        $this->done('webp', 'wysiwyg/zzz.jpg', 'wysiwyg/unknown.jpg');
        $all = $rewriter->rewrite($this->traps());
        $this->assertSame($all, $rewriter->rewrite($all));
        $this->assertSame($all, $rewriter->rewrite($rewriter->rewrite($all)));

        $simple = $rewriter->rewrite($this->page('<img src="/media/wysiwyg/a.jpg">'));
        $queries = $this->table->queries['states'];
        $this->assertSame($simple, $rewriter->rewrite($simple));
        $this->assertSame($queries, $this->table->queries['states'], 'a page that is done is not even looked up');
    }

    public function testTheWorkListIsReadOnceForAPageAndNotAtAllWithoutCandidates(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        $rewriter = $this->rewriter([Settings::XML_PATH_FORMATS => 'avif,webp']);
        $body = '';
        for ($n = 0; $n < 60; $n++) {
            $body .= '<img src="/media/catalog/product/cache/0f/p' . $n . '.jpg" srcset="/media/wysiwyg/a.jpg 1x, /media/wysiwyg/s' . $n . '.jpg 2x">';
        }

        $rewriter->rewrite($this->page($body));
        $this->assertSame(['states' => 1], $this->table->queries);

        $this->table->queries = [];
        $rewriter->rewrite($this->page('<p>no pictures</p><img src="/static/x.png"><img src="data:image/gif;base64,AA">'));
        $rewriter->rewrite('');
        $this->assertSame([], $this->table->queries);
    }

    public function testNothingIsAddedToTheWorkListUnlessAsked(): void
    {
        $this->rewriter()->rewrite($this->page('<img src="/media/wysiwyg/unknown.jpg">'));

        $this->assertSame([], $this->table->rows);
    }

    public function testUnknownPicturesAreAddedInOneStatementForEveryFormat(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        $this->done('avif', 'wysiwyg/a.jpg');
        $this->done('webp', 'wysiwyg/only-webp.jpg');
        $rewriter = $this->rewriter([Settings::XML_PATH_FORMATS => 'avif,webp']);

        $out = $rewriter->rewrite($this->page(
            '<img src="/media/wysiwyg/a.jpg"><img src="/media/wysiwyg/only-webp.jpg">'
            . '<img src="/media/wysiwyg/u1.jpg"><img src="/media/wysiwyg/u1.jpg">'
            . '<img src="/media/wysiwyg/u2.png" srcset="/media/wysiwyg/u2.png 1x, /media/wysiwyg/u3.png 2x">'
            . '<img src="/media/wysiwyg/skipped.jpg" data-rustprism-skip><img src="/media/logo/outside.png">'
            . '<picture><img src="/media/wysiwyg/in-picture.jpg"></picture>'
        ), true);

        $this->assertSame(1, $this->table->queries['insert']);
        $added = [];
        foreach ($this->table->rows as $row) {
            if ($row['state'] === 'new') {
                $added[] = $row['path'] . ' ' . $row['format'];
            }
        }
        sort($added);
        $this->assertSame([
            'wysiwyg/only-webp.jpg avif',
            'wysiwyg/u1.jpg avif', 'wysiwyg/u1.jpg webp',
            'wysiwyg/u2.png avif', 'wysiwyg/u2.png webp',
            'wysiwyg/u3.png avif', 'wysiwyg/u3.png webp',
        ], $added);
        $this->assertStringContainsString('only-webp.jpg.webp', $out, 'the page is still rewritten');

        $this->table->queries = [];
        $rewriter->rewrite($this->page('<img src="/media/wysiwyg/a.jpg"><img src="/media/wysiwyg/u1.jpg">'), true);
        $this->assertSame(['states' => 1], $this->table->queries, 'known pictures are not added again');
    }

    public function testOnePageAddsALimitedNumberOfPictures(): void
    {
        $body = '';
        for ($n = 0; $n < 80; $n++) {
            $body .= '<img src="/media/wysiwyg/p' . $n . '.jpg">';
        }

        $this->rewriter()->rewrite($this->page($body), true);

        $this->assertCount(ImgRewriter::QUEUE_PER_PAGE, $this->table->rows);
        $this->assertSame(1, $this->table->queries['insert']);
    }

    public function testTheRowLimitOfTheWorkListHolds(): void
    {
        $this->rewriter([Settings::XML_PATH_ROW_CAP => '3'])->rewrite(
            $this->page('<img src="/media/wysiwyg/1.jpg"><img src="/media/wysiwyg/2.jpg"><img src="/media/wysiwyg/3.jpg"><img src="/media/wysiwyg/4.jpg">'),
            true
        );

        $this->assertCount(3, $this->table->rows);
    }

    public function testAddingThatFailsNeverFailsThePage(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        $failing = new class ($this->table) extends MemoryWorkList {
            /**
             * @param MemoryWorkList $table
             */
            public function __construct(private readonly MemoryWorkList $table)
            {
            }

            /**
             * @inheritdoc
             */
            public function states(array $hashes, array $formats): array
            {
                return $this->table->states($hashes, $formats);
            }

            /**
             * @inheritdoc
             */
            public function insert(array $rows): int
            {
                throw new \RuntimeException('deadlock');
            }
        };
        $settings = Shop::settings();
        $rewriter = new ImgRewriter(
            new TagScanner(),
            new Locator(Shop::stores(), $this->createStub(Filesystem::class), $settings),
            new WorkList($failing, $settings, new MemoryCache(), new FixedClock()),
            $settings,
            new NullLogger()
        );

        $out = $rewriter->rewrite($this->page('<img src="/media/wysiwyg/a.jpg"><img src="/media/wysiwyg/unknown.jpg">'), true);

        $this->assertStringContainsString('<picture data-rustprism>' . self::WEBP_A, $out);
    }

    public function testAPageOfManyPicturesIsRewrittenQuickly(): void
    {
        $body = '';
        for ($n = 0; $n < 2000; $n++) {
            $this->table->seed('catalog/product/cache/0f/p' . $n . '.jpg', 'webp', ['state' => 'done']);
            $body .= '<li class="item"><a href="/p' . $n . '.html"><img class="photo" src="https://shop.test/media/catalog/product/cache/0f/p'
                . $n . '.jpg" alt="p" width="240" height="300" loading="lazy"></a><script type="text/x-magento-init">{"a":1}</script></li>';
        }
        $rewriter = $this->rewriter();
        $page = $this->page($body);

        $start = microtime(true);
        $out = $rewriter->rewrite($page);

        $this->assertSame(2000, substr_count($out, '<picture data-rustprism><source type="image/webp" srcset="https://shop.test/media/rustprism/'));
        $this->assertLessThan(2.0, microtime(true) - $start);
    }
}
