<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use Magento\Framework\Component\ComponentRegistrar;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Test\Unit\Fixture\Kit;

/**
 * What a list of copies leaves on disk: copies with the time of their original, and markers.
 */
class ConverterTest extends TestCase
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
     * @param string ...$paths written as originals
     * @return list<array{path:string, format:string}>
     */
    private function jobs(string ...$paths): array
    {
        return array_map(
            fn (string $path): array => ['path' => $this->kit->picture($path), 'format' => 'webp'],
            $paths
        );
    }

    public function testACopyIsWrittenAndGetsTheTimeOfItsOriginal(): void
    {
        $counts = $this->kit->converter()->convert($this->jobs('wysiwyg/a.jpg', 'catalog/product/a/b/ab.png'));

        $this->assertSame('ok', $counts['status']);
        $this->assertSame(2, $counts['done']);
        $this->assertSame(22, $counts['bytes_in']);
        $this->assertSame(8, $counts['bytes_out']);
        $this->assertSame('copy', file_get_contents($this->kit->copy('wysiwyg/a.jpg')));
        $this->assertSame(Kit::MTIME, filemtime($this->kit->copy('wysiwyg/a.jpg')));
        $this->assertTrue($this->kit->locator->offered('catalog/product/a/b/ab.png', 'webp'));
    }

    public function testTheProgramGetsTheFixedQualitiesHalfTheCoresAndTheLowestPriority(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');

        $this->kit->converter(6)->convert([['path' => 'wysiwyg/a.jpg', 'format' => 'webp'],
            ['path' => 'wysiwyg/a.jpg', 'format' => 'avif']]);

        $root = $this->kit->sandbox->root . '/media/';
        $this->assertSame(['jobs' => [
            ['source' => $root . 'wysiwyg/a.jpg', 'target' => $root . 'optimized/wysiwyg/a.jpg.webp',
                'format' => 'webp', 'quality' => 80, 'min_saving_percent' => 10],
            ['source' => $root . 'wysiwyg/a.jpg', 'target' => $root . 'optimized/wysiwyg/a.jpg.avif',
                'format' => 'avif', 'quality' => 65, 'min_saving_percent' => 10],
        ]], $this->kit->sandbox->lastInput());
        $this->assertSame(
            ['convert', '--max-source-pixels', '25000000', '--threads', '3'],
            $this->kit->sandbox->lastArgs()
        );
        if (is_executable('/usr/bin/nice') || is_executable('/bin/nice')) {
            $this->assertSame(19, $this->kit->sandbox->lastNice());
        }
    }

    public function testWhatGetsNoCopyGetsAMarkerWithTheTimeOfItsOriginal(): void
    {
        $jobs = $this->jobs(
            'wysiwyg/notsmaller.png',
            'wysiwyg/refuse-orientation.jpg',
            'wysiwyg/fail.jpg',
            'wysiwyg/vanish.jpg',
            'wysiwyg/good.jpg'
        );
        $this->kit->writeCopy('wysiwyg/notsmaller.png', 'webp', 'the copy of an older original', Kit::MTIME - 9);

        $counts = $this->kit->converter()->convert($jobs);

        $this->assertSame('ok', $counts['status']);
        $this->assertSame([1, 2, 2], [$counts['done'], $counts['skipped'], $counts['failed']]);
        $this->assertSame(
            ['not_smaller' => 1, 'orientation' => 1, 'failed' => 1, 'copy_missing' => 1],
            $counts['reasons']
        );
        foreach (['notsmaller.png', 'refuse-orientation.jpg', 'fail.jpg', 'vanish.jpg'] as $name) {
            $this->assertSame('marker', $this->kit->state('wysiwyg/' . $name), $name);
            $this->assertSame(Kit::MTIME, filemtime($this->kit->copy('wysiwyg/' . $name)), $name);
            $this->assertFalse($this->kit->locator->offered('wysiwyg/' . $name, 'webp'), $name);
        }
        $this->assertSame('copy', $this->kit->state('wysiwyg/good.jpg'));
    }

    public function testAnOriginalThatIsGoneOrLeadsOutOfTheMediaDirectoryLeavesNothing(): void
    {
        file_put_contents($this->kit->sandbox->root . '/secret.jpg', 'outside');
        mkdir($this->kit->sandbox->root . '/media/wysiwyg');
        symlink($this->kit->sandbox->root . '/secret.jpg', $this->kit->sandbox->root . '/media/wysiwyg/link.jpg');

        $counts = $this->kit->converter()->convert([['path' => 'wysiwyg/gone.jpg', 'format' => 'webp'],
            ['path' => 'wysiwyg/link.jpg', 'format' => 'webp']]);

        $this->assertSame('ok', $counts['status']);
        $this->assertSame(2, $counts['missing']);
        $this->assertSame(0, $this->kit->sandbox->binaryRuns());
        $this->assertDirectoryDoesNotExist($this->kit->sandbox->root . '/media/rustprism');
    }

    public function testAProgramThatCannotBeUsedStopsTheWorkAndLeavesNothing(): void
    {
        $jobs = $this->jobs('wysiwyg/a.jpg');
        unlink($this->kit->binary->path());

        $counts = $this->kit->converter()->convert($jobs);

        $this->assertSame('stopped', $counts['status']);
        $this->assertStringStartsWith('binary missing: ', $counts['reason']);
        $this->assertSame('none', $this->kit->state('wysiwyg/a.jpg'));
    }

    public function testAJobListTheProgramRefusesStopsTheWork(): void
    {
        $this->kit->sandbox->binaryMode('exit2');

        $counts = $this->kit->converter()->convert($this->jobs('wysiwyg/a.jpg'));

        $this->assertSame('stopped', $counts['status']);
        $this->assertStringStartsWith('the program refused the job list: ', $counts['reason']);
        $this->assertSame('none', $this->kit->state('wysiwyg/a.jpg'));
    }

    /**
     * @return array<string, string> the stand-in's mode => what it does
     */
    private static function badEndings(): array
    {
        return ['crash' => 'killed by a signal', 'garbage' => 'an answer that is no JSON',
            'short' => 'one result too few', 'scalars' => 'results that are numbers',
            'noresults' => 'results that are no list', 'list' => 'an answer that is a plain list'];
    }

    public function testABadEndingOnSeveralPicturesDecidesNothing(): void
    {
        foreach (array_keys(self::badEndings()) as $mode) {
            $this->kit->sandbox->binaryMode($mode);

            $counts = $this->kit->converter()->convert($this->jobs('wysiwyg/a.jpg', 'wysiwyg/b.jpg'));

            $this->assertSame('retry', $counts['status'], $mode);
            $this->assertSame([0, 0, 0], [$counts['done'], $counts['skipped'], $counts['failed']], $mode);
            $this->assertNotSame('marker', $this->kit->state('wysiwyg/a.jpg'), $mode);
            $this->assertNotSame('marker', $this->kit->state('wysiwyg/b.jpg'), $mode);
        }
    }

    public function testAPictureTheProgramCannotGetThroughAloneGetsItsMarker(): void
    {
        $counts = $this->kit->converter()->convert($this->jobs('wysiwyg/poison.jpg'));

        $this->assertSame('ok', $counts['status']);
        $this->assertSame(1, $counts['failed']);
        $this->assertSame(['failed' => 1], $counts['reasons']);
        $this->assertSame('marker', $this->kit->state('wysiwyg/poison.jpg'));
    }

    public function testAPictureStoppedOnlyBecauseTheCallersTimeRanOutGetsNoMarker(): void
    {
        $this->kit->sandbox->binaryMode('hang');

        $counts = $this->kit->converter()->convert($this->jobs('wysiwyg/slow.jpg'), 0.5);

        $this->assertSame('retry', $counts['status'], 'nothing is decided: the caller hands it over again');
        $this->assertSame([0, 0, 0], [$counts['done'], $counts['skipped'], $counts['failed']]);
        $this->assertSame([], $counts['reasons']);
        $this->assertSame('none', $this->kit->state('wysiwyg/slow.jpg'));
    }

    public function testAPictureStoppedAtTheProgramsOwnLimitForOneCopyGetsAMarker(): void
    {
        $this->kit->sandbox->binaryMode('hang');
        $registrar = $this->createStub(ComponentRegistrar::class);
        $registrar->method('getPath')->willReturn($this->kit->sandbox->root . '/module');
        $this->kit->binary = new class ($registrar, 'x86_64') extends Binary {
            /**
             * @inheritdoc
             */
            public function convertLimit(int $copies): float
            {
                return 0.5;
            }
        };

        $own = $this->kit->converter()->convert($this->jobs('wysiwyg/slow.jpg'));
        $longer = $this->kit->converter()->convert($this->jobs('wysiwyg/slower.jpg'), 0.6);

        $this->assertSame(['ok', 1], [$own['status'], $own['failed']]);
        $this->assertSame('marker', $this->kit->state('wysiwyg/slow.jpg'));
        $this->assertSame(['ok', 1], [$longer['status'], $longer['failed']], 'it had more than the time of one copy');
        $this->assertSame('marker', $this->kit->state('wysiwyg/slower.jpg'));
    }

    public function testACopyThatCouldNotBeWrittenLeavesNoMarkerAndIsTriedAgain(): void
    {
        $jobs = $this->jobs('wysiwyg/nowrite.jpg', 'wysiwyg/good.jpg');
        $this->kit->writeCopy('wysiwyg/nowrite.jpg', 'webp', 'the copy of an older original', Kit::MTIME - 9);
        $converter = $this->kit->converter();

        $counts = $converter->convert($jobs);

        $this->assertSame('ok', $counts['status']);
        $this->assertSame([1, 0, 1], [$counts['done'], $counts['skipped'], $counts['failed']]);
        $this->assertSame(['write' => 1], $counts['reasons']);
        $this->assertSame('the copy of an older original', file_get_contents($this->kit->copy('wysiwyg/nowrite.jpg')));
        $this->assertNull(
            $this->kit->locator->copyState('wysiwyg/nowrite.jpg', 'webp', Kit::MTIME),
            'still work for the next run'
        );

        unlink($this->kit->copy('wysiwyg/nowrite.jpg'));
        $converter->convert([$jobs[0]]);
        $this->assertSame('none', $this->kit->state('wysiwyg/nowrite.jpg'), 'also when it is alone in its list');
        $this->assertSame(2, $this->kit->sandbox->binaryRuns());
    }

    public function testACopyFolderThatCannotBeMadeFailsThatPictureOnly(): void
    {
        $jobs = $this->jobs('blocked/a.jpg', 'wysiwyg/b.jpg');
        $this->kit->sandbox->media('optimized/blocked', 'a file where the folder should be');

        $counts = $this->kit->converter()->convert($jobs);

        $this->assertSame('ok', $counts['status']);
        $this->assertSame([1, 1], [$counts['done'], $counts['failed']]);
        $this->assertSame(['copy_folder' => 1], $counts['reasons']);
        $this->assertSame('copy', $this->kit->state('wysiwyg/b.jpg'));
    }
}
