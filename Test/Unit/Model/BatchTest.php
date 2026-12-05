<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Storeframe\Rustprism\Model\Batch;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\LastRun;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Model\SourceLimit;
use Storeframe\Rustprism\Model\VarFile;
use Storeframe\Rustprism\Test\Unit\Fixture\CoreFactory;
use Storeframe\Rustprism\Test\Unit\Fixture\InterceptedAdapter;
use Storeframe\Rustprism\Test\Unit\Fixture\Sandbox;
use Storeframe\Rustprism\Test\Unit\Fixture\SavePlugin;

/**
 * The batch: folders, the program run, the save hooks of the files it made, and the framework drawing
 * whatever the program did not, with a stand-in program.
 */
class BatchTest extends TestCase
{
    private const CALLS = [
        ['keepAspectRatio', [true]],
        ['keepFrame', [true]],
        ['keepTransparency', [true]],
        ['constrainOnly', [true]],
        ['backgroundColor', [[255, 255, 255]]],
        ['quality', [80]],
        ['resize', [240, 300]],
    ];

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
    private SavePlugin $plugin;

    /**
     * @var Batch
     */
    private Batch $batch;

    /**
     * @var string[] messages logged
     */
    private array $logged = [];

    /**
     * @var int
     */
    private int $umask;

    protected function setUp(): void
    {
        $this->umask = umask();
        $this->sandbox = new Sandbox();
        $this->core = new CoreFactory();
        $this->plugin = new SavePlugin();
        $this->batch = $this->batch($this->sandbox->binary());
    }

    protected function tearDown(): void
    {
        umask($this->umask);
        $this->sandbox->remove();
    }

    private function batch(
        Binary $binary,
        int $threads = 0,
        ?SourceLimit $sourceLimit = null,
        bool $request = false
    ): Batch {
        $readiness = $this->createStub(Readiness::class);
        $readiness->method('threads')->willReturn($threads);
        $logger = new class ($this->logged) extends AbstractLogger {
            /**
             * @param string[] $logged
             */
            public function __construct(private array &$logged)
            {
            }

            /**
             * @inheritdoc
             */
            public function log($level, $message, array $context = []): void
            {
                $this->logged[] = $level . ': ' . $message;
            }
        };
        return new Batch(
            $binary,
            $this->core,
            $readiness,
            new LastRun(new VarFile($this->sandbox->filesystem())),
            $logger,
            $sourceLimit ?? new SourceLimit('-1'),
            $request
        );
    }

    /**
     * Records one size of one original, as the recording image does, and returns its target.
     *
     * @param string $original file name of the original
     * @param string $folder cache folder
     * @param string|null $name target file name when it differs from the original's
     * @return string
     */
    private function record(string $original, string $folder, ?string $name = null): string
    {
        $source = $this->sandbox->root . '/media/catalog/product/' . $original;
        if (!is_file($source)) {
            $this->sandbox->original($original);
        }
        $adapter = new InterceptedAdapter($this->sandbox->filesystem(), new NullLogger(), $this->plugin);
        $adapter->open($source);
        foreach (array_slice(self::CALLS, 0, 6) as [$method, $arguments]) {
            $adapter->$method(...$arguments);
        }
        $target = $this->sandbox->target($folder, $name ?? $original);
        $this->batch->add($source, $target, 240, 300, $adapter, self::CALLS);
        return $target;
    }

    public function testItAcceptsJobsOnlyBetweenBeginAndEnd(): void
    {
        $this->assertFalse($this->batch->accepts());
        $this->batch->begin();
        $this->assertTrue($this->batch->accepts());
        $this->batch->begin();
        $this->batch->end();
        $this->assertTrue($this->batch->accepts(), 'an outer scope is still open');
        $this->batch->end();
        $this->assertFalse($this->batch->accepts());
    }

    public function testNothingRecordedMeansTheProgramIsNotRun(): void
    {
        $this->assertSame([], $this->batch->flush());
        $this->assertSame(0, $this->sandbox->binaryRuns());
        $this->assertNull((new LastRun(new VarFile($this->sandbox->filesystem())))->read());
    }

