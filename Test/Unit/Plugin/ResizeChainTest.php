<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Plugin;

use Magento\Framework\Image;
use Magento\Framework\Image\Adapter\AdapterInterface;
use Magento\Framework\Image\AdapterFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Storeframe\Rustprism\Model\Batch;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\Image\Adapter;
use Storeframe\Rustprism\Model\Image\Factory;
use Storeframe\Rustprism\Model\Image\RecordingImage;
use Storeframe\Rustprism\Model\LastRun;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Model\SourceLimit;
use Storeframe\Rustprism\Model\VarFile;
use Storeframe\Rustprism\Plugin\FlushBatch;
use Storeframe\Rustprism\Test\Unit\Fixture\CoreFactory;
use Storeframe\Rustprism\Test\Unit\Fixture\CoreLikeResize;
use Storeframe\Rustprism\Test\Unit\Fixture\FakeObjectManager;
use Storeframe\Rustprism\Test\Unit\Fixture\InterceptedAdapter;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;
use Storeframe\Rustprism\Test\Unit\Fixture\SavePlugin;

/**
 * The module's classes together, driven the way the resize service drives its image factory, with a
 * stand-in program, a stand-in framework image and a save plugin of another module.
 */
class ResizeChainTest extends TestCase
{
    /**
     * @var Sandbox
     */
    private Sandbox $sandbox;

    /**
     * @var CoreFactory
     */
    private CoreFactory $core;

    /**
     * @var SavePlugin
     */
    private SavePlugin $savePlugin;

    /**
     * @var FlushBatch
     */
    private FlushBatch $plugin;

    /**
     * @var CoreLikeResize
     */
    private CoreLikeResize $service;

    /**
     * @var string|null what the binary check answers
     */
    private ?string $binaryProblem = null;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
        $this->core = new CoreFactory();
        $this->savePlugin = new SavePlugin();
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    /**
     * @param array<string, array<string, mixed>> $viewImages
     * @param Binary|null $binary
     * @return void
     */
    private function wire(array $viewImages, ?Binary $binary = null): void
    {
        $binary ??= $this->sandbox->binary();
        $filesystem = $this->sandbox->filesystem();
        $readiness = $this->createStub(Readiness::class);
        $readiness->method('ready')->willReturnCallback(fn (): bool => $binary->problem() === null);
        $batch = new Batch(
            $binary,
            $this->core,
            $readiness,
            new LastRun(new VarFile($filesystem)),
            new NullLogger(),
            new SourceLimit('-1')
        );
        $core = $this->core;
        $objectManager = new FakeObjectManager([
            Image::class => static fn (array $arguments) => $core->create($arguments['fileName']),
            Adapter::class => fn () => new InterceptedAdapter($filesystem, new NullLogger(), $this->savePlugin),
            RecordingImage::class => static fn (array $arguments) => new RecordingImage(
                $arguments['adapter'],
                $batch,
                $core,
                $arguments['fileName']
            ),
        ]);
        $coreAdapterFactory = $this->createStub(AdapterFactory::class);
        $coreAdapterFactory->method('create')->willReturn($this->createStub(AdapterInterface::class));
        $factory = new Factory($objectManager, $coreAdapterFactory, $readiness, $batch);
        $this->service = new CoreLikeResize($factory, $this->sandbox, $viewImages);
        $this->plugin = new FlushBatch($batch);
    }

    /**
     * The command's loop over the wrapped generator.
     *
     * @param string[] $originals
     * @return array{0:int, 1:array<string, string>} the count and the error text by file name
     */
    private function command(array $originals): array
    {
        $generator = $this->plugin->aroundResizeFromThemes(
            $this->service,
            fn (?array $themes, bool $skip) => $this->service->resizeFromThemes($themes, $skip),
            $originals,
            false
        );
        $count = $generator->current();
        $errors = [];
        while ($generator->valid()) {
            $errors[$generator->key()['filename']] = $generator->key()['error'];
            $generator->next();
        }
        return [$count, $errors];
    }

    /**
     * The first request of a missing picture, or one queue message.
     *
     * @param string $original
     * @return void
     */
    private function firstRequest(string $original): void
    {
        $this->plugin->aroundResizeFromImageName(
            $this->service,
            fn (string $name, bool $skip) => $this->service->resizeFromImageName($name, $skip),
            $original,
            true
        );
    }

