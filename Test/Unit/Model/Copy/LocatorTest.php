<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Locator;
use Storeframe\Rustprism\Test\Unit\Fixture\FixedClock;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;
use Storeframe\Rustprism\Test\Unit\Fixture\Shop;

/**
 * From a picture's URL to its media path, its file, and the path, URL and state of its copy.
 */
class LocatorTest extends TestCase
{
    /**
     * @var Sandbox
     */
    private Sandbox $sandbox;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    private function locator(?StoreManagerInterface $stores = null): Locator
    {
        return new Locator($stores ?? Shop::stores(), $this->sandbox->mediaFilesystem(), Shop::settings(), new FixedClock());
    }

    /**
     * @return array<string, array{string, string|null, string|null}> URL, media path, copy URL
     */
    public static function urls(): array
    {
        $copy = 'https://shop.test/media/optimized/catalog/product/a/b/ab.jpg.webp';
        return [
            'absolute' => ['https://shop.test/media/catalog/product/a/b/ab.jpg', 'catalog/product/a/b/ab.jpg', $copy],
            'host in capitals' => ['HTTPS://Shop.Test/media/catalog/product/a/b/ab.jpg', 'catalog/product/a/b/ab.jpg',
                'HTTPS://Shop.Test/media/optimized/catalog/product/a/b/ab.jpg.webp'],
            'protocol-relative' => ['//shop.test/media/catalog/product/a/b/ab.jpg', 'catalog/product/a/b/ab.jpg',
                '//shop.test/media/optimized/catalog/product/a/b/ab.jpg.webp'],
            'root-relative' => ['/media/catalog/product/a/b/ab.jpg', 'catalog/product/a/b/ab.jpg',
                '/media/optimized/catalog/product/a/b/ab.jpg.webp'],
            'surrounding spaces' => ["  /media/wysiwyg/x.png\n", 'wysiwyg/x.png', '/media/optimized/wysiwyg/x.png.webp'],
            'resized picture' => ['/media/catalog/product/cache/0f3c/a/b/ab.jpeg', 'catalog/product/cache/0f3c/a/b/ab.jpeg',
                '/media/optimized/catalog/product/cache/0f3c/a/b/ab.jpeg.webp'],
            'extension in capitals' => ['/media/wysiwyg/X.JPG', 'wysiwyg/X.JPG', '/media/optimized/wysiwyg/X.JPG.webp'],
            'encoded space' => ['/media/wysiwyg/my%20banner.jpg', 'wysiwyg/my banner.jpg',
                '/media/optimized/wysiwyg/my%20banner.jpg.webp'],
            'encoded letters' => ['/media/wysiwyg/caf%C3%A9.jpg', "wysiwyg/caf\u{e9}.jpg", '/media/optimized/wysiwyg/caf%C3%A9.jpg.webp'],
            'plus is a plus' => ['/media/wysiwyg/a+b.jpg', 'wysiwyg/a+b.jpg', '/media/optimized/wysiwyg/a+b.jpg.webp'],

            'store code that Magento adds' => ['https://shop.test/media/catalog/product/a/b/ab.jpg?___store=default',
                'catalog/product/a/b/ab.jpg', $copy],
            'store code with digits and underscore' => ['/media/wysiwyg/x.png?___store=nl_2', 'wysiwyg/x.png',
                '/media/optimized/wysiwyg/x.png.webp'],

            'empty' => ['', null, null],
            'query string' => ['/media/wysiwyg/x.jpg?v=2', null, null],
            'size in the query' => ['/media/wysiwyg/x.jpg?width=200&height=200', null, null],
            'store code and more' => ['/media/wysiwyg/x.jpg?___store=default&width=200', null, null],
            'store code behind something else' => ['/media/wysiwyg/x.jpg?width=200&___store=default', null, null],
            'store code twice' => ['/media/wysiwyg/x.jpg?___store=default?___store=default', null, null],
            'store code and a fragment' => ['/media/wysiwyg/x.jpg?___store=default#top', null, null],
            'empty store code' => ['/media/wysiwyg/x.jpg?___store=', null, null],
            'store code that is none' => ['/media/wysiwyg/x.jpg?___store=a/../b', null, null],
            'store code on another host' => ['https://cdn.example.com/media/wysiwyg/x.jpg?___store=default', null, null],
            'store code on a folder that is not public' => ['/media/customer/a/x.jpg?___store=default', null, null],
            'fragment' => ['/media/wysiwyg/x.jpg#top', null, null],
            'entity' => ['/media/wysiwyg/x.jpg&amp;y', null, null],
            'data URI' => ['data:image/gif;base64,R0lGODlhAQABAAAAACw=', null, null],
            'another host' => ['https://cdn.example.com/media/wysiwyg/x.jpg', null, null],
            'another host, protocol-relative' => ['//cdn.example.com/media/wysiwyg/x.jpg', null, null],
            'host that only starts alike' => ['https://shop.test.example.com/media/wysiwyg/x.jpg', null, null],
            'another port' => ['https://shop.test:8443/media/wysiwyg/x.jpg', null, null],
            'plain http where the shop has none' => ['http://shop.test/media/wysiwyg/x.jpg', null, null],
            'not under media' => ['/static/frontend/x.jpg', null, null],
            'media as a name only' => ['/mediax/wysiwyg/x.jpg', null, null],
            'relative' => ['media/wysiwyg/x.jpg', null, null],
            'traversal' => ['/media/wysiwyg/../../app/etc/x.jpg', null, null],
            'encoded traversal' => ['/media/wysiwyg/%2e%2e/%2e%2e/x.jpg', null, null],
            'encoded slash traversal' => ['/media/wysiwyg/..%2f..%2fx.jpg', null, null],
            'dot segment' => ['/media/wysiwyg/./x.jpg', null, null],
            'double slash' => ['/media/wysiwyg//x.jpg', null, null],
            'backslash' => ['/media/wysiwyg\\x.jpg', null, null],
            'encoded backslash' => ['/media/wysiwyg/a%5C..%5Cx.jpg', null, null],
            'encoded null byte' => ['/media/wysiwyg/x.jpg%00.png', null, null],
            'encoded line break' => ['/media/wysiwyg/x%0A.jpg', null, null],
            'invalid UTF-8' => ['/media/wysiwyg/x%FF.jpg', null, null],
            'leading dash' => ['/media/-wysiwyg/x.jpg', null, null],
            'space' => ['/media/wysiwyg/my banner.jpg', null, null],
            'quote' => ['/media/wysiwyg/x".jpg', null, null],
            'the media folder itself' => ['/media/', null, null],
            'any media folder' => ['/media/logo/stores/1/logo.png', 'logo/stores/1/logo.png',
                '/media/optimized/logo/stores/1/logo.png.webp'],
            'a folder that is not public' => ['/media/customer/a/x.jpg', null, null],
            'the copy folder' => ['/media/optimized/wysiwyg/x.jpg', null, null],
            'a temporary folder' => ['/media/catalog/product/tmp/x.jpg', null, null],
            'not a picture the program reads' => ['/media/wysiwyg/x.gif', null, null],
            'a vector picture' => ['/media/wysiwyg/x.svg', null, null],
            'a copy format already' => ['/media/wysiwyg/x.webp', null, null],
            'no extension' => ['/media/wysiwyg/x', null, null],
        ];
    }

