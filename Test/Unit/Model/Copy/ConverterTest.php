<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Test\Unit\Fixture\CopyKit;

/**
 * What a row becomes after the program was asked for its copy.
 */
class ConverterTest extends TestCase
{
    /**
     * @var CopyKit
     */
    private CopyKit $kit;

    protected function setUp(): void
    {
        $this->kit = new CopyKit();
    }

    protected function tearDown(): void
    {
        $this->kit->sandbox->remove();
    }

    public function testTheJobNamesTheOriginalTheCopyTheQualityAndTheSavingACopyMustBring(): void
    {
        $kit = new CopyKit([Settings::XML_PATH_QUALITY . 'avif' => '55', Settings::XML_PATH_THREADS => '3']);
        $rows = [$kit->picture('wysiwyg/a.jpg'), $kit->picture('wysiwyg/a.jpg', 'avif')];

        $kit->converter()->convert($rows, 42.0);

        $this->assertSame(['jobs' => [
            ['source' => $kit->sandbox->root . '/media/wysiwyg/a.jpg', 'target' => $kit->copy('wysiwyg/a.jpg'),
                'format' => 'webp', 'quality' => 80, 'min_saving_percent' => 10],
            ['source' => $kit->sandbox->root . '/media/wysiwyg/a.jpg', 'target' => $kit->copy('wysiwyg/a.jpg', 'avif'),
                'format' => 'avif', 'quality' => 55, 'min_saving_percent' => 10],
        ]], $kit->sandbox->lastInput());
        $this->assertSame(['convert', '--threads', '3'], $kit->sandbox->lastArgs());
        $kit->sandbox->remove();
    }

    public function testWithoutAThreadSettingHalfTheCoresAreUsedAtTheLowestPriority(): void
    {
        $this->kit->converter()->convert([$this->kit->picture('wysiwyg/a.jpg')]);

        $this->assertSame(['convert', '--threads', '2'], $this->kit->sandbox->lastArgs());
        if (is_executable('/usr/bin/nice') || is_executable('/bin/nice')) {
            $this->assertSame(19, $this->kit->sandbox->lastNice());
        }
    }

    public function testAWrittenCopyMakesTheRowDoneWithTheOriginalAsItWas(): void
    {
        $row = $this->kit->picture('catalog/product/a/b/ab.jpg', 'webp', ['tries' => 1, 'reason' => 'decode',
            'copy_stale_at' => 1_950_000]);

        $counts = $this->kit->converter()->convert([$row]);

        $this->assertFileExists($this->kit->copy('catalog/product/a/b/ab.jpg'));
        $this->assertEquals([
            'state' => 'done',
            'reason' => null,
            'tries' => 0,
            'source_size' => 11,
            'source_mtime' => 1_900_000,
            'bytes_in' => 11,
            'bytes_out' => 4,
            'checked_at' => 2_000_000,
            'copy_stale_at' => 0,
        ], array_intersect_key($this->kit->table->row('catalog/product/a/b/ab.jpg'), array_flip(['state', 'reason',
            'tries', 'source_size', 'source_mtime', 'bytes_in', 'bytes_out', 'checked_at', 'copy_stale_at'])));
        $this->assertSame(
            ['status' => 'ok', 'done' => 1, 'skipped' => 0, 'failed' => 0, 'missing' => 0, 'bytes_in' => 11, 'bytes_out' => 4],
            array_diff_key($counts, ['seconds' => 0])
        );
    }

    public function testACopyThatIsNotSmallerEnoughIsSkippedUntilTheOriginalChanges(): void
    {
        $row = $this->kit->picture('wysiwyg/notsmaller.jpg');

        $counts = $this->kit->converter()->convert([$row]);

        $after = $this->kit->table->row('wysiwyg/notsmaller.jpg');
        $this->assertSame(['skipped', 'not_smaller', 11, 11], [$after['state'], $after['reason'], $after['bytes_in'], $after['bytes_out']]);
        $this->assertSame([11, 1_900_000, 0], [$after['source_size'], $after['source_mtime'], $after['copy_stale_at']]);
        $this->assertFileDoesNotExist($this->kit->copy('wysiwyg/notsmaller.jpg'));
        $this->assertSame(1, $counts['skipped']);
    }

    public function testAnOlderCopyOfASkippedPictureStaysOnDiskMarkedAsNoLongerNamed(): void
    {
        $row = $this->kit->picture('wysiwyg/notsmaller.jpg', 'webp', ['copy_stale_at' => 1_950_000]);
        $this->kit->writeCopy('wysiwyg/notsmaller.jpg');
        $unmarked = $this->kit->picture('wysiwyg/notsmaller2.jpg');
        $this->kit->writeCopy('wysiwyg/notsmaller2.jpg');

        $this->kit->converter()->convert([$row, $unmarked]);

        $this->assertSame('an older copy', file_get_contents($this->kit->copy('wysiwyg/notsmaller.jpg')));
        $this->assertSame(1_950_000, $this->kit->table->row('wysiwyg/notsmaller.jpg')['copy_stale_at']);
        $this->assertSame(2_000_000, $this->kit->table->row('wysiwyg/notsmaller2.jpg')['copy_stale_at'], 'a file nobody knew of');
    }

