<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Discovery;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\WorkList;
use Storeframe\Rustprism\Test\Unit\Fixture\CopyKit;
use Storeframe\Rustprism\Test\Unit\Fixture\MemoryCache;

/**
 * Finding the pictures under the media folders and adding them to the work list.
 */
class DiscoveryTest extends TestCase
{
    /**
     * @var CopyKit
     */
    private CopyKit $kit;

    protected function setUp(): void
    {
        $this->kit = new CopyKit();
    }

    protected function tearDown(): void
    {
        $this->kit->sandbox->remove();
    }

    private function discovery(?CopyKit $kit = null): Discovery
    {
        $kit ??= $this->kit;
        return new Discovery(
            $kit->sandbox->mediaFilesystem(),
            $kit->locator,
            $kit->settings,
            new WorkList($kit->table, $kit->settings, new MemoryCache(), $kit->clock)
        );
    }

    /**
     * @return list<string> the paths in the table, sorted
     */
    private function listed(?CopyKit $kit = null): array
    {
        $paths = array_values(array_unique(array_column(($kit ?? $this->kit)->table->rows, 'path')));
        sort($paths);
        return $paths;
    }

    public function testPicturesUnderTheConfiguredFoldersAreAddedAndNothingElse(): void
    {
        foreach ([
            'catalog/product/a/b/ab.jpg', 'catalog/product/cache/0f3c/a/b/ab.jpg', 'catalog/category/c.PNG',
            'wysiwyg/banner.jpeg', 'wysiwyg/deep/er/x.png',
            'wysiwyg/notes.txt', 'wysiwyg/anim.gif', 'wysiwyg/vector.svg', 'wysiwyg/modern.webp',
            'catalog/product/tmp/upload.jpg', 'catalog/tmp/category/x.jpg', 'tmp/catalog/product/x.jpg',
            'rustprism/wysiwyg/banner.jpeg.webp', 'rustprism/wysiwyg/odd.jpg',
            'captcha/base/x.png', 'import/x.jpg', 'customer/a/x.jpg', 'customer_address/x.jpg',
            'downloadable/files/x.jpg', 'logo/stores/1/logo.png', 'favicon/x.png',
        ] as $path) {
            $this->kit->sandbox->media($path);
        }

        $found = $this->discovery()->add();

        $this->assertSame([
            'catalog/category/c.PNG',
            'catalog/product/a/b/ab.jpg',
            'catalog/product/cache/0f3c/a/b/ab.jpg',
            'wysiwyg/banner.jpeg',
            'wysiwyg/deep/er/x.png',
        ], $this->listed());
        $this->assertSame(['found' => 5, 'added' => 5, 'full' => false], $found);
        $this->assertSame(['found' => 5, 'added' => 0, 'full' => false], $this->discovery()->add(), 'a second look adds nothing');
    }

    public function testEveryConfiguredFormatGetsARowAndAFormatCanBeNamed(): void
    {
        $kit = new CopyKit([Settings::XML_PATH_FORMATS => 'avif,webp']);
        $kit->sandbox->media('wysiwyg/a.jpg');

        $this->assertSame(2, $this->discovery($kit)->add()['added']);
        $this->assertNotNull($kit->table->row('wysiwyg/a.jpg', 'avif'));
        $kit->sandbox->remove();

        $this->kit->sandbox->media('wysiwyg/a.jpg');
        $this->discovery()->add(null, ['avif']);
        $this->assertNotNull($this->kit->table->row('wysiwyg/a.jpg', 'avif'));
        $this->assertNull($this->kit->table->row('wysiwyg/a.jpg', 'webp'));
    }