    public function testTheCommandMakesEveryPictureAndReportsACorruptOriginalInItsOwnKey(): void
    {
        $this->wire(['small' => CoreLikeResize::params(240, 300), 'large' => CoreLikeResize::params(700, 700)]);
        $this->sandbox->original('a.jpg');
        $corrupt = $this->sandbox->original('fail-corrupt.jpg');
        $this->sandbox->original('c.png', 'png');
        $this->sandbox->original('d.gif', 'gif');
        $message = 'Unsupported image format. File: ' . $corrupt;
        $this->core->openErrors[$corrupt] = new \InvalidArgumentException($message);

        [$count, $errors] = $this->command(['a.jpg', 'fail-corrupt.jpg', 'c.png', 'd.gif']);

        $this->assertSame(4, $count);
        $this->assertSame(
            [
                'a.jpg' => '',
                'fail-corrupt.jpg' => $message,
                'c.png' => '',
                'd.gif' => '',
            ],
            $errors
        );
        $byProgram = [];
        foreach (['a.jpg', 'c.png'] as $name) {
            foreach (['small', 'large'] as $folder) {
                $byProgram[] = $this->sandbox->target($folder, $name);
                $this->assertStringEqualsFile($this->sandbox->target($folder, $name), 'drawn by the program');
            }
        }
        $this->assertSame($byProgram, $this->savePlugin->seen('after'), 'one save hook per file the program made');
        $this->assertSame($byProgram, $this->savePlugin->prepared);
        $this->assertFileDoesNotExist($this->sandbox->target('small', 'fail-corrupt.jpg'));
        $this->assertStringEqualsFile($this->sandbox->target('small', 'd.gif'), 'drawn by the framework');
        $this->assertStringEqualsFile($this->sandbox->target('large', 'd.gif'), 'drawn by the framework');
        $this->assertSame(1, $this->sandbox->binaryRuns());

        [, $again] = $this->command(['a.jpg', 'c.png', 'd.gif']);
        $this->assertSame(['a.jpg' => '', 'c.png' => '', 'd.gif' => ''], $again);
        $this->assertSame(1, $this->sandbox->binaryRuns(), 'a second run finds every file and asks for nothing');
    }

    public function testAWatermarkedSizeIsDrawnByTheFrameworkAndTheOthersByTheProgram(): void
    {
        $this->wire([
            'plain' => CoreLikeResize::params(240, 300),
            'marked' => CoreLikeResize::params(240, 300, [
                'watermark_file' => 'w.png',
                'watermark_height' => 10,
                'watermark_width' => 10,
                'watermark_position' => 'center',
                'watermark_image_opacity' => 30,
            ]),
            'original-size' => CoreLikeResize::params(null, null),
        ]);
        $this->sandbox->original('a.jpg');

        $this->firstRequest('a.jpg');

        $this->assertStringEqualsFile($this->sandbox->target('plain', 'a.jpg'), 'drawn by the program');
        $this->assertStringEqualsFile($this->sandbox->target('marked', 'a.jpg'), 'drawn by the framework');
        $this->assertStringEqualsFile($this->sandbox->target('original-size', 'a.jpg'), 'drawn by the framework');
        $this->assertContains('watermark', $this->core->images[0]->methods());
        $this->assertCount(1, $this->sandbox->lastInput()['jobs'][0]['sizes']);
    }

    public function testAFirstRequestThrowsTheFrameworksErrorAndLeavesNothingForTheNextOne(): void
    {
        $this->wire(['small' => CoreLikeResize::params(240, 300), 'large' => CoreLikeResize::params(700, 700)]);
        $corrupt = $this->sandbox->original('fail-corrupt.jpg');
        $this->sandbox->original('b.jpg');
        $error = new \InvalidArgumentException('Unsupported image format.');
        $this->core->openErrors[$corrupt] = $error;

        try {
            $this->firstRequest('fail-corrupt.jpg');
            $this->fail('the error was swallowed');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($error, $e);
        }
        $this->firstRequest('b.jpg');

        $this->assertSame(
            [$this->sandbox->root . '/media/catalog/product/b.jpg'],
            array_column($this->sandbox->lastInput()['jobs'], 'source'),
            'the second message carries only its own original'
        );
        $this->assertStringEqualsFile($this->sandbox->target('small', 'b.jpg'), 'drawn by the program');
        $this->assertStringEqualsFile($this->sandbox->target('large', 'b.jpg'), 'drawn by the program');
    }

    public function testWhenTheServiceThrowsMidOriginalNothingOfItReachesTheNextMessage(): void
    {
        $this->wire(['small' => CoreLikeResize::params(240, 300), 'broken' => ['image_width' => 1]]);
        $this->sandbox->original('a.jpg');
        $this->sandbox->original('b.jpg');

        try {
            $this->firstRequest('a.jpg');
            $this->fail('the service did not throw');
        } catch (\Exception $e) {
            $this->assertStringContainsString('keep_aspect_ratio', $e->getMessage());
        }
        $this->assertSame(0, $this->sandbox->binaryRuns());
        $this->assertFileDoesNotExist($this->sandbox->target('small', 'a.jpg'));

        $this->wire(['small' => CoreLikeResize::params(240, 300)]);
        $this->firstRequest('b.jpg');
        $this->assertFileDoesNotExist($this->sandbox->target('small', 'a.jpg'));
        $this->assertFileExists($this->sandbox->target('small', 'b.jpg'));
    }

    public function testWithoutABinaryTheFrameworkDrawsEverythingAsBefore(): void
    {
        $this->wire(['small' => CoreLikeResize::params(240, 300)], $this->sandbox->binaryWithoutFile());
        $this->sandbox->original('a.jpg');
        $this->sandbox->original('b.png', 'png');

        [$count, $errors] = $this->command(['a.jpg', 'b.png']);
        $this->firstRequest('a.jpg');

        $this->assertSame(2, $count);
        $this->assertSame(['a.jpg' => '', 'b.png' => ''], $errors);
        $this->assertStringEqualsFile($this->sandbox->target('small', 'a.jpg'), 'drawn by the framework');
        $this->assertStringEqualsFile($this->sandbox->target('small', 'b.png'), 'drawn by the framework');
        $this->assertSame([], $this->savePlugin->events, 'the module took no part');
    }
}
