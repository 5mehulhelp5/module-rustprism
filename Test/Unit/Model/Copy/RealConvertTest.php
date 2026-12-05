<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Test\Unit\Fixture\CopyKit;
use Storeframe\Rustprism\Test\Unit\Fixture\Pictures;

/**
 * The converter joined to a real build of the program: the job list it writes is one the program's
 * convert mode accepts, real pictures become real copies, and the answer is one the converter reads.
 *
 * Needs a rustprism binary for this machine that has the convert mode. It is looked for in
 * RUSTPRISM_TEST_BINARY, then where the module ships it (bin/rustprism-<architecture>), then where the
 * golden comparison leaves its build (Test/golden/.work/bin/rustprism). Without one the tests are skipped.
 */
class RealConvertTest extends TestCase
{
    /**
     * @var CopyKit
     */
    private CopyKit $kit;

    protected function setUp(): void
    {
        $module = dirname(__DIR__, 4);
        $machine = strtolower(php_uname('m'));
        $arch = ['amd64' => 'x86_64', 'arm64' => 'aarch64'][$machine] ?? $machine;
        $places = array_filter([
            (string) getenv('RUSTPRISM_TEST_BINARY'),
            $module . '/bin/rustprism-' . $arch,
            $module . '/Test/golden/.work/bin/rustprism',
        ]);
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
        $this->kit = new CopyKit([Settings::XML_PATH_FORMATS => 'avif,webp']);
        $this->kit->binary = $this->kit->sandbox->realBinary($found);
        $problem = $this->kit->binary->problem();
        $probe = $problem === null ? $this->kit->binary->convert([]) : null;
        if ($problem !== null || $probe['exit'] !== 0) {
            $this->kit->sandbox->remove();
            $this->markTestSkipped('The rustprism binary at ' . $found . ' cannot be used here: '
                . ($problem ?? 'it has no convert mode (' . trim($probe['stderr']) . ')'));
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->kit) && is_dir($this->kit->sandbox->root)) {
            $this->kit->sandbox->remove();
        }
    }

    public function testARealJpegBecomesAWebpCopyThroughTheConverter(): void
    {
        $row = $this->kit->picture('catalog/product/p/h/photo.jpg', 'webp', [], Pictures::jpeg());

        $counts = $this->kit->converter()->convert([$row]);

        $copy = $this->kit->copy('catalog/product/p/h/photo.jpg');
        $this->assertFileExists($copy);
        $bytes = (string) file_get_contents($copy);
        $this->assertSame(['RIFF', 'WEBP'], [substr($bytes, 0, 4), substr($bytes, 8, 4)]);
        $after = $this->kit->table->row('catalog/product/p/h/photo.jpg');
        $this->assertSame('done', $after['state']);
        $this->assertSame([strlen(Pictures::jpeg()), strlen($bytes)], [$after['bytes_in'], $after['bytes_out']]);
        $this->assertLessThanOrEqual(0.9 * $after['bytes_in'], $after['bytes_out'], 'at least ten percent smaller');
        $this->assertSame(['ok', 1, 0, 0], [$counts['status'], $counts['done'], $counts['skipped'], $counts['failed']]);
        $this->assertSame([], glob(dirname($copy) . '/.*.tmp'), 'no temporary file is left');
        if (function_exists('imagecreatefromwebp')) {
            $size = getimagesize($copy);
            $this->assertSame([48, 32, IMAGETYPE_WEBP], [$size[0], $size[1], $size[2]]);
        }
    }

    public function testJpegAndPngBecomeAvifAndWebpInOneRunAndWhatIsNoPictureDoesNot(): void
    {
        $rows = [
            $this->kit->picture('wysiwyg/photo.jpg', 'avif', [], Pictures::jpeg()),
            $this->kit->picture('wysiwyg/photo.jpg', 'webp', [], Pictures::jpeg()),
            $this->kit->picture('wysiwyg/drawing.png', 'webp', [], Pictures::png()),
            $this->kit->picture('wysiwyg/text.jpg', 'webp', [], 'not a picture at all'),
            $this->kit->picture('wysiwyg/broken.jpg', 'webp', [], substr(Pictures::jpeg(), 0, 200)),
        ];

        $counts = $this->kit->converter()->convert($rows);

        $this->assertSame('ok', $counts['status']);
        $avif = (string) file_get_contents($this->kit->copy('wysiwyg/photo.jpg', 'avif'));
        $this->assertSame('ftypavif', substr($avif, 4, 8));
        $this->assertSame('done', $this->kit->table->row('wysiwyg/photo.jpg', 'avif')['state']);
        $this->assertSame('done', $this->kit->table->row('wysiwyg/photo.jpg', 'webp')['state']);
        $png = $this->kit->table->row('wysiwyg/drawing.png');
        $this->assertContains($png['state'], ['done', 'skipped'], 'a small PNG may not shrink by a tenth');
        $this->assertSame($png['state'] === 'done', is_file($this->kit->copy('wysiwyg/drawing.png')));
        foreach (['wysiwyg/text.jpg', 'wysiwyg/broken.jpg'] as $path) {
            $row = $this->kit->table->row($path);
            $this->assertContains($row['state'], ['skipped', 'new'], $path);
            $this->assertNotSame('', (string) $row['reason'], $path);
            $this->assertFileDoesNotExist($this->kit->copy($path));
        }
        $this->assertSame(5, $counts['done'] + $counts['skipped'] + $counts['failed']);
    }

    public function testASecondRunReplacesTheCopyOfAChangedOriginalInOneStep(): void
    {
        $row = $this->kit->picture('wysiwyg/photo.jpg', 'webp', [], Pictures::jpeg());
        $this->kit->converter()->convert([$row]);
        $copy = $this->kit->copy('wysiwyg/photo.jpg');
        $first = [fileinode($copy), hash_file('sha256', $copy)];

        $again = ['state' => 'new'] + $this->kit->table->row('wysiwyg/photo.jpg');
        $this->kit->converter()->convert([$again]);

        clearstatcache();
        $this->assertNotSame($first[0], fileinode($copy), 'a new file took the name');
        $this->assertSame($first[1], hash_file('sha256', $copy), 'the same job gives the same bytes');
        $this->assertSame('done', $this->kit->table->row('wysiwyg/photo.jpg')['state']);
    }
}
