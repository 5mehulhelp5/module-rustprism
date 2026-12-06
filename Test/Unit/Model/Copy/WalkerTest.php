<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Test\Unit\Fixture\Kit;

/**
 * The walk over the media directory: which pictures, in which order, from where on, and what the
 * copy folder is cleared of.
 */
class WalkerTest extends TestCase
{
    /**
     * @var Kit
     */
    private Kit $kit;

    protected function setUp(): void
    {
        $this->kit = new Kit();
    }

    protected function tearDown(): void
    {
        $this->kit->sandbox->remove();
    }

    /**
     * @param string|null $start
     * @param string|null $after
     * @return list<string>
     */
    private function walk(?string $start = null, ?string $after = null): array
    {
        return array_keys(iterator_to_array($this->kit->walker->pictures($start, $after)));
    }

    /**
     * @return list<string> the pictures written, in the order of the walk
     */
    private function tree(): array
    {
        $pictures = ['a.jpg', 'catalog/category/c.png', 'catalog/product/a/b/ab.jpg',
            'catalog/product/cache/0f/a/b/ab.jpg', 'catalog/product/z.JPEG', 'catalog.png', 'logo/x.png',
            'wysiwyg/10.jpg', 'wysiwyg/9.jpg', 'wysiwyg/a b.jpg'];
        foreach ($pictures as $picture) {
            $this->kit->picture($picture);
        }
        return $pictures;
    }

    public function testEveryPictureOfTheMediaDirectoryIsFoundInTheOrderOfTheNames(): void
    {
        $pictures = $this->tree();
        $others = ['wysiwyg/x.gif', 'wysiwyg/x.svg', 'wysiwyg/x.webp', 'wysiwyg/readme.txt', 'wysiwyg/noextension'];
        foreach ($others as $other) {
            $this->kit->sandbox->media($other);
        }
        mkdir($this->kit->sandbox->root . '/media/wysiwyg/folder.jpg');

        $found = iterator_to_array($this->kit->walker->pictures());

        $this->assertSame($pictures, array_keys($found));
        $this->assertSame(['size' => 11, 'mtime' => Kit::MTIME], $found['a.jpg']);
    }

    public function testTheCopyFolderAndTheFoldersThatGetNoCopiesAreNotEntered(): void
    {
        $this->kit->picture('wysiwyg/x.jpg');
        foreach (['rustprism/wysiwyg/x.jpg', 'tmp/catalog/product/x.jpg', 'catalog/tmp/category/x.jpg',
            'captcha/base/x.png', 'import/x.jpg', 'importexport/x.jpg', 'customer/a/x.jpg',
            'customer_address/a/x.jpg', 'custom_options/quote/x.jpg', 'downloadable/x.jpg'] as $excluded) {
            $this->kit->picture($excluded);
        }

        $this->assertSame(['wysiwyg/x.jpg'], $this->walk());
    }

    public function testNamesThatAreNotPlainAreLeftOutAndWhatIsFoundIsWhatAPageMayName(): void
    {
        $this->tree();
        $media = $this->kit->sandbox->root . '/media/';
        foreach (["wysiwyg/line\nbreak.jpg", "wysiwyg/back\\slash.jpg", "wysiwyg/latin-\xe9.jpg", '-dash/x.jpg',
            "wysiwyg/tab\there/x.jpg", 'wysiwyg/' . str_repeat('d', 250) . '/' . str_repeat('e', 250) . '/'
            . str_repeat('f', 250) . '/' . str_repeat('g', 250) . '/' . str_repeat('h', 250) . '/x.jpg'] as $odd) {
            is_dir(dirname($media . $odd)) || mkdir(dirname($media . $odd), 0777, true);
            file_put_contents($media . $odd, 'an original');
        }
        $this->kit->picture('wysiwyg/-dash-inside.jpg');
        $this->kit->picture("wysiwyg/caf\u{e9} \u{4e2d}.jpg");

        $found = $this->walk();

        $this->assertCount(12, $found);
        $this->assertContains('wysiwyg/-dash-inside.jpg', $found);
        $this->assertContains("wysiwyg/caf\u{e9} \u{4e2d}.jpg", $found);
        foreach ($found as $path) {
            $this->assertTrue($this->kit->locator->eligible($path), $path);
        }
    }

