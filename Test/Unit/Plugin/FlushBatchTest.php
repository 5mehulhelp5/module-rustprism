<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Plugin;

use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\Phrase;
use Magento\MediaStorage\Service\ImageResize;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Image\Gate;
use Storeframe\Rustprism\Plugin\FlushBatch;
use Storeframe\Rustprism\Test\Unit\Fixture\SpyBatch;

/**
 * The plugin around the resize service: when the batch is flushed or dropped, and what the caller of
 * the generator sees.
 */
class FlushBatchTest extends TestCase
{
    /**
     * @var SpyBatch
     */
    private SpyBatch $batch;

    /**
     * @var FlushBatch
     */
    private FlushBatch $plugin;

    /**
     * @var ImageResize
     */
    private ImageResize $subject;

    /**
     * @var string[] what the service's generator did, in order with the batch's log
     */
    private array $inner = [];

    protected function setUp(): void
    {
        $this->batch = new SpyBatch();
        $this->plugin = $this->plugin(true);
        $this->subject = $this->createStub(ImageResize::class);
    }

    private function plugin(bool $enabled): FlushBatch
    {
        $gate = $this->createStub(Gate::class);
        $gate->method('enabled')->willReturn($enabled);
        return new FlushBatch($this->batch, $gate);
    }

    /**
     * The service's generator over the given originals: one yield each, the count as value.
     *
     * @param array<string, string> $originals error text by file name
     * @param \Exception|null $throwAfter thrown after the last original
     * @return callable
     */
    private function service(array $originals, ?\Exception $throwAfter = null): callable
    {
        return function (?array $themes = null, bool $skipHiddenImages = false) use ($originals, $throwAfter) {
            $this->batch->log[] = 'service started';
            foreach ($originals as $name => $error) {
                $this->batch->log[] = 'service ' . $name;
                yield ['filename' => $name, 'error' => $error] => count($originals);
            }
            if ($throwAfter !== null) {
                throw $throwAfter;
            }
        };
    }

    /**
     * Walks a generator the way the resize command does.
     *
     * @param \Generator $generator
     * @return array{0:mixed, 1:array<int, array{filename:string, error:string}>}
     */
    private function walk(\Generator $generator): array
    {
        $count = $generator->current();
        $keys = [];
        while ($generator->valid()) {
            $keys[] = $generator->key();
            $this->batch->log[] = 'caller got ' . $generator->key()['filename'];
            $generator->next();
        }
        return [$count, $keys];
    }

    /**
     * @param int $count
     * @return array<string, string>
     */
    private function originals(int $count): array
    {
        $originals = [];
        for ($i = 1; $i <= $count; $i++) {
            $originals["/$i.jpg"] = '';
        }
        return $originals;
    }

    public function testNothingRunsBeforeTheGeneratorIsUsedAndTheFirstValueIsTheCount(): void
    {
        $generator = $this->plugin->aroundResizeFromThemes($this->subject, $this->service($this->originals(3)));
        $this->assertSame([], $this->batch->log);

        $this->assertSame(3, $generator->current());
        $this->assertSame(['filename' => '/1.jpg', 'error' => ''], $generator->key());
    }

    public function testTheArgumentsReachTheService(): void
    {
        $seen = null;
        $service = static function (?array $themes = null, bool $skipHiddenImages = false) use (&$seen) {
            $seen = [$themes, $skipHiddenImages];
            yield ['filename' => '/1.jpg', 'error' => ''] => 1;
        };

        $this->walk($this->plugin->aroundResizeFromThemes($this->subject, $service, ['theme'], true));

        $this->assertSame([['theme'], true], $seen);
    }

    public function testOriginalsThatRecordedNothingPassStraightThrough(): void
    {
        [$count, $keys] = $this->walk(
            $this->plugin->aroundResizeFromThemes($this->subject, $this->service(['/1.jpg' => '', '/2.jpg' => 'bad']))
        );

        $this->assertSame(2, $count);
        $this->assertSame([['filename' => '/1.jpg', 'error' => ''], ['filename' => '/2.jpg', 'error' => 'bad']], $keys);
        $this->assertSame(
            ['begin', 'service started', 'service /1.jpg', 'caller got /1.jpg', 'service /2.jpg', 'caller got /2.jpg',
                'discard', 'end'],
            $this->batch->log
        );
    }