    public function testTheProgramGetsEveryOriginalOnceWithItsSizesAndRules(): void
    {
        $a1 = $this->record('a.jpg', 'small');
        $b1 = $this->record('b.jpg', 'small');
        $a2 = $this->record('a.jpg', 'large');

        $this->batch->flush();

        $size = static fn (string $target): array => [
            'target' => $target,
            'width' => 240,
            'height' => 300,
            'keep_aspect_ratio' => true,
            'keep_frame' => true,
            'keep_transparency' => true,
            'constrain_only' => true,
            'background' => [255, 255, 255],
            'quality' => 80,
        ];
        $media = $this->sandbox->root . '/media/catalog/product/';
        $this->assertSame(
            ['jobs' => [
                ['source' => $media . 'a.jpg', 'sizes' => [$size($a1), $size($a2)]],
                ['source' => $media . 'b.jpg', 'sizes' => [$size($b1)]],
            ]],
            $this->sandbox->lastInput()
        );
        $this->assertSame([], $this->sandbox->lastArgs());
        $this->assertSame(1, $this->sandbox->binaryRuns());
    }

    public function testASetThreadCountIsPassedOn(): void
    {
        $this->batch = $this->batch($this->sandbox->binary(), 3);
        $this->record('a.jpg', 'small');

        $this->batch->flush();

        $this->assertSame(['--threads', '3'], $this->sandbox->lastArgs());
    }

    public function testForARequestTheThreadsAreAsManyAsTheSizesAndAtMostFour(): void
    {
        $this->batch = $this->batch($this->sandbox->binary(), 0, null, true);
        $this->record('a.jpg', 'one');
        $this->record('a.jpg', 'two');
        $this->batch->flush();
        $this->assertSame(['--threads', '2'], $this->sandbox->lastArgs());

        foreach (['p', 'q', 'r', 's', 't', 'u'] as $folder) {
            $this->record('b.jpg', $folder);
        }
        $this->batch->flush();
        $this->assertSame(['--threads', '4'], $this->sandbox->lastArgs());
    }

    public function testForARequestASetThreadCountStillCounts(): void
    {
        $this->batch = $this->batch($this->sandbox->binary(), 3, null, true);
        $this->record('a.jpg', 'one');

        $this->batch->flush();

        $this->assertSame(['--threads', '3'], $this->sandbox->lastArgs());
    }

    public function testTheProgramGetsThePixelCapTheFrameworkWouldApply(): void
    {
        $limit = new SourceLimit('512M', 100 * 1024 * 1024);
        $this->batch = $this->batch($this->sandbox->binary(), 0, $limit);
        $this->record('a.jpg', 'small');

        $this->batch->flush();

        $this->assertSame(['--max-source-pixels', (string) $limit->pixels()], $this->sandbox->lastArgs());
    }

    public function testFoldersAreMadeBeforeTheProgramRunsAndFilesGetTheModeOfAFrameworkMadeFile(): void
    {
        foreach ([0022 => 0644, 0002 => 0664, 0 => 0666] as $umask => $mode) {
            umask($umask);
            $target = $this->record('a.jpg', 'folder-' . $umask);

            $this->assertSame([], $this->batch->flush());

            $this->assertStringEqualsFile($target, 'drawn by the program');
            $this->assertSame($mode, fileperms($target) & 0777, sprintf('umask %04o', $umask));
        }
        $this->assertSame([], $this->core->images, 'the framework drew nothing');
    }

    public function testTheSaveHooksOfOtherModulesRunOncePerFileTheProgramMade(): void
    {
        $small = $this->record('a.jpg', 'small');
        $large = $this->record('a.jpg', 'large');
        $other = $this->record('b.jpg', 'small');

        $this->assertSame([], $this->batch->flush());

        $targets = [$small, $large, $other];
        $this->assertSame($targets, $this->plugin->seen('before'));
        $this->assertSame($targets, $this->plugin->seen('around'));
        $this->assertSame($targets, $this->plugin->seen('after'));
        $this->assertSame($targets, $this->plugin->prepared, 'the protected destination helper gives the target');
        foreach ($this->plugin->events as [$step, $target, $content]) {
            $this->assertSame('drawn by the program', $content, "$step of $target saw the finished file");
        }
        $this->assertCount(9, $this->plugin->events);
    }