    public function testAFolderWithItsOwnRulesForTheWebServerIsNotEntered(): void
    {
        $this->kit->picture('wysiwyg/x.jpg');
        $this->kit->picture('private/a.jpg');
        $this->kit->picture('private/deeper/b.jpg');
        $this->kit->picture('wysiwyg/vault/c.jpg');
        $this->kit->sandbox->media('private/.htaccess', 'Require all denied');
        $this->kit->sandbox->media('wysiwyg/vault/.htaccess', '');
        $this->kit->sandbox->media('.htaccess', 'the media directory has one of its own');
        $this->kit->picture('top.jpg');

        $this->assertSame(['top.jpg', 'wysiwyg/x.jpg'], $this->walk());
        $this->assertSame([], $this->walk('private'));
        $this->assertSame([], $this->walk('private/deeper'));
        $this->assertSame([], $this->walk('private/deeper/b.jpg'));
        $this->assertSame([], $this->walk('wysiwyg/vault/c.jpg'));
        $this->assertSame(['wysiwyg/x.jpg'], $this->walk('wysiwyg'));
    }

    public function testAWalkGoesOnBehindThePictureAnEarlierOneStoppedAt(): void
    {
        $pictures = $this->tree();

        foreach ($pictures as $n => $picture) {
            $this->assertSame(array_slice($pictures, $n + 1), $this->walk(null, $picture), 'behind ' . $picture);
        }
        $this->assertSame($pictures, $this->walk(null, ''));
    }

    public function testAWalkGoesOnBehindAPictureThatIsGoneMeanwhile(): void
    {
        $pictures = $this->tree();

        $this->assertSame(array_slice($pictures, 3), $this->walk(null, 'catalog/product/a/gone.jpg'));
        $this->assertSame(array_slice($pictures, 6), $this->walk(null, 'folder-that-is-gone/x.jpg'));
        $this->assertSame([], $this->walk(null, 'zzz/last.jpg'));
    }

    public function testOneFolderOrOneFileCanBeWalked(): void
    {
        $this->tree();

        $this->assertSame(['catalog/category/c.png', 'catalog/product/a/b/ab.jpg',
            'catalog/product/cache/0f/a/b/ab.jpg', 'catalog/product/z.JPEG'], $this->walk('catalog'));
        $this->assertSame(['wysiwyg/10.jpg', 'wysiwyg/9.jpg', 'wysiwyg/a b.jpg'], $this->walk('/wysiwyg/'));
        $this->assertSame(['logo/x.png'], $this->walk('logo/x.png'));
        $this->assertSame([], $this->walk('missing'));
        $this->assertSame([], $this->walk('wysiwyg/readme.txt'));
        $this->assertSame([], $this->walk('../media/wysiwyg'));
        $this->assertSame([], $this->walk('rustprism'));
        $this->assertSame([], $this->walk('customer'));
    }

    public function testLinkedFoldersAndBrokenLinksAreNotFollowed(): void
    {
        $this->kit->picture('wysiwyg/x.jpg');
        $root = $this->kit->sandbox->root;
        mkdir($root . '/elsewhere');
        file_put_contents($root . '/elsewhere/y.jpg', 'outside');
        symlink($root . '/elsewhere', $root . '/media/wysiwyg/outside');
        symlink($root . '/media', $root . '/media/wysiwyg/loop');
        symlink($root . '/nowhere.jpg', $root . '/media/wysiwyg/broken.jpg');

        $this->assertSame(['wysiwyg/x.jpg'], $this->walk());
        $this->assertSame([], $this->walk('wysiwyg/outside'));
    }