    public function testAUrlIsAMediaPictureOrNothing(): void
    {
        $locator = $this->locator();
        foreach (self::urls() as $case => [$url, $path, $copyUrl]) {
            $located = $locator->fromUrl($url);

            $this->assertSame($path, $located['path'] ?? null, $case);
            if ($located !== null) {
                $this->assertSame($copyUrl, $locator->copyUrl($located, 'webp'), $case);
            }
        }
    }

    public function testSecureAndPlainBaseUrlsAreBothTheShops(): void
    {
        $locator = $this->locator(Shop::stores(
            'https://shop.test/media/',
            'http://shop.test/media/',
            'https://shop.test/',
            'http://shop.test/'
        ));

        $this->assertSame('wysiwyg/x.jpg', $locator->fromUrl('https://shop.test/media/wysiwyg/x.jpg')['path']);
        $this->assertSame('wysiwyg/x.jpg', $locator->fromUrl('http://shop.test/media/wysiwyg/x.jpg')['path']);
        $this->assertSame(
            'http://shop.test/media/optimized/wysiwyg/x.jpg.avif',
            $locator->copyUrl($locator->fromUrl('http://shop.test/media/wysiwyg/x.jpg'), 'avif')
        );
    }

    public function testAMediaHostOfItsOwnIsKnownAndRootRelativeUrlsAreThenNotMedia(): void
    {
        $locator = $this->locator(Shop::stores('https://media.shop.test/pub/media/'));

        $located = $locator->fromUrl('https://media.shop.test/pub/media/wysiwyg/x.jpg');
        $this->assertSame('wysiwyg/x.jpg', $located['path']);
        $this->assertSame(
            'https://media.shop.test/pub/media/optimized/wysiwyg/x.jpg.webp',
            $locator->copyUrl($located, 'webp')
        );
        $this->assertSame('wysiwyg/x.jpg', $locator->fromUrl('//media.shop.test/pub/media/wysiwyg/x.jpg')['path']);
        $this->assertNull($locator->fromUrl('/pub/media/wysiwyg/x.jpg'), 'the page host is not the media host');
        $this->assertNull($locator->fromUrl('https://shop.test/pub/media/wysiwyg/x.jpg'));
    }