    public function testRecordedOriginalsAreHeldUntilTheirBatchIsFlushed(): void
    {
        $per = FlushBatch::ORIGINALS_PER_FLUSH;
        $this->batch->tokens = range(0, $per + 1);

        [$count, $keys] = $this->walk(
            $this->plugin->aroundResizeFromThemes($this->subject, $this->service($this->originals($per + 2)))
        );

        $this->assertSame($per + 2, $count);
        $this->assertSame(array_keys($this->originals($per + 2)), array_column($keys, 'filename'));
        $log = $this->batch->log;
        $firstFlush = array_search('flush', $log, true);
        $this->assertSame('service /' . $per . '.jpg', $log[$firstFlush - 1], 'flushed after the set number');
        $this->assertNotContains('caller got /1.jpg', array_slice($log, 0, $firstFlush));
        $this->assertSame('caller got /1.jpg', $log[$firstFlush + 1]);
        $this->assertSame('caller got /' . $per . '.jpg', $log[$firstFlush + $per]);
        $this->assertSame(
            ['service /' . ($per + 1) . '.jpg', 'service /' . ($per + 2) . '.jpg', 'flush',
                'caller got /' . ($per + 1) . '.jpg', 'caller got /' . ($per + 2) . '.jpg', 'discard', 'end'],
            array_slice($log, $firstFlush + $per + 1),
            'the rest is flushed at the end'
        );
    }

    public function testAnOriginalBehindARecordedOneKeepsItsPlace(): void
    {
        $this->batch->tokens = [0, null, null];

        [, $keys] = $this->walk(
            $this->plugin->aroundResizeFromThemes($this->subject, $this->service($this->originals(3)))
        );

        $this->assertSame(['/1.jpg', '/2.jpg', '/3.jpg'], array_column($keys, 'filename'));
        $this->assertSame(
            ['begin', 'service started', 'service /1.jpg', 'service /2.jpg', 'service /3.jpg', 'flush',
                'caller got /1.jpg', 'caller got /2.jpg', 'caller got /3.jpg', 'discard', 'end'],
            $this->batch->log
        );
    }

    public function testAFailedOriginalIsReportedInItsOwnKeyAndTheRunGoesOn(): void
    {
        $this->batch->tokens = [0, 1, 2];
        $this->batch->failures = [[1 => new \InvalidArgumentException('Unsupported image format. File: 2.jpg')]];

        [$count, $keys] = $this->walk(
            $this->plugin->aroundResizeFromThemes($this->subject, $this->service($this->originals(3)))
        );

        $this->assertSame(3, $count);
        $this->assertSame(
            [
                ['filename' => '/1.jpg', 'error' => ''],
                ['filename' => '/2.jpg', 'error' => 'Unsupported image format. File: 2.jpg'],
                ['filename' => '/3.jpg', 'error' => ''],
            ],
            $keys
        );
    }

    public function testAnErrorTheServiceReportedItselfIsKept(): void
    {
        $this->batch->tokens = [0];
        $this->batch->failures = [[0 => new \RuntimeException('later')]];

        [, $keys] = $this->walk(
            $this->plugin->aroundResizeFromThemes($this->subject, $this->service(['/1.jpg' => 'first']))
        );

        $this->assertSame([['filename' => '/1.jpg', 'error' => 'first']], $keys);
    }

    public function testStoppingEarlyDropsWhatWasNotFlushed(): void
    {
        $this->batch->tokens = [null, 1, 2];
        $generator = $this->plugin->aroundResizeFromThemes($this->subject, $this->service($this->originals(5)));
        $generator->current();
        $generator->next();
        unset($generator);

        $this->assertSame(
            ['begin', 'service started', 'service /1.jpg', 'service /2.jpg', 'service /3.jpg', 'service /4.jpg',
                'service /5.jpg', 'flush'],
            array_slice($this->batch->log, 0, 8)
        );

        $this->batch->log = [];
        $this->batch->tokens = [0, 1];
        $generator = $this->plugin->aroundResizeFromThemes($this->subject, $this->service(['/1.jpg' => '']));
        $generator->current();
        unset($generator);
        gc_collect_cycles();
        $this->assertSame('discard', $this->batch->log[count($this->batch->log) - 2]);
        $this->assertSame('end', end($this->batch->log));
    }

    public function testStoppingInsideAFlushedBatchRunsNoFurtherFlush(): void
    {
        $per = FlushBatch::ORIGINALS_PER_FLUSH;
        $this->batch->tokens = range(0, 2 * $per);
        $generator = $this->plugin->aroundResizeFromThemes(
            $this->subject,
            $this->service($this->originals(2 * $per))
        );
        $generator->current();
        for ($i = 0; $i < $per; $i++) {
            $generator->next();
        }
        $this->assertSame('/' . ($per + 1) . '.jpg', $generator->key()['filename']);
        for ($i = 0; $i < 2; $i++) {
            $generator->next();
        }
        unset($generator);
        gc_collect_cycles();

        $this->assertSame(2, count(array_keys($this->batch->log, 'flush', true)));
        $this->assertSame(['discard', 'end'], array_slice($this->batch->log, -2));
    }

