<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Test\Unit\Fixture\Kit;
use Storeframe\Rustprism\Test\Unit\Fixture\Pictures;

/**
 * A run with a real build of the program instead of the stand-in. Skipped when there is none.
 */
class RealConvertTest extends TestCase
{
    /**
     * @var Kit
     */
    private Kit $kit;

    protected function setUp(): void
    {
        $module = dirname(__DIR__, 4);
        $machine = strtolower(php_uname('m'));
        $arch = ['amd64' => 'x86_64', 'arm64' => 'aarch64'][$machine] ?? $machine;
        $places = array_filter([(string) getenv('RUSTPRISM_TEST_BINARY'), $module . '/bin/rustprism-' . $arch]);
        $found = null;
        foreach ($places as $place) {
            if (is_file($place) && is_readable($place)) {
                $found = $place;
                break;
            }
        }
        if ($found === null) {
            $this->markTestSkipped(
                'No rustprism binary to test against: set RUSTPRISM_TEST_BINARY to a build for this machine. '
                . 'Looked in: ' . implode(', ', $places)
            );
        }
        $this->kit = new Kit();
        $this->kit->binary = $this->kit->sandbox->realBinary($found);
        $problem = $this->kit->binary->problem();
        if ($problem !== null) {
            $this->kit->sandbox->remove();
            $this->markTestSkipped('The rustprism binary at ' . $found . ' cannot be used here: ' . $problem);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->kit) && is_dir($this->kit->sandbox->root)) {
            $this->kit->sandbox->remove();
        }
    }

    public function testRealPicturesGetCopiesInBothFormatsAndWhatIsNoPictureGetsAMarker(): void
    {
        $this->kit->picture('catalog/product/p/h/photo.jpg', Kit::MTIME, Pictures::jpeg());
        $this->kit->picture('wysiwyg/drawing.png', Kit::MTIME, Pictures::png());
        $this->kit->picture('wysiwyg/text.jpg', Kit::MTIME, 'not a picture at all');
        $this->kit->picture('wysiwyg/empty.png', Kit::MTIME, '');
        $run = $this->kit->run([Settings::XML_PATH_FORMATS => 'avif,webp']);

        $result = $run->execute();

        $this->assertSame('ok', $result['status'], json_encode($result));
        $this->assertSame([4, 8, 0], [$result['seen'], $result['done'] + $result['skipped'], $result['failed']]);
        $this->assertSame(4, $result['reasons']['unsupported_format']);
        $states = [];
        foreach (['catalog/product/p/h/photo.jpg', 'wysiwyg/drawing.png'] as $picture) {
            foreach (['avif' => 'ftypavif', 'webp' => 'WEBP'] as $format => $signature) {
                $states[$picture . ' ' . $format] = $this->kit->state($picture, $format);
                if ($states[$picture . ' ' . $format] === 'copy') {
                    $copy = (string) file_get_contents($this->kit->copy($picture, $format));
                    $this->assertStringContainsString($signature, substr($copy, 0, 12), $picture);
                    $this->assertLessThanOrEqual(
                        filesize($this->kit->sandbox->root . '/media/' . $picture) * 0.9,
                        strlen($copy)
                    );
                    $this->assertSame(Kit::MTIME, filemtime($this->kit->copy($picture, $format)));
                    $this->assertTrue($this->kit->locator->offered($picture, $format));
                }
            }
        }
        $this->assertSame($result['done'], count(array_keys($states, 'copy', true)), json_encode($states));
        $this->assertSame($result['skipped'] - 4, count(array_keys($states, 'marker', true)), 'not smaller: a marker');
        $this->assertSame('copy', $states['catalog/product/p/h/photo.jpg webp']);
        $this->assertSame('marker', $this->kit->state('wysiwyg/text.jpg', 'webp'));
        $this->assertSame('marker', $this->kit->state('wysiwyg/empty.png', 'avif'));
        $this->assertSame([], glob($this->kit->sandbox->root . '/media/rustprism/*/.*.tmp'));

        $again = $run->execute();
        $this->assertSame([4, 0, 0], [$again['seen'], $again['done'], $again['skipped']]);
    }

    public function testAReplacedOriginalGetsANewCopy(): void
    {
        $this->kit->picture('wysiwyg/a.png', Kit::MTIME, Pictures::jpeg());
        $run = $this->kit->run();
        $run->execute();
        $this->assertSame(Kit::MTIME, filemtime($this->kit->copy('wysiwyg/a.png')));

        $this->kit->picture('wysiwyg/a.png', Kit::MTIME + 60, Pictures::jpeg());
        $this->kit->locator->_resetState();
        $this->assertFalse($this->kit->locator->offered('wysiwyg/a.png', 'webp'));
        $result = $run->execute();

        $this->assertSame(1, $result['done']);
        $this->assertSame(Kit::MTIME + 60, filemtime($this->kit->copy('wysiwyg/a.png')));
        $this->kit->locator->_resetState();
        $this->assertTrue($this->kit->locator->offered('wysiwyg/a.png', 'webp'));
    }
}