    public function testAStoreWithItsOwnMediaPathIsRead(): void
    {
        $locator = $this->locator(Shop::stores('https://shop.test/shop-b/media/', null, 'https://shop.test/shop-b/'));

        $this->assertSame('wysiwyg/x.jpg', $locator->fromUrl('/shop-b/media/wysiwyg/x.jpg')['path']);
        $this->assertNull($locator->fromUrl('/media/wysiwyg/x.jpg'));
    }

    public function testAStoreThatCannotSayItsBaseUrlsMatchesNothing(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $locator = $this->locator($stores);

        $this->assertNull($locator->fromUrl('/media/wysiwyg/x.jpg'));
        $this->assertNull($locator->fromUrl('https://shop.test/media/wysiwyg/x.jpg'));
    }

    public function testABaseUrlThatIsNoUrlMatchesNothing(): void
    {
        $locator = $this->locator(Shop::stores('{{unsecure_base_url}}media/'));

        $this->assertNull($locator->fromUrl('/media/wysiwyg/x.jpg'));
    }

    /**
     * @return array<string, array{string, bool}> path, whether it gets copies
     */
    public static function paths(): array
    {
        return [
            'product picture' => ['catalog/product/a/b/ab.jpg', true],
            'resized picture' => ['catalog/product/cache/0f3c/a/b/ab.jpg', true],
            'category picture' => ['catalog/category/c.png', true],
            'content picture' => ['wysiwyg/x.JPEG', true],
            'any other folder' => ['logo/x.png', true],
            'directly in the media directory' => ['x.png', true],
            'copy folder' => ['optimized/wysiwyg/x.jpg', false],
            'tmp' => ['tmp/catalog/product/x.jpg', false],
            'tmp below' => ['catalog/tmp/category/x.jpg', false],
            'captcha' => ['captcha/base/x.png', false],
            'import' => ['import/x.jpg', false],
            'import and export' => ['importexport/x.jpg', false],
            'customer' => ['customer/a/b/x.jpg', false],
            'customer addresses' => ['customer_address/a/b/x.jpg', false],
            'custom options' => ['custom_options/quote/a/b/x.jpg', false],
            'downloadable' => ['downloadable/files/x.jpg', false],
            'a folder that only starts like one of them' => ['customers/x.jpg', true],
            'not a picture' => ['wysiwyg/x.pdf', false],
            'traversal' => ['wysiwyg/../x.jpg', false],
            'absolute' => ['/wysiwyg/x.jpg', false],
            'empty' => ['', false],
            'too long' => ['wysiwyg/' . str_repeat('a', 1020) . '.jpg', false],
        ];
    }

    public function testWhichPathsGetCopies(): void
    {
        $locator = $this->locator();
        foreach (self::paths() as $case => [$path, $eligible]) {
            $this->assertSame($eligible, $locator->eligible($path), $case);
        }
    }