    public function testAnErrorThatLeavesTheServiceLeavesTheWrapperToo(): void
    {
        $this->batch->tokens = [0];
        $error = new \RuntimeException('the database went away');
        $generator = $this->plugin->aroundResizeFromThemes(
            $this->subject,
            $this->service(['/1.jpg' => ''], $error)
        );

        try {
            $this->walk($generator);
            $this->fail('the error was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame($error, $e);
        }
        $this->assertSame(['begin', 'service started', 'service /1.jpg', 'discard', 'end'], $this->batch->log);
    }

    public function testNoProductImagesIsTheServicesErrorAtFirstUse(): void
    {
        $service = static function () {
            throw new NotFoundException(new Phrase('Cannot resize images - product images not found'));
            yield; // phpcs:ignore Squiz.PHP.NonExecutableCode -- makes this closure a generator, as the service is
        };
        $generator = $this->plugin->aroundResizeFromThemes($this->subject, $service);

        $this->expectException(NotFoundException::class);
        $generator->current();
    }

    public function testOneOriginalIsFlushedWhenTheServiceIsDone(): void
    {
        $result = $this->plugin->aroundResizeFromImageName(
            $this->subject,
            function (string $name, bool $skipHiddenImages) {
                $this->batch->log[] = "service $name " . var_export($skipHiddenImages, true);
            },
            '/a/b/c.jpg',
            true
        );

        $this->assertNull($result);
        $this->assertSame(['begin', 'service /a/b/c.jpg true', 'flush', 'discard', 'end'], $this->batch->log);
    }

    public function testAnErrorOfTheFrameworkDrawingIsThrownAsTheServiceWouldThrowIt(): void
    {
        $error = new \InvalidArgumentException('Unsupported image format.');
        $this->batch->failures = [[0 => $error]];

        try {
            $this->plugin->aroundResizeFromImageName($this->subject, static fn () => null, '/a/b/c.jpg');
            $this->fail('the error was swallowed');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($error, $e);
        }
        $this->assertSame(['begin', 'flush', 'discard', 'end'], $this->batch->log);
    }

    public function testWhenTheServiceThrowsTheRecordedJobsAreDroppedNotDrawn(): void
    {
        $error = new NotFoundException(new Phrase('Cannot resize image - original image not found'));

        try {
            $this->plugin->aroundResizeFromImageName(
                $this->subject,
                static function () use ($error) {
                    throw $error;
                },
                '/a/b/c.jpg'
            );
            $this->fail('the error was swallowed');
        } catch (NotFoundException $e) {
            $this->assertSame($error, $e);
        }
        $this->assertSame(['begin', 'discard', 'end'], $this->batch->log);
    }

    public function testAnErrorWhileFlushingStillClosesTheBatch(): void
    {
        $batch = new class extends SpyBatch {
            /**
             * @inheritdoc
             */
            public function flush(): array
            {
                parent::flush();
                throw new \Error('unexpected');
            }
        };
        $gate = $this->createStub(Gate::class);
        $gate->method('enabled')->willReturn(true);
        $plugin = new FlushBatch($batch, $gate);

        try {
            $plugin->aroundResizeFromImageName($this->subject, static fn () => null, '/a/b/c.jpg');
            $this->fail('the error was swallowed');
        } catch (\Error $e) {
            $this->assertSame('unexpected', $e->getMessage());
        }
        $this->assertSame(['begin', 'flush', 'discard', 'end'], $batch->log);
    }

    public function testWhileSwitchedOffTheCommandGetsTheServicesOwnGeneratorAndNoBatchIsOpened(): void
    {
        $own = $this->service($this->originals(2))();
        $plugin = $this->plugin(false);

        $generator = $plugin->aroundResizeFromThemes($this->subject, static fn () => $own, ['Theme/a'], true);

        $this->assertSame($own, $generator);
        $this->walk($generator);
        $this->assertNotContains('begin', $this->batch->log);
        $this->assertNotContains('flush', $this->batch->log);
    }

    public function testWhileSwitchedOffOneOriginalGoesStraightToTheServiceWithItsAnswerAndItsError(): void
    {
        $plugin = $this->plugin(false);
        $seen = [];
        $proceed = static function (string $name, bool $skip) use (&$seen): string {
            $seen[] = [$name, $skip];
            return 'the answer of the service';
        };

        $this->assertSame(
            'the answer of the service',
            $plugin->aroundResizeFromImageName($this->subject, $proceed, '/a.jpg', true)
        );
        $this->assertSame([['/a.jpg', true]], $seen);
        $this->assertSame([], $this->batch->log);

        $error = new NotFoundException(new Phrase('original image not found'));
        try {
            $plugin->aroundResizeFromImageName($this->subject, static fn () => throw $error, '/b.jpg');
            $this->fail('the error of the service was swallowed');
        } catch (NotFoundException $thrown) {
            $this->assertSame($error, $thrown);
        }
        $this->assertSame([], $this->batch->log);
    }
}