    public function testWhatTheProgramRefusesFailsOrLeavesMissingIsDrawnByTheFrameworkWithTheRecordedCalls(): void
    {
        $drawn = $this->record('a.jpg', 'one');
        $refused = $this->record('a.jpg', 'two', 'refuse-a.jpg');
        $failed = $this->record('a.jpg', 'three', 'fail-a.jpg');
        $missing = $this->record('a.jpg', 'four', 'vanish-a.jpg');

        $this->assertSame([], $this->batch->flush());

        $this->assertStringEqualsFile($drawn, 'drawn by the program');
        $this->assertSame(
            ['save ' . $refused, 'save ' . $failed, 'save ' . $missing],
            $this->core->log->lines,
            'in the order they were recorded'
        );
        foreach ([$refused, $failed, $missing] as $index => $target) {
            $this->assertStringEqualsFile($target, 'drawn by the framework');
            $real = $this->core->images[$index];
            $this->assertSame($this->sandbox->root . '/media/catalog/product/a.jpg', $real->fileName);
            $this->assertSame([...self::CALLS, ['save', [$target]]], $real->calls);
        }
        $this->assertSame([$drawn], $this->plugin->seen('after'), 'the module fires the hook only for its own file');
    }

    public function testAnErrorOfTheFrameworkEndsThatOriginalAndIsReturnedForIt(): void
    {
        $this->record('good.jpg', 'one');
        $firstOriginal = $this->batch->endOriginal();
        $bad1 = $this->record('bad.jpg', 'one', 'fail-1.jpg');
        $bad2 = $this->record('bad.jpg', 'two', 'fail-2.jpg');
        $badDrawn = $this->record('bad.jpg', 'three');
        $secondOriginal = $this->batch->endOriginal();
        $next = $this->record('next.jpg', 'one', 'refuse-next.jpg');
        $thirdOriginal = $this->batch->endOriginal();
        $error = new \InvalidArgumentException('Unsupported image format. File: bad.jpg');
        $this->core->openErrors[$this->sandbox->root . '/media/catalog/product/bad.jpg'] = $error;

        $failures = $this->batch->flush();

        $this->assertSame([0, 1, 2], [$firstOriginal, $secondOriginal, $thirdOriginal]);
        $this->assertSame([$secondOriginal => $error], $failures);
        $this->assertFileDoesNotExist($bad1);
        $this->assertFileDoesNotExist($bad2);
        $this->assertFileExists($badDrawn);
        $this->assertContains($badDrawn, $this->plugin->seen('after'), 'a file that was made still gets its hooks');
        $this->assertSame(['save ' . $next], $this->core->log->lines, 'the next original goes on');
        $this->assertStringEqualsFile($next, 'drawn by the framework');
    }

    public function testASaveErrorOfTheFrameworkIsReturnedForItsOriginal(): void
    {
        $this->record('a.jpg', 'one', 'refuse-a.jpg');
        $this->record('a.jpg', 'two', 'refuse-b.jpg');
        $error = new \DomainException('Unable to write file into directory. Access forbidden.');
        $this->core->saveErrors['/one/'] = $error;

        $this->assertSame([0 => $error], $this->batch->flush());
        $this->assertCount(1, $this->core->images, 'the framework stops at the first error of an original');
    }

    public function testAnErrorInAnotherModulesSaveHookIsReturnedForItsOriginal(): void
    {
        $target = $this->record('a.jpg', 'one');
        $this->plugin->afterError = new \RuntimeException('the optimizer failed');

        $failures = $this->batch->flush();

        $this->assertSame([0 => $this->plugin->afterError], $failures);
        $this->assertFileExists($target);
        $this->assertSame([], $this->core->images, 'a made file is not drawn a second time');
    }