    public function testTheCopyFolderIsClearedOfWhatBelongsToNoOriginal(): void
    {
        $this->kit->picture('wysiwyg/kept.jpg');
        $now = (int) $this->kit->clock->time;
        $kept = [
            $this->kit->writeCopy('wysiwyg/kept.jpg'),
            $this->kit->writeCopy('wysiwyg/kept.jpg', 'avif', ''),
            $this->kit->sandbox->media('rustprism/wysiwyg/notes.txt', 'of somebody else'),
            $this->kit->sandbox->media('rustprism/wysiwyg/.kept.jpg.webp.77-0.tmp', 'being written', $now - 60),
        ];
        $gone = [
            $this->kit->writeCopy('wysiwyg/gone.jpg'),
            $this->kit->writeCopy('wysiwyg/gone.jpg', 'avif', ''),
            $this->kit->writeCopy('catalog/product/a/b/gone.png'),
            $this->kit->sandbox->media('rustprism/wysiwyg/.old.jpg.webp.77-3.tmp', 'left behind', $now - 7200),
        ];
        mkdir($this->kit->sandbox->root . '/media/rustprism/empty/deeper', 0777, true);

        $this->assertSame(4, $this->kit->walker->clean());

        foreach ($kept as $file) {
            $this->assertFileExists($file);
        }
        foreach ($gone as $file) {
            $this->assertFileDoesNotExist($file);
        }
        $this->assertDirectoryDoesNotExist(
            $this->kit->sandbox->root . '/media/rustprism/catalog',
            'emptied folders go'
        );
        $this->assertDirectoryDoesNotExist($this->kit->sandbox->root . '/media/rustprism/empty');
        $this->assertFileExists($this->kit->sandbox->root . '/media/wysiwyg/kept.jpg', 'no original is touched');
        $this->assertSame(0, $this->kit->walker->clean(), 'a second pass finds nothing');
    }

    public function testCopiesAreKeptWhileTheFolderOfTheirOriginalsCannotBeRead(): void
    {
        $this->kit->picture('locked/a.jpg');
        $copy = $this->kit->writeCopy('locked/a.jpg');
        $orphan = $this->kit->writeCopy('locked/gone.jpg');
        chmod($this->kit->sandbox->root . '/media/locked', 0000);
        try {
            $removed = $this->kit->walker->clean();
        } finally {
            chmod($this->kit->sandbox->root . '/media/locked', 0777);
        }

        $this->assertSame(0, $removed);
        $this->assertFileExists($copy);
        $this->assertFileExists($orphan, 'nothing is known about its original, so it stays');
        $this->assertSame(1, $this->kit->walker->clean(), 'once the folder can be read again');
        $this->assertFileExists($copy);
    }

    public function testTheCopiesOfAFolderOfOriginalsThatIsGoneAllGo(): void
    {
        $this->kit->picture('wysiwyg/kept.jpg');
        $this->kit->writeCopy('wysiwyg/kept.jpg');
        for ($n = 0; $n < 30; $n++) {
            $this->kit->writeCopy('gone/deep/' . $n . '.jpg');
            $this->kit->writeCopy('gone/deep/' . $n . '.jpg', 'avif', '');
        }

        $this->assertSame(60, $this->kit->walker->clean());

        $this->assertDirectoryDoesNotExist($this->kit->sandbox->root . '/media/rustprism/gone');
        $this->assertFileExists($this->kit->copy('wysiwyg/kept.jpg'));
    }

    public function testWithoutACopyFolderThereIsNothingToClear(): void
    {
        $this->assertSame(0, $this->kit->walker->clean());
        $this->assertDirectoryDoesNotExist($this->kit->sandbox->root . '/media/rustprism');
    }

    public function testPicturesCopiesAndMarkersAreCounted(): void
    {
        $this->kit->picture('wysiwyg/copied.jpg', Kit::MTIME, str_repeat('o', 100));
        $this->kit->writeCopy('wysiwyg/copied.jpg', 'webp', str_repeat('c', 40));
        $this->kit->writeCopy('wysiwyg/copied.jpg', 'avif', str_repeat('c', 30));
        $this->kit->picture('wysiwyg/marked.png', Kit::MTIME, str_repeat('o', 10));
        $this->kit->writeCopy('wysiwyg/marked.png', 'webp', '');
        $this->kit->picture('wysiwyg/replaced.jpg', Kit::MTIME + 5, str_repeat('o', 50));
        $this->kit->writeCopy('wysiwyg/replaced.jpg');
        $this->kit->picture('wysiwyg/new.jpg', Kit::MTIME, str_repeat('o', 7));
        $this->kit->writeCopy('wysiwyg/orphan.jpg');

        $count = $this->kit->walker->count(['avif', 'webp']);

        $this->assertSame(4, $count['pictures']);
        $this->assertSame(167, $count['bytes']);
        $this->assertSame(
            ['copies' => 1, 'bytes_in' => 100, 'bytes_out' => 40, 'markers' => 1, 'waiting' => 2],
            $count['formats']['webp']
        );
        $this->assertSame(
            ['copies' => 1, 'bytes_in' => 100, 'bytes_out' => 30, 'markers' => 0, 'waiting' => 3],
            $count['formats']['avif']
        );
    }
}