    public function testACopyLivesInTheCopyFolderUnderTheFullNameOfTheOriginal(): void
    {
        $locator = $this->locator();

        $this->assertSame(
            'optimized/catalog/product/a/b/ab.jpg.avif',
            $locator->copyPath('catalog/product/a/b/ab.jpg', 'avif')
        );
        $this->assertSame(
            'optimized/catalog/product/a/b/ab.png.avif',
            $locator->copyPath('catalog/product/a/b/ab.png', 'avif')
        );
        $this->assertSame(
            $this->sandbox->root . '/media/optimized/wysiwyg/deep/x.jpg.webp',
            $locator->prepare('wysiwyg/deep/x.jpg', 'webp')
        );
        $this->assertDirectoryExists($this->sandbox->root . '/media/optimized/wysiwyg/deep', 'the folder is made');
    }

    public function testACopyIsOfferedWhileItHasContentAndIsNotOlderThanItsOriginal(): void
    {
        $this->sandbox->media('wysiwyg/same.jpg', 'original', 1000);
        $this->sandbox->media('optimized/wysiwyg/same.jpg.webp', 'copy', 1000);
        $this->sandbox->media('wysiwyg/newer-copy.jpg', 'original', 1000);
        $this->sandbox->media('optimized/wysiwyg/newer-copy.jpg.webp', 'copy', 1001);
        $this->sandbox->media('wysiwyg/replaced.jpg', 'original', 1001);
        $this->sandbox->media('optimized/wysiwyg/replaced.jpg.webp', 'copy', 1000);
        $this->sandbox->media('wysiwyg/marker.jpg', 'original', 1000);
        $this->sandbox->media('optimized/wysiwyg/marker.jpg.webp', '', 1000);
        $this->sandbox->media('wysiwyg/none.jpg', 'original', 1000);
        $this->sandbox->media('optimized/wysiwyg/orphan.jpg.webp', 'copy', 1000);
        mkdir($this->sandbox->root . '/media/optimized/wysiwyg/folder.jpg.webp');
        $this->sandbox->media('wysiwyg/folder.jpg', 'original', 1000);
        $locator = $this->locator();

        $this->assertTrue($locator->offered('wysiwyg/same.jpg', 'webp'));
        $this->assertTrue($locator->offered('wysiwyg/newer-copy.jpg', 'webp'));
        $this->assertFalse($locator->offered('wysiwyg/replaced.jpg', 'webp'), 'older than the original');
        $this->assertFalse($locator->offered('wysiwyg/marker.jpg', 'webp'), 'an empty file is a marker');
        $this->assertFalse($locator->offered('wysiwyg/none.jpg', 'webp'));
        $this->assertFalse($locator->offered('wysiwyg/orphan.jpg', 'webp'), 'the original is gone');
        $this->assertFalse($locator->offered('wysiwyg/folder.jpg', 'webp'), 'a folder is no copy');
        $this->assertFalse($locator->offered('wysiwyg/same.jpg', 'avif'), 'each format has its own copy');
    }

    public function testWhatAPageSawIsRememberedForTheRequestOnly(): void
    {
        $this->sandbox->media('wysiwyg/x.jpg', 'original', 1000);
        $copy = $this->sandbox->media('optimized/wysiwyg/x.jpg.webp', 'copy', 1000);
        $locator = $this->locator();

        $this->assertTrue($locator->offered('wysiwyg/x.jpg', 'webp'));
        unlink($copy);
        $this->assertTrue($locator->offered('wysiwyg/x.jpg', 'webp'), 'no second look in the same request');
        $locator->_resetState();
        $this->assertFalse($locator->offered('wysiwyg/x.jpg', 'webp'));
    }