    public function testAFolderThatCannotBeMadeLeavesThatSizeToTheFramework(): void
    {
        file_put_contents($this->sandbox->root . '/media/catalog/product/cache', 'a file where the folder goes');
        $target = $this->record('a.jpg', 'one');
        $error = new \DomainException('Unable to write file into directory');
        $this->core->saveErrors['/one/'] = $error;

        $this->assertSame([0 => $error], $this->batch->flush());
        $this->assertSame(0, $this->sandbox->binaryRuns(), 'nothing left to hand to the program');
        $this->assertSame([['save', [$target]]], array_slice($this->core->images[0]->calls, -1));
    }

    public function testAnAnswerThatCannotBeUsedLeavesEverythingToTheFramework(): void
    {
        foreach (['exit2', 'garbage', 'otherversion', 'short'] as $mode) {
            $this->sandbox->binaryMode($mode);
            $this->core->log->lines = [];
            $one = $this->record('a.jpg', $mode . '-one');
            $two = $this->record('b.jpg', $mode . '-two');

            $this->assertSame([], $this->batch->flush(), $mode);

            $this->assertSame(['save ' . $one, 'save ' . $two], $this->core->log->lines, $mode);
            $this->assertStringEqualsFile($one, 'drawn by the framework', $mode);
        }
        $this->assertSame([], $this->plugin->events, 'no hook of the module ran; the framework ran its own');
        $this->assertCount(4, $this->logged);
        $this->assertStringContainsString('rustprism', $this->logged[0]);
    }

    public function testAnErrorOfTheModulesOwnMachineryLeavesEverythingToTheFramework(): void
    {
        $binary = $this->createStub(Binary::class);
        $binary->method('draw')->willThrowException(new \Error('Call to undefined function proc_open()'));
        $this->batch = $this->batch($binary);
        $one = $this->record('a.jpg', 'one');
        $two = $this->record('b.jpg', 'two');

        $this->assertSame([], $this->batch->flush());

        $this->assertSame(['save ' . $one, 'save ' . $two], $this->core->log->lines);
        $this->assertStringEqualsFile($one, 'drawn by the framework');
        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('proc_open', $this->logged[0]);
    }

    public function testAnAnswerOfTheWrongShapeLeavesEverythingToTheFramework(): void
    {
        foreach (['scalars', 'noresults', 'list'] as $mode) {
            $this->sandbox->binaryMode($mode);
            $this->core->log->lines = [];
            $one = $this->record('a.jpg', $mode . '-one');

            $this->assertSame([], $this->batch->flush(), $mode);

            $this->assertSame(['save ' . $one], $this->core->log->lines, $mode);
        }
    }

    public function testCountsThatCannotBeKeptDoNotGetInTheWay(): void
    {
        $lastRun = $this->createStub(LastRun::class);
        $lastRun->method('add')->willThrowException(new \TypeError('the counts could not be kept'));
        $readiness = $this->createStub(Readiness::class);
        $this->batch = new Batch(
            $this->sandbox->binary(),
            $this->core,
            $readiness,
            $lastRun,
            new NullLogger(),
            new SourceLimit('-1')
        );
        $target = $this->record('a.jpg', 'one');

        $this->assertSame([], $this->batch->flush());
        $this->assertStringEqualsFile($target, 'drawn by the program');
    }

    public function testAnErrorOfTheFrameworksOwnDrawingSurfacesAsTheFrameworkRaisesIt(): void
    {
        $this->record('a.jpg', 'one', 'refuse-a.jpg');
        $error = new \TypeError('imagecopyresampled(): Argument #1 ($dst_image) must be of type GdImage');
        $this->core->openErrors[$this->sandbox->root . '/media/catalog/product/a.jpg'] = $error;

        try {
            $this->batch->flush();
            $this->fail('the error of the framework\'s own drawing was swallowed');
        } catch (\TypeError $thrown) {
            $this->assertSame($error, $thrown);
        }
    }

