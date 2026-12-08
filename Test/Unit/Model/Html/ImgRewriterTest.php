<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Html;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Locator;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\Html\Backgrounds;
use Storeframe\Rustprism\Model\Html\GalleryData;
use Storeframe\Rustprism\Model\Html\ImgRewriter;
use Storeframe\Rustprism\Model\Html\Preloads;
use Storeframe\Rustprism\Model\Html\TagScanner;
use Storeframe\Rustprism\Test\Unit\Fixture\FixedClock;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;
use Storeframe\Rustprism\Test\Unit\Fixture\Shop;

/**
 * Which pictures of a page get their copies offered, how, and that nothing else changes.
 */
class ImgRewriterTest extends TestCase
{
    private const WEBP_A = '<source type="image/webp" srcset="/media/optimized/wysiwyg/a.jpg.webp">';

    /**
     * @var Sandbox
     */
    private Sandbox $sandbox;

    /**
     * @var FixedClock
     */
    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
        $this->clock = new FixedClock();
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    /**
     * A rewriter over the files of the sandbox.
     *
     * @param array<string, mixed> $settings
     * @return ImgRewriter
     */
    private function rewriter(array $settings = []): ImgRewriter
    {
        $files = $this->sandbox->mediaFilesystem();
        $locator = new Locator(Shop::stores(), $files, Shop::settings($settings), $this->clock);
        return new ImgRewriter(
            new TagScanner(),
            $locator,
            Shop::settings($settings),
            new Preloads($locator),
            new Backgrounds($locator),
            new GalleryData($locator)
        );
    }