    public function testTheStateOfACopyIsReadFromItsFile(): void
    {
        $this->sandbox->media('optimized/wysiwyg/a.jpg.webp', 'copy', 1000);
        $this->sandbox->media('optimized/wysiwyg/b.jpg.webp', '', 1000);
        $locator = $this->locator();

        $state = $locator->copyState('wysiwyg/a.jpg', 'webp', 1000);
        $this->assertSame(['copy', 4], [$state['kind'], $state['size']]);
        $this->assertEqualsWithDelta(time(), $state['changed'], 60, 'when the file was written');
        $this->assertSame('copy', $locator->copyState('wysiwyg/a.jpg', 'webp', 999)['kind']);
        $this->assertNull($locator->copyState('wysiwyg/a.jpg', 'webp', 1001), 'the original is newer');
        $marker = $locator->copyState('wysiwyg/b.jpg', 'webp', 1000);
        $this->assertSame(['marker', 0], [$marker['kind'], $marker['size']]);
        $this->assertNull(
            $locator->copyState('wysiwyg/b.jpg', 'webp', 1001),
            'a marker is tried again for a newer original'
        );
        $this->assertNull($locator->copyState('wysiwyg/c.jpg', 'webp', 1000));
    }

    public function testAWrittenCopyGetsTheTimeOfItsOriginalAndAMarkerIsAnEmptyFileWithThatTime(): void
    {
        $locator = $this->locator();
        $copy = $this->sandbox->media('optimized/wysiwyg/a.jpg.webp', 'copy');

        $this->assertTrue($locator->seal('wysiwyg/a.jpg', 'webp', 1234));
        clearstatcache();
        $this->assertSame(1234, filemtime($copy));
        $this->assertSame('copy', file_get_contents($copy));
        $this->assertFalse($locator->seal('wysiwyg/missing.jpg', 'webp', 1234));

        $locator->mark('wysiwyg/a.jpg', 'webp', 2345);
        $locator->mark('wysiwyg/new/b.png', 'avif', 2345);
        clearstatcache();
        $this->assertSame(0, filesize($copy), 'a copy that was there is emptied');
        $this->assertSame(2345, filemtime($copy));
        $this->assertSame(0, filesize($this->sandbox->root . '/media/optimized/wysiwyg/new/b.png.avif'));
        $this->assertFalse($locator->seal('wysiwyg/a.jpg', 'webp', 3456), 'a marker is no copy');
    }

    public function testTheOriginalIsARegularFileInsideTheMediaDirectory(): void
    {
        $file = $this->sandbox->media('wysiwyg/x.jpg', '12345', 1_700_000_000);
        $locator = $this->locator();

        $this->assertSame(['file' => $file, 'size' => 5, 'mtime' => 1_700_000_000], $locator->source('wysiwyg/x.jpg'));
        $this->assertNull($locator->source('wysiwyg/missing.jpg'));
        $this->assertNull($locator->source('wysiwyg'), 'a folder');
        $this->assertNull($locator->source('wysiwyg/../../var/x.jpg'));
        $this->assertNull($locator->source('../media/wysiwyg/x.jpg'));
    }

    public function testALinkOutOfTheMediaDirectoryIsNotAnOriginal(): void
    {
        $outside = $this->sandbox->root . '/secret.jpg';
        file_put_contents($outside, 'outside');
        $this->sandbox->media('wysiwyg/x.jpg');
        symlink($outside, $this->sandbox->root . '/media/wysiwyg/link.jpg');
        mkdir($this->sandbox->root . '/elsewhere');
        file_put_contents($this->sandbox->root . '/elsewhere/y.jpg', 'outside');
        symlink($this->sandbox->root . '/elsewhere', $this->sandbox->root . '/media/wysiwyg/folder');
        symlink($this->sandbox->root . '/media/wysiwyg/x.jpg', $this->sandbox->root . '/media/wysiwyg/inside.jpg');
        $locator = $this->locator();

        $this->assertNull($locator->source('wysiwyg/link.jpg'));
        $this->assertNull($locator->source('wysiwyg/folder/y.jpg'));
        $this->assertNotNull(
            $locator->source('wysiwyg/inside.jpg'),
            'a link that stays inside is a file like any other'
        );
    }

    public function testAMediaDirectoryThatIsItselfALinkWorks(): void
    {
        rename($this->sandbox->root . '/media', $this->sandbox->root . '/shared-media');
        symlink($this->sandbox->root . '/shared-media', $this->sandbox->root . '/media');
        $this->sandbox->media('wysiwyg/x.jpg', 'abc');

        $this->assertSame(3, $this->locator()->source('wysiwyg/x.jpg')['size']);
    }
}