    public function testARefusalThatOnlyAnotherOriginalCanChangeIsSkippedWithItsReason(): void
    {
        foreach (['colour_profile', 'animated', 'orientation', 'already_modern_format', 'palette', 'source_too_large'] as $reason) {
            $row = $this->kit->picture('wysiwyg/refuse-' . $reason . '.png');

            $this->kit->converter()->convert([$row]);

            $after = $this->kit->table->row('wysiwyg/refuse-' . $reason . '.png');
            $this->assertSame(['skipped', $reason, 0], [$after['state'], $after['reason'], $after['tries']], $reason);
        }
    }

    public function testARefusalOfTheJobItselfCountsAsAFailedTry(): void
    {
        foreach (['quality_out_of_range', 'unsupported_target_format', 'path_not_absolute', 'unknown_field:colour'] as $reason) {
            $row = $this->kit->picture('wysiwyg/refuse-' . $reason . '.png');

            $this->kit->converter()->convert([$row]);

            $after = $this->kit->table->row('wysiwyg/refuse-' . $reason . '.png');
            $this->assertSame(['new', $reason, 1], [$after['state'], $after['reason'], $after['tries']], $reason);
        }
    }

    public function testAFailureIsTriedThreeTimesAndThenLeftAlone(): void
    {
        $this->kit->picture('wysiwyg/fail.jpg');
        $converter = $this->kit->converter();

        foreach ([['new', 1], ['new', 2], ['failed', 3]] as [$state, $tries]) {
            $counts = $converter->convert([$this->kit->table->row('wysiwyg/fail.jpg')]);

            $after = $this->kit->table->row('wysiwyg/fail.jpg');
            $this->assertSame([$state, $tries, 'decode'], [$after['state'], $after['tries'], $after['reason']]);
            $this->assertSame(1, $counts['failed']);
        }
        $this->assertSame([11, 1_900_000], [$after['source_size'], $after['source_mtime']]);
    }

    public function testACopyTheProgramReportsButDidNotWriteIsAFailure(): void
    {
        $this->kit->converter()->convert([$this->kit->picture('wysiwyg/vanish.jpg')]);

        $after = $this->kit->table->row('wysiwyg/vanish.jpg');
        $this->assertSame(['new', 1, 'copy_missing'], [$after['state'], $after['tries'], $after['reason']]);
    }

    public function testEachRowOfAListGetsItsOwnResult(): void
    {
        $rows = [
            $this->kit->picture('wysiwyg/a.jpg'),
            $this->kit->picture('wysiwyg/notsmaller.jpg'),
            $this->kit->picture('wysiwyg/fail.jpg'),
            $this->kit->picture('wysiwyg/refuse-animated.png'),
            $this->kit->picture('wysiwyg/b.png'),
        ];

        $counts = $this->kit->converter()->convert($rows);

        $this->assertSame(
            ['done', 'skipped', 'new', 'skipped', 'done'],
            array_values(array_map(static fn (array $row): string => $row['state'], $this->kit->table->rows))
        );
        $this->assertSame([2, 2, 1, 22, 8], [$counts['done'], $counts['skipped'], $counts['failed'], $counts['bytes_in'], $counts['bytes_out']]);
        $this->assertSame(1, $this->kit->sandbox->binaryRuns(), 'one start of the program for the list');
    }

    public function testTheOriginalAsItIsNowIsWhatTheRowRecords(): void
    {
        $row = $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->sandbox->media('wysiwyg/a.jpg', 'a longer original', 1_990_000);

        $this->kit->converter()->convert([$row]);

        $after = $this->kit->table->row('wysiwyg/a.jpg');
        $this->assertSame([17, 1_990_000, 17], [$after['source_size'], $after['source_mtime'], $after['bytes_in']]);
    }

    public function testAnOriginalThatIsGoneLeavesTheListUnlessACopyOfItIsOnDisk(): void
    {
        $never = $this->kit->picture('wysiwyg/never.jpg');
        $had = $this->kit->picture('wysiwyg/had.jpg', 'webp', ['copy_stale_at' => 1_950_000]);
        $kept = $this->kit->picture('wysiwyg/kept.jpg');
        $this->kit->writeCopy('wysiwyg/had.jpg');
        unlink($this->kit->sandbox->root . '/media/wysiwyg/never.jpg');
        unlink($this->kit->sandbox->root . '/media/wysiwyg/had.jpg');

        $counts = $this->kit->converter()->convert([$never, $had, $kept]);

        $this->assertNull($this->kit->table->row('wysiwyg/never.jpg'));
        $gone = $this->kit->table->row('wysiwyg/had.jpg');
        $this->assertSame(['gone', 1_950_000, 2_000_000], [$gone['state'], $gone['copy_stale_at'], $gone['checked_at']]);
        $this->assertFileExists($this->kit->copy('wysiwyg/had.jpg'), 'the copy is not removed here');
        $this->assertSame('done', $this->kit->table->row('wysiwyg/kept.jpg')['state']);
        $this->assertSame([2, 1], [$counts['missing'], $counts['done']]);
        $this->assertCount(1, $this->kit->sandbox->lastInput()['jobs']);
    }

