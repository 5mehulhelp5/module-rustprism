<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Image;

use Magento\Framework\Image;
use Magento\Framework\Image\Adapter\AdapterInterface;
use Magento\Framework\Image\AdapterFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Storeframe\Rustprism\Model\Batch;
use Storeframe\Rustprism\Model\Image\Adapter;
use Storeframe\Rustprism\Model\Image\Factory;
use Storeframe\Rustprism\Model\Image\RecordingImage;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Test\Unit\Fixture\CoreFactory;
use Storeframe\Rustprism\Test\Unit\Fixture\CoreImage;
use Storeframe\Rustprism\Test\Unit\Fixture\FakeObjectManager;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;

/**
 * When the factory hands out the recording image, and when the framework's own.
 */
class FactoryTest extends TestCase
{
    /**
     * @var Sandbox
     */
    private Sandbox $sandbox;

    /**
     * @var FakeObjectManager
     */
    private FakeObjectManager $objectManager;

    /**
     * @var string[] the adapter names the framework's adapter factory was asked for
     */
    private array $coreAdapters = [];

    /**
     * @var int how often readiness was asked
     */
    private int $readyAsked = 0;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    private function factory(bool $ready = true, bool $accepts = true, ?\Throwable $readyError = null): Factory
    {
        $batch = $this->createStub(Batch::class);
        $batch->method('accepts')->willReturn($accepts);
        $readiness = $this->createStub(Readiness::class);
        $readiness->method('ready')->willReturnCallback(function () use ($ready, $readyError): bool {
            $this->readyAsked++;
            if ($readyError !== null) {
                throw $readyError;
            }
            return $ready;
        });
        $coreAdapterFactory = $this->createStub(AdapterFactory::class);
        $coreAdapterFactory->method('create')->willReturnCallback(function ($name = null) {
            $this->coreAdapters[] = $name;
            return $this->createStub(AdapterInterface::class);
        });
        $this->objectManager = new FakeObjectManager([
            Image::class => static fn (array $arguments) => new CoreImage($arguments['fileName']),
            Adapter::class => fn () => new Adapter($this->sandbox->filesystem(), new NullLogger()),
            RecordingImage::class => static fn (array $arguments) => new RecordingImage(
                $arguments['adapter'],
                $batch,
                new CoreFactory(),
                $arguments['fileName']
            ),
        ]);
        return new Factory($this->objectManager, $coreAdapterFactory, $readiness, $batch);
    }

    private function assertCore(Image $image, ?string $fileName): void
    {
        $this->assertInstanceOf(CoreImage::class, $image);
        $this->assertSame($fileName, $image->fileName);
        $this->assertSame(0, $this->objectManager->count(RecordingImage::class));
    }

    public function testAJpegAndAPngGetTheRecordingImageWithAnOpenedAdapter(): void
    {
        $factory = $this->factory();

        foreach (['jpeg' => 'image/jpeg', 'png' => 'image/png'] as $type => $mime) {
            $image = $factory->create($this->sandbox->original('a.' . $type, $type));

            $this->assertInstanceOf(RecordingImage::class, $image);
            $this->assertSame($mime, $image->getMimeType());
            $this->assertSame(640, $image->getOriginalWidth());
        }
        $this->assertSame([], $this->coreAdapters, 'no drawing adapter was built');
        $this->assertSame(0, $this->objectManager->count(Image::class));
    }

    public function testTheTypeIsTakenFromTheContent(): void
    {
        $factory = $this->factory();

        $this->assertInstanceOf(RecordingImage::class, $factory->create($this->sandbox->original('a.gif', 'png')));
        $gif = $this->sandbox->original('b.jpg', 'gif');
        $this->assertInstanceOf(CoreImage::class, $factory->create($gif));
        $text = $this->sandbox->original('c.png', 'text');
        $this->assertInstanceOf(CoreImage::class, $factory->create($text));
    }

    public function testNotReadyGivesTheFrameworksImageAndLooksAtNothing(): void
    {
        $factory = $this->factory(ready: false);
        $source = $this->sandbox->original('a.jpg');

        $this->assertCore($factory->create($source), $source);
        $this->assertSame(0, $this->objectManager->count(Adapter::class));
        $this->assertSame([null], $this->coreAdapters);
    }

    public function testAnErrorOfTheModulesOwnChecksGivesTheFrameworksImage(): void
    {
        $source = $this->sandbox->original('a.jpg');
        foreach ([new \Error('Call to undefined function proc_open()'), new \RuntimeException('no')] as $error) {
            $factory = $this->factory(readyError: $error);

            $this->assertCore($factory->create($source), $source);
        }
    }

    public function testAnErrorWhileBuildingTheRecordingImageGivesTheFrameworksImage(): void
    {
        $factory = $this->factory();
        $source = $this->sandbox->original('a.jpg');
        $this->objectManager->set(RecordingImage::class, static function (): object {
            throw new \TypeError('the recording image could not be built');
        });

        $image = $factory->create($source);

        $this->assertInstanceOf(CoreImage::class, $image);
        $this->assertSame($source, $image->fileName);
    }

    public function testOutsideABatchItGivesTheFrameworksImageWithoutAskingReadiness(): void
    {
        $factory = $this->factory(accepts: false);
        $source = $this->sandbox->original('a.jpg');

        $this->assertCore($factory->create($source), $source);
        $this->assertSame(0, $this->readyAsked);
    }

    public function testANamedAdapterGivesTheFrameworksImageWithThatAdapter(): void
    {
        $factory = $this->factory();
        $source = $this->sandbox->original('a.jpg');

        $this->assertCore($factory->create($source, 'IMAGEMAGICK'), $source);
        $this->assertSame(['IMAGEMAGICK'], $this->coreAdapters);
    }

    public function testNoFileNameGivesTheFrameworksImage(): void
    {
        $this->assertCore($this->factory()->create(), null);
    }

    public function testAFileThatIsMissingOrEmptyGivesTheFrameworksImage(): void
    {
        $factory = $this->factory();
        $missing = $this->sandbox->root . '/media/catalog/product/missing.jpg';
        $empty = $this->sandbox->root . '/media/catalog/product/empty.jpg';
        file_put_contents($empty, '');

        $this->assertCore($factory->create($missing), $missing);
        $this->assertCore($factory->create($empty), $empty);
    }
}