    /**
     * Originals with a good copy.
     *
     * @param string $format
     * @param string ...$paths
     * @return void
     */
    private function done(string $format, string ...$paths): void
    {
        foreach ($paths as $path) {
            $this->sandbox->media($path, 'an original', 1000);
            $this->sandbox->media('optimized/' . $path . '.' . $format, 'copy', 1000);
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

    public function testAPictureWithACopyIsWrappedAndItsTagStaysByteForByte(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        $img = '<img class="b" src="/media/wysiwyg/a.jpg" alt="a &amp; b" width=10 />';

        $this->assertSame(
            $this->page('<p>é <picture data-rustprism>' . self::WEBP_A . $img . '</picture> ü</p>'),
            $this->rewriter()->rewrite($this->page('<p>é ' . $img . ' ü</p>'))
        );
    }

    public function testEveryFormatWithACopyGetsATypedSourceTheSmallerFormatFirst(): void
    {
        $settings = [Settings::XML_PATH_FORMATS => 'webp,avif'];
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/b.jpg');
        $this->done('avif', 'wysiwyg/a.jpg', 'wysiwyg/c.jpg');
        $a = '<img src="/media/wysiwyg/a.jpg">';
        $b = '<img src="/media/wysiwyg/b.jpg">';
        $c = '<img src="/media/wysiwyg/c.jpg">';

        $this->assertSame(
            $this->page(
                '<picture data-rustprism><source type="image/avif" srcset="/media/optimized/wysiwyg/a.jpg.avif">' . self::WEBP_A . $a . '</picture>'
                . '<picture data-rustprism><source type="image/webp" srcset="/media/optimized/wysiwyg/b.jpg.webp">' . $b . '</picture>'
                . '<picture data-rustprism><source type="image/avif" srcset="/media/optimized/wysiwyg/c.jpg.avif">' . $c . '</picture>'
            ),
            $this->rewriter($settings)->rewrite($this->page($a . $b . $c))
        );
    }

    public function testAFormatThatIsNotSwitchedOnIsNotOfferedEvenWhenItHasACopy(): void
    {
        $this->done('avif', 'wysiwyg/a.jpg');
        $page = $this->page('<img src="/media/wysiwyg/a.jpg">');

        $this->assertSame($page, $this->rewriter([Settings::XML_PATH_FORMATS => 'webp'])->rewrite($page));
        $this->assertSame($page, $this->rewriter([Settings::XML_PATH_FORMATS => ''])->rewrite($page));
    }

    public function testOnlyAGoodCopyIsOffered(): void
    {
        $this->sandbox->media('wysiwyg/none.jpg', 'an original', 1000);
        $this->sandbox->media('wysiwyg/marker.jpg', 'an original', 1000);
        $this->sandbox->media('optimized/wysiwyg/marker.jpg.webp', '', 1000);
        $this->sandbox->media('wysiwyg/replaced.jpg', 'a newer original', 2000);
        $this->sandbox->media('optimized/wysiwyg/replaced.jpg.webp', 'copy', 1000);
        $this->sandbox->media('optimized/wysiwyg/gone.jpg.webp', 'copy', 1000);
        $page = $this->page('<img src="/media/wysiwyg/none.jpg"><img src="/media/wysiwyg/marker.jpg">'
            . '<img src="/media/wysiwyg/replaced.jpg"><img src="/media/wysiwyg/gone.jpg"><img src="/media/wysiwyg/unknown.jpg">');
        $rewriter = $this->rewriter();

        $this->assertSame($page, $rewriter->rewrite($page));
    }

    public function testAPictureInsideAnElementAScriptFillsIsLeftAlone(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        $img = '<img src="/media/wysiwyg/a.jpg">';
        $gallery = '<div class="gallery-placeholder" data-gallery-role="gallery-placeholder"><div><div>' . $img
            . '</div></div><p>' . $img . '</p></div>';
        $rewriter = $this->rewriter();

        $out = $rewriter->rewrite($this->page('<div>' . $img . '</div>' . $gallery . '<div>' . $img . '</div>'));

        $wrapped = '<div><picture data-rustprism>' . self::WEBP_A . $img . '</picture></div>';
        $this->assertSame($this->page($wrapped . $gallery . $wrapped), $out);
    }

    public function testAnElementCanOptOutEveryPictureInside(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        $img = '<img src="/media/wysiwyg/a.jpg">';
        $page = $this->page('<a href="/x" data-rustprism-skip>' . $img . '</a><ul DATA-RUSTPRISM-SKIP="1"><li>' . $img
            . '<br><ul><li>' . $img . '</li></ul>' . $img . '</li></ul>');

        $this->assertSame($page . $img, $this->rewriter()->rewrite($page) . $img);
        $this->assertStringEndsWith(
            '<picture data-rustprism>' . self::WEBP_A . $img . '</picture></body></html>',
            $this->rewriter()->rewrite($this->page('<a data-rustprism-skip>' . $img . '</a>' . $img))
        );
    }

    public function testTheUrlOfTheCopyIsWrittenTheWayTheOriginalsWas(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/my banner.jpg');
        $out = $this->rewriter()->rewrite($this->page(
            '<img src="https://shop.test/media/wysiwyg/a.jpg"><img src="//shop.test/media/wysiwyg/a.jpg">'
            . '<img src=" /media/wysiwyg/my%20banner.jpg ">'
        ));

        $this->assertStringContainsString('srcset="https://shop.test/media/optimized/wysiwyg/a.jpg.webp"', $out);
        $this->assertStringContainsString('srcset="//shop.test/media/optimized/wysiwyg/a.jpg.webp"', $out);
        $this->assertStringContainsString('srcset="/media/optimized/wysiwyg/my%20banner.jpg.webp"', $out);
    }

    public function testAnExistingSrcsetIsMirroredWithItsDescriptorsAndSizesWhenEveryCandidateHasACopy(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/a-600.jpg', 'wysiwyg/a-1200.jpg');
        $img = '<img src="/media/wysiwyg/a.jpg" srcset="/media/wysiwyg/a-600.jpg 600w,/media/wysiwyg/a-1200.jpg  1200w"'
            . ' sizes="(max-width: 600px) 100vw, 600px">';

        $this->assertSame(
            $this->page('<picture data-rustprism><source type="image/webp" srcset="/media/optimized/wysiwyg/a-600.jpg.webp 600w, '
                . '/media/optimized/wysiwyg/a-1200.jpg.webp 1200w" sizes="(max-width: 600px) 100vw, 600px">' . $img . '</picture>'),
            $this->rewriter()->rewrite($this->page($img))
        );

        $density = '<img src="/media/wysiwyg/a.jpg" srcset="/media/wysiwyg/a.jpg, /media/wysiwyg/a-1200.jpg 2x">';
        $this->assertStringContainsString(
            '<source type="image/webp" srcset="/media/optimized/wysiwyg/a.jpg.webp, /media/optimized/wysiwyg/a-1200.jpg.webp 2x">',
            $this->rewriter()->rewrite($this->page($density))
        );
    }

    public function testASrcsetWithOneCandidateWithoutACopyLeavesTheTagAlone(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/a-600.jpg');
        $this->sandbox->media('wysiwyg/a-1200.jpg', 'an original', 1000);
        $page = $this->page('<img src="/media/wysiwyg/a.jpg" srcset="/media/wysiwyg/a-600.jpg 600w, /media/wysiwyg/a-1200.jpg 1200w">');

        $this->assertSame($page, $this->rewriter()->rewrite($page));
    }

    public function testTheQuickFormatIsNotNamedAnyMoreADayAfterTheBestCopyWasWritten(): void
    {
        $settings = [Settings::XML_PATH_FORMATS => 'avif,webp'];
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/b.jpg');
        $this->done('avif', 'wysiwyg/a.jpg');
        $page = $this->page('<img src="/media/wysiwyg/a.jpg"><img src="/media/wysiwyg/b.jpg">');
        $avif = '<source type="image/avif" srcset="/media/optimized/wysiwyg/a.jpg.avif">';

        $this->clock->time = (float) time() + 3600;
        $this->assertStringContainsString($avif . self::WEBP_A, $this->rewriter($settings)->rewrite($page), 'both at first');

        $this->clock->time = (float) time() + 86400 + 60;
        $late = $this->rewriter($settings)->rewrite($page);
        $this->assertStringContainsString($avif . '<img src="/media/wysiwyg/a.jpg">', $late);
        $this->assertStringNotContainsString('a.jpg.webp', $late);
        $this->assertStringContainsString('b.jpg.webp', $late, 'a picture without the best copy keeps its quick one');
        $this->assertStringContainsString(
            'a.jpg.webp',
            $this->rewriter([Settings::XML_PATH_FORMATS => 'webp'])->rewrite($page),
            'with the quick format alone it stays'
        );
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
        ] as $attributes => $why) {
            $page = $this->page('<img src="/media/wysiwyg/a.jpg" ' . $attributes . '>');

            $this->assertSame($page, $rewriter->rewrite($page), $why . ': ' . $attributes);
        }
    }

