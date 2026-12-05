<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Image;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Storeframe\Rustprism\Model\Batch;
use Storeframe\Rustprism\Model\Image\Adapter;
use Storeframe\Rustprism\Model\Image\RecordingImage;
use Storeframe\Rustprism\Test\Unit\Fixture\CoreFactory;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;

/**
 * The image object the resize service gets: it records instead of drawing, and hands over to a real
 * image, with the recorded calls replayed, for anything the program does not draw.
 */
class RecordingImageTest extends TestCase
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
     * @var array<int, array> the arguments of every Batch::add()
     */
    private array $added = [];

    /**
     * @var Adapter
     */
    private Adapter $adapter;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
        $this->core = new CoreFactory();
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    private function image(string $type = 'jpeg'): RecordingImage
    {
        $batch = $this->createStub(Batch::class);
        $batch->method('add')->willReturnCallback(function (...$arguments): void {
            $this->added[] = $arguments;
        });
        $this->adapter = new Adapter($this->sandbox->filesystem(), new NullLogger());
        $source = $this->sandbox->original('a.jpg', $type);
        $this->adapter->open($source);
        return new RecordingImage($this->adapter, $batch, $this->core, $source);
    }

    /**
     * The calls the resize service makes before resize(), with its usual values.
     *
     * @param RecordingImage $image
     * @return array<int, array{0:string, 1:array}>
     */
    private function rules(RecordingImage $image): array
    {
        $image->keepAspectRatio(true);
        $image->keepFrame(true);
        $image->keepTransparency(true);
        $image->constrainOnly(true);
        $image->backgroundColor([255, 255, 255]);
        $image->quality(80);
        return [
            ['keepAspectRatio', [true]],
            ['keepFrame', [true]],
            ['keepTransparency', [true]],
            ['constrainOnly', [true]],
            ['backgroundColor', [[255, 255, 255]]],
            ['quality', [80]],
        ];
    }

    public function testItRecordsTheCallsOfAPlainResizeAndDrawsNothing(): void
    {
        $image = $this->image();
        $calls = $this->rules($image);
        $image->resize(240, 300);
        $target = $this->sandbox->target('abc', 'a.jpg');
        $image->save($target);

        $this->assertCount(1, $this->added);
        [$source, $savedTarget, $width, $height, $adapter, $recorded] = $this->added[0];
        $this->assertSame($this->sandbox->root . '/media/catalog/product/a.jpg', $source);
        $this->assertSame($target, $savedTarget);
        $this->assertSame(240, $width);
        $this->assertSame(300, $height);
        $this->assertSame($this->adapter, $adapter);
        $this->assertSame([...$calls, ['resize', [240, 300]]], $recorded);
        $this->assertSame([], $this->core->images, 'no real image was built, so nothing was decoded');
        $this->assertFileDoesNotExist($target);
        $this->assertDirectoryDoesNotExist(dirname($target));
    }

    public function testTheRulesReachTheAdapterThatLaterGetsTheSaveCall(): void
    {
        $image = $this->image('png');
        $image->keepAspectRatio(true);
        $image->keepFrame(false);
        $image->keepTransparency(true);
        $image->constrainOnly(false);
        $image->backgroundColor([1, 2, 3]);
        $image->quality(90);

        $this->assertSame(
            [
                'keep_aspect_ratio' => true,
                'keep_frame' => false,
                'keep_transparency' => true,
                'constrain_only' => false,
                'background' => [1, 2, 3],
                'quality' => 90,
            ],
            $this->adapter->rules()
        );
    }

    public function testSettersAnswerAsTheFrameworkImageDoes(): void
    {
        $image = $this->image();

        $this->assertTrue($image->keepAspectRatio(1));
        $this->assertFalse($image->keepFrame(false));
        $this->assertTrue($image->keepTransparency(true));
        $this->assertTrue($image->constrainOnly(true));
        $this->assertSame([255, 255, 255], $image->backgroundColor([255, 255, 255]));
        $this->assertSame(80, $image->quality('80'));
        $this->assertSame($image, $image->setWatermarkWidth(10));
        $this->assertSame($image, $image->setWatermarkHeight(10));
        $this->assertSame($image, $image->setWatermarkPosition('center'));
        $this->assertSame($image, $image->setWatermarkImageOpacity(30));
        $this->assertSame([], $this->core->images);
    }

    public function testQuestionsAboutTheFileAreAnsweredFromItsHeader(): void
    {
        $image = $this->image('png');

        $this->assertSame('image/png', $image->getMimeType());
        $this->assertSame(IMAGETYPE_PNG, $image->getImageType());
        $this->assertSame(640, $image->getOriginalWidth());
        $this->assertSame(480, $image->getOriginalHeight());
        $this->assertSame([], $this->core->images);
    }

    public function testAWatermarkHandsOverToARealImageWithTheRecordedCallsReplayed(): void
    {
        $image = $this->image();
        $calls = $this->rules($image);
        $image->resize(240, 300);
        $image->setWatermarkHeight(50);
        $image->setWatermarkWidth(60);
        $image->setWatermarkPosition('center');
        $image->setWatermarkImageOpacity(40);
        $image->watermark('/media/watermark/w.png');
        $target = $this->sandbox->target('abc', 'a.jpg');
        $image->save($target);

        $this->assertCount(1, $this->core->images);
        $real = $this->core->images[0];
        $this->assertSame($this->sandbox->root . '/media/catalog/product/a.jpg', $real->fileName);
        $this->assertSame(
            [
                ...$calls,
                ['resize', [240, 300]],
                ['setWatermarkHeight', [50]],
                ['setWatermarkWidth', [60]],
                ['setWatermarkPosition', ['center']],
                ['setWatermarkImageOpacity', [40]],
                ['watermark', ['/media/watermark/w.png']],
                ['save', [$target]],
            ],
            $real->calls
        );
        $this->assertSame([], $this->added, 'the program is not asked for a watermarked picture');
        $this->assertStringEqualsFile($target, 'drawn by the framework');
    }

    public function testASaveWithoutAResizeIsDrawnByTheRealImage(): void
    {
        $image = $this->image();
        $calls = $this->rules($image);
        $target = $this->sandbox->target('abc', 'a.jpg');
        $image->save($target);

        $this->assertSame([], $this->added);
        $this->assertSame([...$calls, ['save', [$target]]], $this->core->images[0]->calls);
    }

    public function testAResizeWithOneDimensionIsDrawnByTheRealImage(): void
    {
        $image = $this->image();
        $this->rules($image);
        $image->resize(240);
        $image->save($this->sandbox->target('abc', 'a.jpg'));

        $this->assertSame([], $this->added);
        $this->assertContains(['resize', [240]], $this->core->images[0]->calls);
    }

    public function testDimensionsThatAreNotWholeNumbersAreDrawnByTheRealImage(): void
    {
        foreach ([[240.5, 300], ['wide', 300], [0, 300], [240, -1]] as [$width, $height]) {
            $image = $this->image();
            $this->rules($image);
            $image->resize($width, $height);
            $image->save($this->sandbox->target('abc', 'a.jpg'));
        }

        $this->assertSame([], $this->added);
        $this->assertCount(4, $this->core->images);
    }

    public function testWholeNumbersGivenAsTextAreRecordedAsNumbers(): void
    {
        $image = $this->image();
        $this->rules($image);
        $image->resize('240', '300');
        $image->save($this->sandbox->target('abc', 'a.jpg'));

        $this->assertSame(240, $this->added[0][2]);
        $this->assertSame(300, $this->added[0][3]);
        $this->assertSame(['resize', ['240', '300']], end($this->added[0][5]), 'the replay gets what the caller gave');
    }

    public function testARuleSetAfterTheResizeIsDrawnByTheRealImage(): void
    {
        $image = $this->image();
        $this->rules($image);
        $image->resize(240, 300);
        $image->keepFrame(false);
        $image->save($this->sandbox->target('abc', 'a.jpg'));

        $this->assertSame([], $this->added);
        $this->assertSame(
            ['keepAspectRatio', 'keepFrame', 'keepTransparency', 'constrainOnly', 'backgroundColor', 'quality',
                'resize', 'keepFrame', 'save'],
            $this->core->images[0]->methods()
        );
    }

    public function testASecondResizeIsDrawnByTheRealImage(): void
    {
        $image = $this->image();
        $this->rules($image);
        $image->resize(240, 300);
        $image->resize(120, 150);
        $image->save($this->sandbox->target('abc', 'a.jpg'));

        $this->assertSame([], $this->added);
        $this->assertCount(1, $this->core->images);
    }

    public function testASaveWithoutAFullPathIsDrawnByTheRealImage(): void
    {
        $image = $this->image();
        $this->rules($image);
        $image->resize(240, 300);
        $image->save($this->sandbox->root . '/media', 'b.jpg');

        $this->assertSame([], $this->added);
        $this->assertSame(['save', [$this->sandbox->root . '/media', 'b.jpg']], end($this->core->images[0]->calls));
    }

    public function testAnyOtherDrawingCallHandsOverAtOnceAndStaysThere(): void
    {
        $image = $this->image();
        $image->keepFrame(true);
        $image->rotate(90);
        $image->quality(70);
        $image->resize(240, 300);
        $this->assertSame('image/from-the-framework', $image->getMimeType());
        $image->save($this->sandbox->target('abc', 'a.jpg'));

        $this->assertCount(1, $this->core->images);
        $this->assertSame(
            ['keepFrame', 'rotate', 'quality', 'resize', 'getMimeType', 'save'],
            $this->core->images[0]->methods()
        );
        $this->assertSame([], $this->added);
    }
}