    public function testAProgramThatHangsIsStoppedAndTheFrameworkDrawsWithNothingLeftBehind(): void
    {
        $this->batch = $this->batch($this->sandbox->binary(drawTimeout: 1.0));
        $this->sandbox->binaryMode('hang');
        $one = $this->record('a.jpg', 'one');
        $two = $this->record('b.jpg', 'one');

        $this->assertSame([], $this->batch->flush());

        $this->assertStringEqualsFile($one, 'drawn by the framework');
        $this->assertStringEqualsFile($two, 'drawn by the framework');
        $left = array_values(array_diff(scandir(dirname($one)), ['.', '..']));
        sort($left);
        $this->assertSame(['a.jpg', 'b.jpg'], $left);
        $this->assertStringContainsString('stopped after', $this->logged[0]);
    }

    public function testABinaryThatIsGoneAtRunTimeLeavesEverythingToTheFramework(): void
    {
        $this->batch = $this->batch($this->sandbox->binaryWithoutFile());
        unlink($this->sandbox->root . '/module/bin/rustprism-x86_64');
        $target = $this->record('a.jpg', 'one');

        $this->assertSame([], $this->batch->flush());
        $this->assertStringEqualsFile($target, 'drawn by the framework');
    }

    public function testDiscardDropsWhatWasRecorded(): void
    {
        $target = $this->record('a.jpg', 'one');

        $this->batch->discard();

        $this->assertSame([], $this->batch->flush());
        $this->assertSame(0, $this->sandbox->binaryRuns());
        $this->assertFileDoesNotExist($target);
        $this->assertSame([], $this->core->images);
        $this->assertSame([], $this->plugin->events);
    }

    public function testAFlushLeavesNothingForTheNextOne(): void
    {
        $this->record('a.jpg', 'one');
        $this->batch->flush();

        $this->assertSame([], $this->batch->flush());
        $this->assertSame(1, $this->sandbox->binaryRuns());
        $this->assertCount(3, $this->plugin->events);
    }

    public function testTheSameTargetIsRecordedOnce(): void
    {
        $this->record('a.jpg', 'one');
        $this->record('a.jpg', 'one');

        $this->batch->flush();

        $this->assertCount(1, $this->sandbox->lastInput()['jobs'][0]['sizes']);
        $this->assertSame(1, count($this->plugin->seen('after')));
    }

    public function testEndOriginalNumbersOnlyOriginalsThatRecordedSomething(): void
    {
        $this->assertNull($this->batch->endOriginal());
        $this->record('a.jpg', 'one');
        $this->assertSame(0, $this->batch->endOriginal());
        $this->assertNull($this->batch->endOriginal());
        $this->record('b.jpg', 'one');
        $this->record('b.jpg', 'two');
        $this->assertSame(1, $this->batch->endOriginal());
        $this->batch->flush();
        $this->assertNull($this->batch->endOriginal());
        $this->record('c.jpg', 'one');
        $this->assertSame(2, $this->batch->endOriginal(), 'numbers are not used twice');
    }

    public function testTheCountsOfTheRunAreKept(): void
    {
        $this->record('a.jpg', 'one');
        $this->record('a.jpg', 'two', 'refuse-a.jpg');
        $this->record('a.jpg', 'three', 'fail-a.jpg');
        $this->record('a.jpg', 'four', 'vanish-a.jpg');
        $this->batch->endOriginal();
        $this->record('b.jpg', 'one', 'fail-b.jpg');
        $this->core->openErrors[$this->sandbox->root . '/media/catalog/product/b.jpg'] = new \RuntimeException('no');

        $this->batch->flush();

        $counts = (new LastRun(new VarFile($this->sandbox->filesystem())))->read();
        $this->assertSame(
            ['asked' => 5, 'drawn' => 1, 'refused' => 1, 'failed' => 2, 'missing' => 1, 'by_core' => 4, 'errors' => 1],
            array_intersect_key($counts, array_flip(
                ['asked', 'drawn', 'refused', 'failed', 'missing', 'by_core', 'errors']
            ))
        );
        $this->assertGreaterThan(0, $counts['seconds']);
    }
}
