<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Locator;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;
use Storeframe\Rustprism\Test\Unit\Fixture\Shop;

/**
 * From a picture's URL to its media path, its file and the path and URL of its copy.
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

    private function locator(?StoreManagerInterface $stores = null, array $settings = []): Locator
    {
        return new Locator($stores ?? Shop::stores(), $this->sandbox->mediaFilesystem(), Shop::settings($settings));
    }

    /**
     * @return array<string, array{string, string|null, string|null}> URL, media path, copy URL
     */
    public static function urls(): array
    {
        $copy = 'https://shop.test/media/rustprism/catalog/product/a/b/ab.jpg.webp';
        return [
            'absolute' => ['https://shop.test/media/catalog/product/a/b/ab.jpg', 'catalog/product/a/b/ab.jpg', $copy],
            'host in capitals' => ['HTTPS://Shop.Test/media/catalog/product/a/b/ab.jpg', 'catalog/product/a/b/ab.jpg',
                'HTTPS://Shop.Test/media/rustprism/catalog/product/a/b/ab.jpg.webp'],
            'protocol-relative' => ['//shop.test/media/catalog/product/a/b/ab.jpg', 'catalog/product/a/b/ab.jpg',
                '//shop.test/media/rustprism/catalog/product/a/b/ab.jpg.webp'],
            'root-relative' => ['/media/catalog/product/a/b/ab.jpg', 'catalog/product/a/b/ab.jpg',
                '/media/rustprism/catalog/product/a/b/ab.jpg.webp'],
            'surrounding spaces' => ["  /media/wysiwyg/x.png\n", 'wysiwyg/x.png', '/media/rustprism/wysiwyg/x.png.webp'],
            'resized picture' => ['/media/catalog/product/cache/0f3c/a/b/ab.jpeg', 'catalog/product/cache/0f3c/a/b/ab.jpeg',
                '/media/rustprism/catalog/product/cache/0f3c/a/b/ab.jpeg.webp'],
            'extension in capitals' => ['/media/wysiwyg/X.JPG', 'wysiwyg/X.JPG', '/media/rustprism/wysiwyg/X.JPG.webp'],
            'encoded space' => ['/media/wysiwyg/my%20banner.jpg', 'wysiwyg/my banner.jpg',
                '/media/rustprism/wysiwyg/my%20banner.jpg.webp'],
            'encoded letters' => ['/media/wysiwyg/caf%C3%A9.jpg', "wysiwyg/caf\u{e9}.jpg", '/media/rustprism/wysiwyg/caf%C3%A9.jpg.webp'],
            'plus is a plus' => ['/media/wysiwyg/a+b.jpg', 'wysiwyg/a+b.jpg', '/media/rustprism/wysiwyg/a+b.jpg.webp'],

            'empty' => ['', null, null],
            'query string' => ['/media/wysiwyg/x.jpg?v=2', null, null],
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
            'outside the roots' => ['/media/logo/stores/1/logo.png', null, null],
            'a root as a name only' => ['/media/wysiwygs/x.jpg', null, null],
            'the copy folder' => ['/media/rustprism/wysiwyg/x.jpg', null, null],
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
            'http://shop.test/media/rustprism/wysiwyg/x.jpg.avif',
            $locator->copyUrl($locator->fromUrl('http://shop.test/media/wysiwyg/x.jpg'), 'avif')
        );
    }

    public function testAMediaHostOfItsOwnIsKnownAndRootRelativeUrlsAreThenNotMedia(): void
    {
        $locator = $this->locator(Shop::stores('https://media.shop.test/pub/media/'));

        $located = $locator->fromUrl('https://media.shop.test/pub/media/wysiwyg/x.jpg');
        $this->assertSame('wysiwyg/x.jpg', $located['path']);
        $this->assertSame('https://media.shop.test/pub/media/rustprism/wysiwyg/x.jpg.webp', $locator->copyUrl($located, 'webp'));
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

    public function testABaseUrlThatIsNoUrlMatchesNothing(): void
    {
        $locator = $this->locator(Shop::stores('{{unsecure_base_url}}media/'));

        $this->assertNull($locator->fromUrl('/media/wysiwyg/x.jpg'));
    }

    public function testTheRootsAreASetting(): void
    {
        $locator = $this->locator(null, [Settings::XML_PATH_ROOTS => 'logo']);

        $this->assertSame('logo/stores/1/logo.png', $locator->fromUrl('/media/logo/stores/1/logo.png')['path']);
        $this->assertNull($locator->fromUrl('/media/wysiwyg/x.jpg'));
        $this->assertNull($this->locator(null, [Settings::XML_PATH_ROOTS => ''])->fromUrl('/media/wysiwyg/x.jpg'));
    }

    /**
     * @return array<string, array{string, bool, bool}> path, eligible under the roots, eligible when named by hand
     */
    public static function paths(): array
    {
        return [
            'product picture' => ['catalog/product/a/b/ab.jpg', true, true],
            'category picture' => ['catalog/category/c.png', true, true],
            'outside the roots' => ['logo/x.png', false, true],
            'copy folder' => ['rustprism/wysiwyg/x.jpg', false, false],
            'tmp' => ['tmp/catalog/product/x.jpg', false, false],
            'tmp below' => ['catalog/tmp/category/x.jpg', false, false],
            'captcha' => ['captcha/base/x.png', false, false],
            'import' => ['import/x.jpg', false, false],
            'customer' => ['customer/a/b/x.jpg', false, false],
            'customer addresses' => ['customer_address/a/b/x.jpg', false, false],
            'downloadable' => ['downloadable/files/x.jpg', false, false],
            'not a picture' => ['wysiwyg/x.pdf', false, false],
            'traversal' => ['wysiwyg/../x.jpg', false, false],
            'absolute' => ['/wysiwyg/x.jpg', false, false],
            'empty' => ['', false, false],
            'too long' => ['wysiwyg/' . str_repeat('a', 1020) . '.jpg', false, false],
        ];
    }

    public function testWhichPathsGetCopies(): void
    {
        $locator = $this->locator();
        foreach (self::paths() as $case => [$path, $underRoots, $byHand]) {
            $this->assertSame($underRoots, $locator->eligible($path), $case);
            $this->assertSame($byHand, $locator->eligible($path, false), $case . ', named by hand');
        }
    }

    public function testACopyLivesInTheCopyFolderUnderTheFullNameOfTheOriginal(): void
    {
        $locator = $this->locator();

        $this->assertSame('rustprism/catalog/product/a/b/ab.jpg.avif', $locator->copyPath('catalog/product/a/b/ab.jpg', 'avif'));
        $this->assertSame('rustprism/catalog/product/a/b/ab.png.avif', $locator->copyPath('catalog/product/a/b/ab.png', 'avif'));
        $this->assertSame(
            $this->sandbox->root . '/media/rustprism/wysiwyg/x.jpg.webp',
            $locator->copyFile('wysiwyg/x.jpg', 'webp')
        );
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
        $this->assertNotNull($locator->source('wysiwyg/inside.jpg'), 'a link that stays inside is a file like any other');
    }

    public function testAMediaDirectoryThatIsItselfALinkWorks(): void
    {
        rename($this->sandbox->root . '/media', $this->sandbox->root . '/shared-media');
        symlink($this->sandbox->root . '/shared-media', $this->sandbox->root . '/media');
        $this->sandbox->media('wysiwyg/x.jpg', 'abc');

        $this->assertSame(3, $this->locator()->source('wysiwyg/x.jpg')['size']);
    }

    public function testTheFolderOfACopyIsMadeAndACopyIsRemoved(): void
    {
        $locator = $this->locator();

        $locator->prepare('wysiwyg/deep/x.jpg');
        $this->assertDirectoryExists($this->sandbox->root . '/media/rustprism/wysiwyg/deep');

        file_put_contents($locator->copyFile('wysiwyg/deep/x.jpg', 'webp'), 'copy');
        $this->assertTrue($locator->hasCopy('wysiwyg/deep/x.jpg', 'webp'));
        $locator->removeCopy('wysiwyg/deep/x.jpg', 'webp');
        $this->assertFileDoesNotExist($this->sandbox->root . '/media/rustprism/wysiwyg/deep/x.jpg.webp');
        $this->assertFalse($locator->hasCopy('wysiwyg/deep/x.jpg', 'webp'));
        $locator->removeCopy('wysiwyg/deep/x.jpg', 'webp');
        $this->assertDirectoryExists($this->sandbox->root . '/media/rustprism/wysiwyg/deep', 'nothing else is touched');
    }
}