    public function testNothingToConvertStartsNoProgram(): void
    {
        $row = $this->kit->picture('wysiwyg/a.jpg');
        unlink($this->kit->sandbox->root . '/media/wysiwyg/a.jpg');

        $counts = $this->kit->converter()->convert([$row]);

        $this->assertSame('ok', $counts['status']);
        $this->assertSame(0, $this->kit->sandbox->binaryRuns());
        $this->assertSame('ok', $this->kit->converter()->convert([])['status']);
    }

    public function testAProgramThatCannotBeStartedChangesNoRow(): void
    {
        $row = $this->kit->picture('wysiwyg/a.jpg');
        unlink($this->kit->binary->path());

        $counts = $this->kit->converter()->convert([$row]);

        $this->assertSame('stopped', $counts['status']);
        $this->assertStringStartsWith('binary missing: ', $counts['reason']);
        $this->assertSame($row, $this->kit->table->row('wysiwyg/a.jpg'));
    }

    public function testAProgramThatRefusesTheWholeListChangesNoRow(): void
    {
        $row = $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->sandbox->binaryMode('exit2');

        $counts = $this->kit->converter()->convert([$row]);

        $this->assertSame('stopped', $counts['status']);
        $this->assertStringContainsString('job list unreadable', $counts['reason']);
        $this->assertSame($row, $this->kit->table->row('wysiwyg/a.jpg'));
    }

    public function testAProgramThatDiesOrAnswersNonsenseCostsEveryRowOfTheListATry(): void
    {
        foreach (['crash' => 'program_stopped', 'garbage' => 'answer_unreadable', 'short' => 'answer_unreadable',
            'scalars' => 'answer_unreadable', 'noresults' => 'answer_unreadable', 'list' => 'answer_unreadable'] as $mode => $reason) {
            $rows = [$this->kit->picture($mode . '/a.jpg'), $this->kit->picture($mode . '/b.jpg')];
            $this->kit->sandbox->binaryMode($mode);

            $counts = $this->kit->converter()->convert($rows);

            foreach (['a.jpg', 'b.jpg'] as $name) {
                $after = $this->kit->table->row($mode . '/' . $name);
                $this->assertSame(['new', 1, $reason], [$after['state'], $after['tries'], $after['reason']], $mode);
            }
            $this->assertSame(['ok', 2], [$counts['status'], $counts['failed']], $mode);
        }
    }

    public function testAProgramOverItsLimitIsStoppedAndCostsATry(): void
    {
        $row = $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->sandbox->binaryMode('hang');

        $start = microtime(true);
        $this->kit->converter()->convert([$row], 0.3);

        $this->assertLessThan(5.0, microtime(true) - $start);
        $after = $this->kit->table->row('wysiwyg/a.jpg');
        $this->assertSame(['new', 1, 'program_stopped'], [$after['state'], $after['tries'], $after['reason']]);
        $this->assertSame([], glob(dirname($this->kit->copy('wysiwyg/a.jpg')) . '/.*.tmp'));
    }

    public function testAFinishedCopyIsReplacedInOneStepAndNeverRemoved(): void
    {
        $row = $this->kit->picture('wysiwyg/a.jpg', 'webp', ['copy_stale_at' => 1_950_000]);
        $copy = $this->kit->writeCopy('wysiwyg/a.jpg');
        $inode = fileinode($copy);

        $this->kit->converter()->convert([$row]);

        clearstatcache();
        $this->assertSame('copy', file_get_contents($copy));
        $this->assertNotSame($inode, fileinode($copy), 'a new file took the name; the old one was not written into');

        $failing = $this->kit->picture('wysiwyg/fail.jpg', 'webp', ['copy_stale_at' => 1_950_000, 'tries' => 2]);
        $this->kit->writeCopy('wysiwyg/fail.jpg');
        $this->kit->converter()->convert([$failing]);
        $this->assertSame('an older copy', file_get_contents($this->kit->copy('wysiwyg/fail.jpg')));
        $this->assertSame(['failed', 1_950_000], [
            $this->kit->table->row('wysiwyg/fail.jpg')['state'],
            $this->kit->table->row('wysiwyg/fail.jpg')['copy_stale_at'],
        ]);
    }
}