    public function testEveryReasonToLeaveATagAloneLeavesItAlone(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'customer/x.png', 'catalog/tmp/x.png', 'wysiwyg/a.gif');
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
            '<img src="/media/customer/x.png">' => 'not-a-media-picture',
            '<img src="/media/catalog/tmp/x.png">' => 'not-a-media-picture',
            '<div data-gallery-role="gallery-placeholder"><img src="/media/wysiwyg/a.jpg"></div>' => 'in-container',
            '<section data-gallery-role><p><img src="/media/wysiwyg/a.jpg"></p></section>' => 'in-container',
            '<p data-rustprism-skip><img src="/media/wysiwyg/a.jpg"></p>' => 'in-container',
            '<img src="/media/optimized/wysiwyg/a.jpg">' => 'not-a-media-picture',
            '<img src="/media/wysiwyg/a.gif">' => 'not-a-media-picture',
            '<img src="{{media url=wysiwyg/a.jpg}}">' => 'not-a-media-picture',
            '<img src="/media/wysiwyg/a.jpg&amp;x">' => 'not-a-media-picture',
            '<link rel="preload" as="image" type="image/jpeg" href="/media/wysiwyg/a.jpg"><img src="/media/wysiwyg/a.jpg">' => 'preloaded with a type',
            '<img src="/media/wysiwyg/a.jpg"><link rel="preload" as="image" href="/media/wysiwyg/a.jpg" <b>>' => 'preloaded, doubtful',
            '<link rel="prefetch PRELOAD" as="IMAGE" href="https://shop.test/media/wysiwyg/a.jpg"><img src="/media/wysiwyg/a.jpg"><img src="/media/wysiwyg/a.jpg" data-src="x">' => 'preloaded, one img stays',
            '<link rel="preload" as="image" href="/media/wysiwyg/a.jpg"><img src="/media/wysiwyg/a.jpg" srcset="/media/wysiwyg/a.jpg 1x, /media/wysiwyg/unknown.jpg 2x">' => 'preloaded, img without all copies',
            '<link rel="preload" as="image" href="/media/wysiwyg/a.jpg">' => 'preloaded, no img',
            '<link rel="preload" as="image" imagesrcset="/media/wysiwyg/x.jpg 1x, /media/wysiwyg/a.jpg 2x"><img src="/media/wysiwyg/a.jpg">' => 'preloaded',
            '<img src="/media/wysiwyg/unknown.jpg">' => 'no-copy',
        ];
        foreach ($cases as $body => $why) {
            $page = $this->page($body);

            $this->assertSame($page, $rewriter->rewrite($page), $why . ': ' . $body);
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
        }
    }

    public function testAnImagePreloadFollowsItsPictureToTheCopy(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/b.jpg');
        $wrapped = '<picture data-rustprism>' . self::WEBP_A . '<img src="/media/wysiwyg/a.jpg"></picture>';

        $this->assertSame(
            $this->page('<link type="image/webp" rel="preload" as="image" href="/media/optimized/wysiwyg/a.jpg.webp" fetchpriority=high />'
                . $wrapped . $wrapped),
            $this->rewriter()->rewrite($this->page('<link rel="preload" as="image" href="/media/wysiwyg/a.jpg" fetchpriority=high />'
                . '<img src="/media/wysiwyg/a.jpg"><img src="/media/wysiwyg/a.jpg">'))
        );
        $this->assertSame(
            $this->page('<picture data-rustprism><source type="image/webp" srcset="/media/optimized/wysiwyg/b.jpg.webp 300w, '
                . '/media/optimized/wysiwyg/a.jpg.webp 600w" sizes="50vw"><img src="/media/wysiwyg/a.jpg" '
                . 'srcset="/media/wysiwyg/b.jpg 300w, /media/wysiwyg/a.jpg 600w" sizes="50vw"></picture>'
                . '<LINK type="image/webp" REL=preload as=\'image\' HREF="/media/optimized/wysiwyg/a.jpg.webp" '
                . 'imagesrcset="/media/optimized/wysiwyg/b.jpg.webp 300w, /media/optimized/wysiwyg/a.jpg.webp 600w" imagesizes="50vw">'),
            $this->rewriter()->rewrite($this->page('<img src="/media/wysiwyg/a.jpg" '
                . 'srcset="/media/wysiwyg/b.jpg 300w, /media/wysiwyg/a.jpg 600w" sizes="50vw">'
                . '<LINK REL=preload as=\'image\' HREF=/media/wysiwyg/a.jpg '
                . 'imagesrcset="/media/wysiwyg/b.jpg 300w,/media/wysiwyg/a.jpg 600w" imagesizes="50vw">'))
        );
    }

    public function testThePicturesOfAShopWithStoreCodesInItsUrlsAreOffered(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/b.jpg');
        $img = '<img src="/media/wysiwyg/a.jpg?___store=default" srcset="/media/wysiwyg/b.jpg?___store=default 300w,'
            . '/media/wysiwyg/a.jpg?___store=default 600w" sizes="50vw">';
        $copies = '/media/optimized/wysiwyg/b.jpg.webp 300w, /media/optimized/wysiwyg/a.jpg.webp 600w';

        $this->assertSame(
            $this->page('<picture data-rustprism>' . self::WEBP_A . '<img src="/media/wysiwyg/a.jpg?___store=default"></picture>'),
            $this->rewriter()->rewrite($this->page('<img src="/media/wysiwyg/a.jpg?___store=default">')),
            'the original keeps its URL as written'
        );
        $this->assertSame(
            $this->page('<link type="image/webp" rel="preload" as="image" href="/media/optimized/wysiwyg/a.jpg.webp" imagesrcset="'
                . $copies . '" imagesizes="50vw"><picture data-rustprism><source type="image/webp" srcset="' . $copies
                . '" sizes="50vw">' . $img . '</picture>'),
            $this->rewriter()->rewrite($this->page('<link rel="preload" as="image" href="/media/wysiwyg/a.jpg?___store=default" '
                . 'imagesrcset="/media/wysiwyg/b.jpg?___store=default 300w,/media/wysiwyg/a.jpg?___store=default 600w" '
                . 'imagesizes="50vw">' . $img)),
            'a preload and a srcset follow'
        );
        $stays = $this->page('<img src="/media/wysiwyg/unknown.jpg?___store=default">'
            . '<img src="/media/wysiwyg/a.jpg?___store=default&amp;width=200">');
        $this->assertSame($stays, $this->rewriter()->rewrite($stays), 'no copy, or a query that says more');
    }

    public function testAPreloadTakesTheFormatItsPictureGetsFirstOrStays(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/b.jpg');
        $this->done('avif', 'wysiwyg/a.jpg');
        $both = $this->rewriter([Settings::XML_PATH_FORMATS => 'avif,webp']);

        $this->assertStringContainsString(
            '<link type="image/avif" rel="preload" as="image" href="/media/optimized/wysiwyg/a.jpg.avif"><picture',
            $both->rewrite($this->page('<link rel="preload" as="image" href="/media/wysiwyg/a.jpg"><img src="/media/wysiwyg/a.jpg">'))
        );
        $mixed = $this->page('<link rel="preload" as="image" href="/media/wysiwyg/a.jpg">'
            . '<img src="/media/wysiwyg/a.jpg" srcset="/media/wysiwyg/a.jpg 1x, /media/wysiwyg/b.jpg 2x">');
        $this->assertSame($mixed, $both->rewrite($mixed), 'the img gets WebP first, the preload would name AVIF');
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
        $this->sandbox->media('wysiwyg/zzz.jpg', 'an original', 1000);
        $html = $this->traps();
        $rewriter = $this->rewriter();

        $out = $rewriter->rewrite($html);

        $offered = ['T01', 'T05 a > b', 'T06', 'T07', 'T16', 'T17', 'T25', 'T27', 'T29', 'T34', 'T35', 'T37', 'T40',
            'T41', 'T42', 'T45', 'T51/', 'T53', 'T54', 'T55', 'T62', 'T63'];
        $expected = '';
        $from = 0;
        foreach ((new TagScanner())->scan($html) as $tag) {
            $alt = $tag['attributes']['alt'] ?? '-';
            if (!in_array($alt, $offered, true)) {
                continue;
            }
            $source = match ($alt) {
                'T25', 'T34' => '<source type="image/webp" srcset="/media/optimized/wysiwyg/c.png.webp">',
                'T29' => '<source type="image/webp" srcset="/media/optimized/wysiwyg/a.jpg.webp 100w" sizes="100px">',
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
            + 2 * strlen('<source type="image/webp" srcset="/media/optimized/wysiwyg/c.png.webp">')
            + strlen('<source type="image/webp" srcset="/media/optimized/wysiwyg/a.jpg.webp 100w" sizes="100px">'),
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
        $all = $this->rewriter()->rewrite($this->traps());
        $this->assertNotSame($once, $all);
        $this->assertSame($all, $rewriter->rewrite($all));
        $this->assertSame($all, $rewriter->rewrite($rewriter->rewrite($all)));
    }

    public function testAPageOfManyPicturesIsRewrittenQuickly(): void
    {
        $body = '';
        for ($n = 0; $n < 2000; $n++) {
            $this->done('webp', 'catalog/product/cache/0f/p' . $n . '.jpg');
            $body .= '<li class="item"><a href="/p' . $n . '.html"><img class="photo" src="https://shop.test/media/catalog/product/cache/0f/p'
                . $n . '.jpg" alt="p" width="240" height="300" loading="lazy"></a><script type="text/x-magento-init">{"a":1}</script></li>';
        }
        $rewriter = $this->rewriter();
        $page = $this->page($body);

        $start = microtime(true);
        $out = $rewriter->rewrite($page);

        $this->assertSame(2000, substr_count($out, '<picture data-rustprism><source type="image/webp" srcset="https://shop.test/media/optimized/'));
        $this->assertLessThan(2.0, microtime(true) - $start);
    }

    /**
     * A rewriter with copies off and the two loading settings as given.
     *
     * @param bool $lazy
     * @param bool $priority
     * @return ImgRewriter
     */
    private function hinting(bool $lazy, bool $priority): ImgRewriter
    {
        return $this->rewriter([Settings::XML_PATH_LAZY => $lazy, Settings::XML_PATH_PRIORITY => $priority]);
    }

    /**
     * The header of a PNG file of a width, which is all a look at its size reads.
     *
     * @param int $width
     * @return string
     */
    private function png(int $width): string
    {
        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', $width, 10) . "\x08\x02\x00\x00\x00" . pack('N', 0);
    }

    public function testWithTheLoadingSettingsOffAPageWithoutCopiesIsNotChanged(): void
    {
        $page = $this->page('<main><img src="/media/wysiwyg/a.jpg" loading="lazy"><img src="/b.png"><img src="/c.png"></main>');

        $this->assertSame($page, $this->rewriter()->rewrite($page));
        $this->assertSame($page, $this->hinting(false, false)->rewrite($page, false));
    }

    public function testLaterPicturesLoadLazilyAndTheFirstTwoAtOnce(): void
    {
        $page = $this->page('<img src="/logo.png"><main><img class="a" src="/1.jpg" loading="lazy" alt="x">'
            . '<IMG src="/2.jpg" LOADING=lazy /><img src="/3.jpg"><img src="/4.jpg" alt="loading=lazy"></main>');

        $out = $this->hinting(true, false)->rewrite($page, false);

        $this->assertSame($this->page('<img src="/logo.png"><main><img class="a" src="/1.jpg" alt="x">'
            . '<IMG src="/2.jpg" /><img loading="lazy" src="/3.jpg"><img loading="lazy" src="/4.jpg" alt="loading=lazy"></main>'), $out);
        $this->assertSame($out, $this->hinting(true, false)->rewrite($out, false));
    }

    public function testAPageWithoutAMainElementIsCountedFromItsStart(): void
    {
        $page = $this->page('<img src="/1.jpg"><img src="/2.jpg"><img src="/3.jpg">');

        $this->assertSame(
            $this->page('<img src="/1.jpg"><img src="/2.jpg"><img loading="lazy" src="/3.jpg">'),
            $this->hinting(true, false)->rewrite($page)
        );
    }

    public function testALaterPictureThatSaysHowItLoadsOrHasPriorityIsLeftAlone(): void
    {
        $page = $this->page('<main><img src="/1.jpg"><img src="/2.jpg"><img src="/3.jpg" loading="eager">'
            . '<img src="/4.jpg" fetchpriority="high"><img src="/5.jpg" loading="lazy"></main>');

        $this->assertSame($page, $this->hinting(true, false)->rewrite($page));
    }

    public function testPicturesAScriptSetsAreCountedAndNotChanged(): void
    {
        $page = $this->page('<main><img data-src="/1.jpg" loading="lazy"><div data-gallery-role="gallery"><img src="/2.jpg" loading="lazy"></div>'
            . '<img src="/3.jpg"><img src="/4.jpg" data-rustprism-skip><picture><img src="/5.jpg"></picture></main>');

        $this->assertSame(
            str_replace(['<img src="/3.jpg">', '<img src="/5.jpg">'], ['<img loading="lazy" src="/3.jpg">', '<img loading="lazy" src="/5.jpg">'], $page),
            $this->hinting(true, true)->rewrite($page)
        );
    }

    public function testTheFirstLargePictureOfTheFirstTwoGetsPriority(): void
    {
        $page = $this->page('<main><img src="/icon.png" width="40"><img src="/hero.jpg" width="800" loading="lazy"><img src="/3.jpg" width="800"></main>');

        $this->assertSame(
            $this->page('<main><img src="/icon.png" width="40"><img fetchpriority="high" src="/hero.jpg" width="800"><img src="/3.jpg" width="800"></main>'),
            $this->hinting(false, true)->rewrite($page)
        );
    }

    public function testWithoutAWidthAttributeTheFileSaysWhetherAPictureIsLarge(): void
    {
        $this->sandbox->media('wysiwyg/small.png', $this->png(120));
        $this->sandbox->media('wysiwyg/wide.png', $this->png(1200));
        $page = $this->page('<main><img src="/media/wysiwyg/small.png"><img src="/media/wysiwyg/wide.png"></main>');

        $this->assertSame(
            str_replace('<img src="/media/wysiwyg/wide.png">', '<img fetchpriority="high" src="/media/wysiwyg/wide.png">', $page),
            $this->hinting(false, true)->rewrite($page)
        );
        $unknown = $this->page('<main><img src="https://other.test/a.jpg"><img src="/media/wysiwyg/gone.png"></main>');
        $this->assertSame($unknown, $this->hinting(false, true)->rewrite($unknown));
    }

    public function testAPageThatNamesAPriorityOrPreloadsAPictureGetsNoPriority(): void
    {
        $named = $this->page('<main><img src="/1.jpg" width="800"><img src="/2.jpg" width="800"><img src="/9.jpg" fetchpriority="low"></main>');
        $preload = str_replace('<title>', '<link rel="preload" as="image" href="/1.jpg"><title>', $this->page('<main><img src="/1.jpg" width="800"></main>'));

        $this->assertSame($named, $this->hinting(false, true)->rewrite($named));
        $this->assertSame($preload, $this->hinting(false, true)->rewrite($preload));

        $this->sandbox->media('wysiwyg/a.jpg', 'an original', 1000);
        $this->sandbox->media('optimized/wysiwyg/a.jpg.webp', 'copy', 1000);
        $moved = $this->page('<link rel="preload" as="image" href="/media/wysiwyg/a.jpg"><main><img src="/media/wysiwyg/a.jpg" width="800"></main>');
        $this->assertStringNotContainsString('fetchpriority', $this->rewriter([Settings::XML_PATH_PRIORITY => true])->rewrite($moved));

        $font = str_replace('<title>', '<link rel="preload" as="font" href="/f.woff2" fetchpriority="high"><title>', $this->page('<main><img src="/1.jpg" width="800"></main>'));
        $this->assertStringContainsString('<img fetchpriority="high" src="/1.jpg"', $this->hinting(false, true)->rewrite($font));
    }

    public function testCopiesAndLoadingHintsWorkTogether(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        $page = $this->page('<main><img src="/media/wysiwyg/a.jpg" width="900" loading="lazy"><img src="/2.jpg"><img src="/media/wysiwyg/a.jpg"></main>');

        $out = $this->hinting(true, true)->rewrite($page);

        $this->assertSame($this->page('<main><picture data-rustprism>' . self::WEBP_A . '<img fetchpriority="high" src="/media/wysiwyg/a.jpg" width="900"></picture>'
            . '<img src="/2.jpg"><picture data-rustprism>' . self::WEBP_A . '<img loading="lazy" src="/media/wysiwyg/a.jpg"></picture></main>'), $out);
        $this->assertSame($out, $this->hinting(true, true)->rewrite($out));
        $this->assertSame(
            $this->page('<main><img fetchpriority="high" src="/media/wysiwyg/a.jpg" width="900"><img src="/2.jpg"><img loading="lazy" src="/media/wysiwyg/a.jpg"></main>'),
            $this->hinting(true, true)->rewrite($page, false)
        );
    }

    public function testABackgroundPictureInAStyleElementGetsItsCopyBehindItWhenTheSettingIsOn(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg', 'wysiwyg/b.png');
        $this->done('avif', 'wysiwyg/b.png');
        $css = ".hero { background-image: url('/media/wysiwyg/a.jpg'); color: red }"
            . '.b{background:#fff url(/media/wysiwyg/b.png) no-repeat center !important}';
        $page = $this->page('<style>' . $css . '</style><img src="/static/x.png">');
        $both = [Settings::XML_PATH_FORMATS => 'avif,webp', Settings::XML_PATH_BACKGROUNDS => true];

        $this->assertSame($page, $this->rewriter([Settings::XML_PATH_FORMATS => 'avif,webp'])->rewrite($page));
        $out = $this->rewriter($both)->rewrite($page);
        $this->assertSame(
            $this->page(
                "<style>.hero { background-image: url('/media/wysiwyg/a.jpg')"
                . ';background-image:image-set(url("/media/optimized/wysiwyg/a.jpg.webp") type("image/webp"),'
                . 'url("/media/wysiwyg/a.jpg")); color: red }'
                . '.b{background:#fff url(/media/wysiwyg/b.png) no-repeat center !important'
                . ';background-image:image-set(url("/media/optimized/wysiwyg/b.png.avif") type("image/avif"),'
                . 'url("/media/optimized/wysiwyg/b.png.webp") type("image/webp"),url("/media/wysiwyg/b.png"))'
                . ' !important}</style><img src="/static/x.png">'
            ),
            $out
        );
        $this->assertSame($out, $this->rewriter($both)->rewrite($out), 'a second pass changes nothing');
    }

    public function testABackgroundThatIsNotOnePlainMediaPictureWithACopyStaysAsItIs(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        $this->sandbox->media('wysiwyg/none.jpg', 'an original', 1000);
        $on = $this->rewriter([Settings::XML_PATH_BACKGROUNDS => true]);
        $stay = [
            '.a{background-image:url(/media/wysiwyg/none.jpg)}',
            '.a{background-image:url(/media/wysiwyg/a.jpg),url(/media/wysiwyg/a.jpg)}',
            '.a{background-image:linear-gradient(red,blue),url(/media/wysiwyg/a.jpg)}',
            '.a{background:rgb(0,0,0) url(/media/wysiwyg/a.jpg)}',
            '.a{background-image:url(/media/wysiwyg/a.jpg?v=2)}',
            '.a{background-image:url(https://other.example/media/wysiwyg/a.jpg)}',
            '.a{background-image:url("data:image/svg+xml;base64,AAAA")}',
            '.a{list-style-image:url(/media/wysiwyg/a.jpg)}',
            '.a{-webkit-background:url(/media/wysiwyg/a.jpg)}',
            '.a{background-image:url(/media/wysiwyg/a.jpg) /* no end',
        ];
        foreach ($stay as $css) {
            $page = $this->page('<style>' . $css . '</style><img src="/static/x.png">');
            $this->assertSame($page, $on->rewrite($page), $css);
        }
        $elsewhere = [
            '<style type="text/x-template">.a{background-image:url(/media/wysiwyg/a.jpg)}</style>',
            '<script>var s = "<style>.a{background-image:url(/media/wysiwyg/a.jpg)}</style>";</script>',
            '<template><style>.a{background-image:url(/media/wysiwyg/a.jpg)}</style></template>',
            '<!-- <style>.a{background-image:url(/media/wysiwyg/a.jpg)}</style> -->',
            '<div style="background-image:url(/media/wysiwyg/a.jpg)"></div>',
            '<link rel="preload" as="image" type="image/jpeg" href="/media/wysiwyg/a.jpg">'
                . '<style>.a{background-image:url(/media/wysiwyg/a.jpg)}</style>',
            '<style>.a{background-image:url(/media/wysiwyg/a.jpg)}',
        ];
        foreach ($elsewhere as $body) {
            $page = $this->page($body . '<img src="/static/x.png">');
            $this->assertSame($page, $on->rewrite($page), $body);
        }
    }

    public function testAPictureBehindAChangedStyleElementIsStillWrapped(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        $on = $this->rewriter([Settings::XML_PATH_BACKGROUNDS => true]);
        $page = $this->page(
            '<img src="/media/wysiwyg/a.jpg"><style media="screen">.a{background-image:url(/media/wysiwyg/a.jpg)}'
            . '</style><img src="/media/wysiwyg/a.jpg">'
        );
        $img = '<picture data-rustprism>' . self::WEBP_A . '<img src="/media/wysiwyg/a.jpg"></picture>';

        $this->assertSame(
            $this->page(
                $img . '<style media="screen">.a{background-image:url(/media/wysiwyg/a.jpg);background-image:'
                . 'image-set(url("/media/optimized/wysiwyg/a.jpg.webp") type("image/webp"),'
                . 'url("/media/wysiwyg/a.jpg"))}</style>' . $img
            ),
            $on->rewrite($page)
        );
    }

    public function testAPictureWithoutASizeGetsItsWidthAndHeightFromItsFile(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAYAAACddGYaAAAAEUlEQVR4nGNkYGD4z4AEmBgAEBkBA2uVJCQAAAAASUVORK5CYII=');
        $this->sandbox->media('wysiwyg/s.png', (string) $png);
        $this->sandbox->media('wysiwyg/t.png', 'no picture at all');
        $on = $this->rewriter([Settings::XML_PATH_DIMENSIONS => true]);
        $stay = '<img src="/media/wysiwyg/s.png" width="9"><img src="/media/wysiwyg/s.png" height="9">'
            . '<img data-src="/media/wysiwyg/s.png" src="/media/wysiwyg/s.png"><img src="/media/wysiwyg/t.png">'
            . '<img src="/static/x.png"><img src="/media/wysiwyg/gone.png">';
        $page = $this->page('<img src="/media/wysiwyg/s.png" alt="a">' . $stay);

        $this->assertSame($page, $this->rewriter()->rewrite($page));
        $out = $on->rewrite($page);
        $this->assertSame($this->page('<img width="3" height="2" src="/media/wysiwyg/s.png" alt="a">' . $stay), $out);
        $this->assertSame($out, $on->rewrite($out), 'a second pass changes nothing');
    }

    /**
     * A product page: the gallery's placeholder picture and the data its script is started with.
     *
     * @param string $data the gallery items as JSON
     * @param string $before what stands in front of the placeholder
     * @return string
     */
    private function productPage(string $data, string $before = ''): string
    {
        return $this->page('<main>' . $before . '<div class="gallery-placeholder" data-gallery-role="gallery-placeholder">'
            . '<img alt="main product photo" class="gallery-placeholder__image" src="/media/catalog/product/cache/h1/a/b/ab.jpg"'
            . ' width="700" height="700"></div><script type="text/x-magento-init">{"[data-gallery-role=gallery-placeholder]":'
            . '{"mage/gallery/gallery":{"data":' . $data . ',"options":{"nav":"thumbs"}}}}</script></main>');
    }

    public function testTheGalleryGetsMarksForItsCopiesAndItsPlaceholderIsAPictureLikeAnyOther(): void
    {
        $this->done('webp', 'catalog/product/cache/h1/a/b/ab.jpg', 'catalog/product/cache/h2/a/b/ab.jpg');
        $this->done('avif', 'catalog/product/cache/h1/a/b/ab.jpg');
        $this->sandbox->media('catalog/product/cache/h3/a/b/ab.jpg', 'an original', 1000);
        $data = '[{"thumb":"\/media\/catalog\/product\/cache\/h2\/a\/b\/ab.jpg","img":"\/media\/catalog\/product\/cache\/h1\/a\/b\/ab.jpg",'
            . '"full":"\/media\/catalog\/product\/cache\/h3\/a\/b\/ab.jpg","caption":"a \"quoted\" name","isMain":true}]';
        $on = $this->rewriter([Settings::XML_PATH_FORMATS => 'avif,webp', Settings::XML_PATH_GALLERY => true]);

        $out = $on->rewrite($this->productPage($data));

        $this->assertStringContainsString('"thumb":"\/media\/catalog\/product\/cache\/h2\/a\/b\/ab.jpg#rp=w,7"', $out);
        $this->assertStringContainsString('"img":"\/media\/catalog\/product\/cache\/h1\/a\/b\/ab.jpg#rp=aw,7"', $out);
        $this->assertStringContainsString('"full":"\/media\/catalog\/product\/cache\/h3\/a\/b\/ab.jpg","caption"', $out);
        $this->assertStringContainsString('"caption":"a \"quoted\" name","isMain":true', $out, 'nothing else of the data changes');
        $this->assertSame(1, substr_count($out, GalleryData::PROBE));
        $this->assertStringContainsString(GalleryData::PROBE . '<script type="text/x-magento-init">', $out);
        $this->assertStringContainsString(
            '<picture data-rustprism><source type="image/avif" srcset="/media/optimized/catalog/product/cache/h1/a/b/ab.jpg.avif">'
            . '<source type="image/webp" srcset="/media/optimized/catalog/product/cache/h1/a/b/ab.jpg.webp">'
            . '<img alt="main product photo" class="gallery-placeholder__image"',
            $out
        );
        $this->assertSame($out, $on->rewrite($out), 'a second pass changes nothing');
        $this->assertSame(7, strlen('/media/'), 'the number in a mark is the length of the URL up to the media directory');
    }

    public function testWithTheGallerySettingOffAProductPageStaysAsItWas(): void
    {
        $this->done('webp', 'catalog/product/cache/h1/a/b/ab.jpg');
        $page = $this->productPage('[{"img":"\/media\/catalog\/product\/cache\/h1\/a\/b\/ab.jpg"}]');

        $this->assertSame($page, $this->rewriter()->rewrite($page));
        $this->assertSame($page, $this->rewriter([Settings::XML_PATH_GALLERY => false])->rewrite($page));
    }

    public function testTheGalleryPlaceholderIsLoadedFirst(): void
    {
        $this->done('webp', 'catalog/product/cache/h1/a/b/ab.jpg');
        $on = $this->rewriter([Settings::XML_PATH_GALLERY => true, Settings::XML_PATH_PRIORITY => true,
            Settings::XML_PATH_LAZY => true]);

        $out = $on->rewrite($this->productPage('[{"img":"\/media\/catalog\/product\/cache\/h1\/a\/b\/ab.jpg"}]'));

        $this->assertStringContainsString('<img fetchpriority="high" alt="main product photo" class="gallery-placeholder__image"', $out);
        $off = $this->rewriter([Settings::XML_PATH_PRIORITY => true, Settings::XML_PATH_LAZY => true])
            ->rewrite($this->productPage('[]'));
        $this->assertStringNotContainsString('fetchpriority', $off, 'without the gallery setting the placeholder is left alone');
    }

    public function testOnlyGalleryItemsInDataScriptsAreMarked(): void
    {
        $this->done('webp', 'wysiwyg/a.jpg');
        $this->sandbox->media('wysiwyg/none.jpg', 'an original', 1000);
        $on = $this->rewriter([Settings::XML_PATH_GALLERY => true]);
        $stay = [
            '<script type="text/x-magento-init">{"*":{"x":{"image":"\/media\/wysiwyg\/a.jpg"}}}</script>',
            '<script type="text/x-magento-init">{"*":{"x":{"img":"\/media\/wysiwyg\/none.jpg"}}}</script>',
            '<script type="text/x-magento-init">{"*":{"x":{"img":"\/media\/wysiwyg\/a.jpg?v=2"}}}</script>',
            '<script type="text/x-magento-init">{"*":{"x":{"img":"https:\/\/other.example\/media\/wysiwyg\/a.jpg"}}}</script>',
            '<script type="text/x-magento-init">{"*":{"x":{"img":"\/media\/wysiwyg\/a.jpg#rp=w,7"}}}</script>',
            '<script type="text/x-magento-init">{"*":{"x":{"img":["\/media\/wysiwyg\/a.jpg"]}}}</script>',
            '<script>var data = {"img":"\/media\/wysiwyg\/a.jpg"};</script>',
            '<script type="application/json">{"img":"\/media\/wysiwyg\/a.jpg"}</script>',
            '<div data-rustprism-skip><script type="text/x-magento-init">{"*":{"x":{"img":"\/media\/wysiwyg\/a.jpg"}}}</script></div>',
            '<!-- <script type="text/x-magento-init">{"*":{"x":{"img":"\/media\/wysiwyg\/a.jpg"}}}</script> -->',
            '<script type="text/x-magento-init">{"*":{"x":{"img":"\/media\/wysiwyg\/a.jpg"}}}',
        ];
        foreach ($stay as $body) {
            $page = $this->page($body . '<img src="/static/x.png">');
            $this->assertSame($page, $on->rewrite($page), $body);
        }
        $page = $this->page('<script type="text/x-magento-init">{"*":{"x":{"images":{"7":[{"thumb":"/media/wysiwyg/a.jpg",'
            . ' "img" : "https://shop.test/media/wysiwyg/a.jpg"}]}}}}</script><img src="/static/x.png">');
        $out = $on->rewrite($page);
        $this->assertStringContainsString('"thumb":"/media/wysiwyg/a.jpg#rp=w,7"', $out, 'the items an option brings');
        $this->assertStringContainsString('"img" : "https://shop.test/media/wysiwyg/a.jpg#rp=w,24"', $out);
    }

    public function testTheGalleryScriptKnowsTheMarkAndTheCopyFolder(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 4) . '/view/frontend/web/js/gallery-copies.js');
        $this->assertStringContainsString("COPY_FOLDER = '" . Settings::COPY_FOLDER . "/'", $script);
        $this->assertStringContainsString('/' . GalleryData::MARK . '([aw]{1,2}),(\d+)$/', $script);
        $this->assertStringContainsString('picture[data-rustprism-probe] > img', $script);
        $this->assertStringContainsString('<picture data-rustprism-probe hidden>', GalleryData::PROBE);
        $config = (string) file_get_contents(dirname(__DIR__, 4) . '/view/frontend/requirejs-config.js');
        $this->assertStringContainsString("'mage/gallery/gallery'", $config);
        $this->assertStringContainsString("'Storeframe_Rustprism/js/gallery-copies': true", $config);
    }
}
