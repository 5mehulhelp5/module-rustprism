<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Image;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Storeframe\Rustprism\Model\Image\Adapter;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;

/**
 * The adapter that draws nothing: what it knows about a file, its rules, and what save() does.
 */
class AdapterTest extends TestCase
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

    private function adapter(): Adapter
    {
        return new Adapter($this->sandbox->filesystem(), new NullLogger());
    }

    public function testOpenReadsTypeAndSizeFromTheHeaderOfAFileThatCannotBeDecoded(): void
    {
        $adapter = $this->adapter();
        $adapter->open($this->sandbox->original('a.jpg', 'jpeg'));

        $this->assertSame(IMAGETYPE_JPEG, $adapter->getImageType());
        $this->assertSame('image/jpeg', $adapter->getMimeType());
        $this->assertSame(640, $adapter->getOriginalWidth());
        $this->assertSame(480, $adapter->getOriginalHeight());
        $this->assertSame('a.jpg', $adapter->getFileSrcName());
        $this->assertSame($this->sandbox->root . '/media/catalog/product', $adapter->getFileSrcPath());
    }

    public function testOpenTellsTheTypeFromTheContentNotTheName(): void
    {
        $adapter = $this->adapter();
        $adapter->open($this->sandbox->original('named.jpg', 'png'));
        $this->assertSame(IMAGETYPE_PNG, $adapter->getImageType());

        $adapter->open($this->sandbox->original('other.jpg', 'gif'));
        $this->assertSame(IMAGETYPE_GIF, $adapter->getImageType());
        $this->assertSame('image/gif', $adapter->getMimeType());

        $adapter->open($this->sandbox->original('text.jpg', 'text'));
        $this->assertNull($adapter->getImageType());
    }

    public function testRulesAreKeptAsTheFrameworkAdapterKeepsThem(): void
    {
        $adapter = $this->adapter();
        $this->assertSame(
            [
                'keep_aspect_ratio' => false,
                'keep_frame' => false,
                'keep_transparency' => false,
                'constrain_only' => false,
                'background' => null,
                'quality' => null,
            ],
            $adapter->rules()
        );

        $adapter->keepAspectRatio(1);
        $adapter->keepFrame(true);
        $adapter->keepTransparency(false);
        $adapter->constrainOnly(true);
        $adapter->backgroundColor([255, 254, 253]);
        $adapter->quality('80');
        $this->assertSame(
            [
                'keep_aspect_ratio' => true,
                'keep_frame' => true,
                'keep_transparency' => false,
                'constrain_only' => true,
                'background' => [255, 254, 253],
                'quality' => 80,
            ],
            $adapter->rules()
        );

        $adapter->backgroundColor(['255', '255', '255']);
        $this->assertSame([255, 254, 253], $adapter->rules()['background'], 'a colour the adapter rejects');
    }

    public function testSaveMakesTheFolderAndWritesNothing(): void
    {
        $adapter = $this->adapter();
        $adapter->open($this->sandbox->original('a.jpg'));
        $target = $this->sandbox->target('abc', 'a.jpg');

        $adapter->save($target);

        $this->assertDirectoryExists(dirname($target));
        $this->assertFileDoesNotExist($target);
    }

    public function testMakeFolderCreatesTheTargetFolderAsSaveDoes(): void
    {
        $adapter = $this->adapter();
        $target = $this->sandbox->target('abc/d/e', 'a.jpg');

        $adapter->makeFolder($target);

        $this->assertDirectoryExists(dirname($target));
        $this->assertFileDoesNotExist($target);
    }

    public function testAFolderThatCannotBeMadeIsTheFrameworksError(): void
    {
        $adapter = $this->adapter();
        file_put_contents($this->sandbox->root . '/media/blocked', 'a file where a folder is needed');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Unable to write file into directory');
        $adapter->makeFolder($this->sandbox->root . '/media/blocked/abc/a.jpg');
    }

    public function testDrawingCallsAreRefused(): void
    {
        $adapter = $this->adapter();
        $adapter->checkDependencies();
        $adapter->resize(240, 300);
        foreach ([
            static fn () => $adapter->getImage(),
            static fn () => $adapter->rotate(90),
            static fn () => $adapter->crop(1, 1, 1, 1),
            static fn () => $adapter->watermark('/w.png'),
            static fn () => $adapter->createPngFromString('a'),
            static fn () => $adapter->refreshImageDimensions(),
            static fn () => $adapter->getColorAt(0, 0),
        ] as $call) {
            try {
                $call();
                $this->fail('a drawing call went through');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('draws nothing', $e->getMessage());
            }
        }
    }
}