    public function testAFolderOrAFileCanBeNamedAlsoOutsideTheConfiguredFolders(): void
    {
        foreach (['logo/stores/1/logo.png', 'logo/stores/2/logo.png', 'wysiwyg/a.jpg', 'logo/tmp/x.png'] as $path) {
            $this->kit->sandbox->media($path);
        }

        $this->assertSame(['found' => 2, 'added' => 2, 'full' => false], $this->discovery()->add('/logo/'));
        $this->assertSame(['logo/stores/1/logo.png', 'logo/stores/2/logo.png'], $this->listed());

        $this->assertSame(1, $this->discovery()->add('wysiwyg/a.jpg')['added']);
        $this->assertContains('wysiwyg/a.jpg', $this->listed());
    }

    public function testANamedPathThatGetsNoCopiesAddsNothing(): void
    {
        foreach (['rustprism/wysiwyg/a.jpg', 'customer/x.jpg', 'wysiwyg/notes.txt'] as $path) {
            $this->kit->sandbox->media($path);
        }
        file_put_contents($this->kit->sandbox->root . '/outside.jpg', 'outside');
        $nothing = ['found' => 0, 'added' => 0, 'full' => false];

        foreach (['rustprism', 'rustprism/wysiwyg/a.jpg', 'customer', 'wysiwyg/notes.txt', 'wysiwyg/missing.jpg',
            '../outside.jpg', '..', '', 'wysiwyg/../..'] as $path) {
            $this->assertSame($nothing, $this->discovery()->add($path), $path);
        }
        $this->assertSame([], $this->kit->table->rows);
    }

    public function testAMissingConfiguredFolderIsPassedOver(): void
    {
        $this->kit->sandbox->media('wysiwyg/a.jpg');

        $this->assertSame(1, $this->discovery()->add()['found']);
    }

    public function testManyPicturesAreAddedInListsNotAllAtOnce(): void
    {
        for ($n = 0; $n < 1100; $n++) {
            $this->kit->sandbox->media('wysiwyg/' . intdiv($n, 100) . '/p' . $n . '.jpg', '');
        }

        $found = $this->discovery()->add();

        $this->assertSame(['found' => 1100, 'added' => 1100, 'full' => false], $found);
        $this->assertSame(3, $this->kit->table->queries['insert'], 'lists of five hundred');
    }

    public function testTheSearchEndsWhenTheWorkListIsFull(): void
    {
        $kit = new CopyKit([Settings::XML_PATH_ROW_CAP => '700']);
        for ($n = 0; $n < 1100; $n++) {
            $kit->sandbox->media('wysiwyg/p' . $n . '.jpg', '');
        }

        $found = $this->discovery($kit)->add();

        $this->assertSame(700, $found['added']);
        $this->assertTrue($found['full']);
        $this->assertCount(700, $kit->table->rows);
        $this->assertLessThanOrEqual(1000, $found['found'], 'the rest of the folders was not walked');
        $kit->sandbox->remove();
    }

    public function testFoldersThatAreLinksAreNotEntered(): void
    {
        $this->kit->sandbox->media('wysiwyg/a.jpg');
        symlink($this->kit->sandbox->root . '/media/wysiwyg', $this->kit->sandbox->root . '/media/wysiwyg/again');
        mkdir($this->kit->sandbox->root . '/elsewhere');
        file_put_contents($this->kit->sandbox->root . '/elsewhere/x.jpg', 'outside');
        symlink($this->kit->sandbox->root . '/elsewhere', $this->kit->sandbox->root . '/media/wysiwyg/out');

        $this->assertSame(1, $this->discovery()->add()['found']);
        $this->assertSame(['wysiwyg/a.jpg'], $this->listed());
    }

    public function testAMediaDirectoryThatIsItselfALinkIsWalked(): void
    {
        rename($this->kit->sandbox->root . '/media', $this->kit->sandbox->root . '/shared-media');
        symlink($this->kit->sandbox->root . '/shared-media', $this->kit->sandbox->root . '/media');
        $this->kit->sandbox->media('wysiwyg/deep/a.jpg');

        $this->assertSame(['wysiwyg/deep/a.jpg'], [$this->discovery()->add()['found'] === 1 ? $this->listed()[0] : null]);
    }
}
