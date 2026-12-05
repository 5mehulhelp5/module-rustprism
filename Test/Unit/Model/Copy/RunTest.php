<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Cleaner;
use Storeframe\Rustprism\Model\Copy\Conditions;
use Storeframe\Rustprism\Model\Copy\LastConversion;
use Storeframe\Rustprism\Model\Copy\Run;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\PageCacheEmptied;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Model\VarFile;
use Storeframe\Rustprism\Test\Unit\Fixture\CopyKit;
use Storeframe\Rustprism\Test\Unit\Fixture\FixedClock;
use Storeframe\Rustprism\Test\Unit\Fixture\MemoryFlags;
use Storeframe\Rustprism\Test\Unit\Fixture\MemoryLocks;
use Storeframe\Rustprism\Test\Unit\Fixture\TimedConverter;

/**
 * One run over the work list: the lock, the time budget, the order of the work and what is kept of it.
 */
class RunTest extends TestCase
{
    /**
     * @var CopyKit
     */
    private CopyKit $kit;

    /**
     * @var MemoryLocks
     */
    private MemoryLocks $locks;

    /**
     * @var MemoryFlags
     */
    private MemoryFlags $flags;

    /**
     * @var TimedConverter
     */
    private TimedConverter $converter;

    /**
     * @var string|null what the storage check answers
     */
    private ?string $storageProblem = null;

    protected function setUp(): void
    {
        $this->kit = new CopyKit();
        $this->locks = new MemoryLocks();
        $this->flags = new MemoryFlags();
    }

    protected function tearDown(): void
    {
        $this->kit->sandbox->remove();
    }

    private function newRun(?CopyKit $kit = null): Run
    {
        $kit ??= $this->kit;
        $readiness = $this->createStub(Readiness::class);
        $readiness->method('storageProblem')->willReturnCallback(fn (): ?string => $this->storageProblem);
        $readiness->method('binaryProblem')->willReturnCallback(static fn (): ?string => $kit->binary->problem());
        $this->converter = new TimedConverter($kit->converter(), $kit->clock);
        return new Run(
            new Conditions($kit->settings, $readiness),
            $this->locks,
            $kit->table,
            $kit->sourceCheck(),
            $this->converter,
            new Cleaner($kit->locator, $kit->table, new PageCacheEmptied($this->flags, $kit->clock)),
            new LastConversion(new VarFile($kit->sandbox->mediaFilesystem())),
            $kit->clock
        );
    }

    private function lastConversion(): ?array
    {
        return (new LastConversion(new VarFile($this->kit->sandbox->mediaFilesystem())))->read();
    }

    public function testNewPicturesAreMeasuredConvertedAndCounted(): void
    {
        $this->kit->sandbox->media('wysiwyg/a.jpg', 'an original');
        $this->kit->sandbox->media('wysiwyg/notsmaller.jpg', 'an original');
        $this->kit->table->seed('wysiwyg/a.jpg');
        $this->kit->table->seed('wysiwyg/notsmaller.jpg');
        $this->kit->table->seed('wysiwyg/missing.jpg');

        $result = $this->newRun()->execute(240.0);

        $this->assertSame('ok', $result['status']);
        $this->assertSame([1, 1, 0, 0, false], [$result['done'], $result['skipped'], $result['failed'], $result['missing'], $result['left']]);
        $this->assertSame('done', $this->kit->table->row('wysiwyg/a.jpg')['state']);
        $this->assertFileExists($this->kit->copy('wysiwyg/a.jpg'));
        $this->assertNull($this->kit->table->row('wysiwyg/missing.jpg'), 'never had an original: gone at the first look');
        $kept = $this->lastConversion();
        $this->assertSame([1, 1, 0, 0, 11, 4], [$kept['done'], $kept['skipped'], $kept['failed'], $kept['missing'],
            $kept['bytes_in'], $kept['bytes_out']]);
        $this->assertSame('ok', $kept['status']);
    }

    public function testTheRunHoldsOneLockAndGivesItBack(): void
    {
        $this->newRun()->execute(240.0);

        $this->assertSame(['lock storeframe_rustprism_convert 0', 'unlock storeframe_rustprism_convert'], $this->locks->calls);
    }

    public function testARunThatFindsTheLockHeldDoesNothingAndLeavesTheLockAlone(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $this->locks->held['storeframe_rustprism_convert'] = true;

        $result = $this->newRun()->execute(240.0);

        $this->assertSame('locked', $result['status']);
        $this->assertSame('new', $this->kit->table->row('wysiwyg/a.jpg')['state']);
        $this->assertSame(['lock storeframe_rustprism_convert 0'], $this->locks->calls);
        $this->assertTrue($this->locks->isLocked('storeframe_rustprism_convert'));
        $this->assertNull($this->lastConversion());
    }

    public function testTheLockIsGivenBackWhenTheRunFails(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $run = $this->newRun();
        $this->converter->failure = new \RuntimeException('the database went away');

        try {
            $run->execute(240.0);
            $this->fail('the error is not hidden');
        } catch (\RuntimeException $e) {
            $this->assertSame('the database went away', $e->getMessage());
        }
        $this->assertFalse($this->locks->isLocked('storeframe_rustprism_convert'));
    }

    public function testNothingRunsWhileTheSettingIsOffOrAConditionFails(): void
    {
        $off = new CopyKit([Settings::XML_PATH_ENABLED => '0']);
        $this->assertSame(['status' => 'not_ready', 'reason' => 'making copies is switched off'], $this->newRun($off)->execute(1.0));
        $off->sandbox->remove();

        $none = new CopyKit([Settings::XML_PATH_FORMATS => '']);
        $this->assertSame('no format is chosen', $this->newRun($none)->execute(1.0)['reason']);
        $none->sandbox->remove();

        $this->storageProblem = 'media files are kept in the database';
        $this->assertSame('media files are kept in the database', $this->newRun()->execute(1.0)['reason']);
        $this->storageProblem = null;

        unlink($this->kit->binary->path());
        $result = $this->newRun()->execute(1.0);
        $this->assertSame('not_ready', $result['status']);
        $this->assertStringStartsWith('binary missing: ', $result['reason']);
        $this->assertSame([], $this->locks->calls);
    }

    public function testTheBudgetIsCheckedBetweenSmallListsAndTheRestWaitsForTheNextRun(): void
    {
        for ($n = 0; $n < 40; $n++) {
            $this->kit->picture('wysiwyg/p' . $n . '.jpg');
        }
        $run = $this->newRun();
        $this->converter->seconds = 100.0;

        $result = $run->execute(240.0);

        $this->assertCount(3, $this->converter->asked, 'a fourth list would start after the budget');
        foreach ($this->converter->asked as $list) {
            $this->assertCount(8, $list['paths'], 'four per thread');
        }
        $this->assertSame([270.0, 170.0, 70.0], array_column($this->converter->asked, 'limit'), 'what is left, and half a minute');
        $this->assertSame([24, true], [$result['done'], $result['left']]);
        $this->assertCount(16, $this->kit->table->pending(['webp'], 100));
    }

    public function testWithoutABudgetTheWholeListIsDoneAndTheProgramKeepsItsOwnLimit(): void
    {
        for ($n = 0; $n < 20; $n++) {
            $this->kit->picture('wysiwyg/p' . $n . '.jpg');
        }
        $run = $this->newRun();
        $this->converter->seconds = 1000.0;

        $result = $run->execute();

        $this->assertSame([20, false], [$result['done'], $result['left']]);
        $this->assertSame([null, null, null], array_column($this->converter->asked, 'limit'));
    }

    public function testTheLargestOriginalsGoFirst(): void
    {
        $this->kit->picture('wysiwyg/small.jpg', 'webp', [], 'x');
        $this->kit->picture('wysiwyg/large.jpg', 'webp', [], str_repeat('x', 500));
        $this->kit->picture('wysiwyg/medium.jpg', 'webp', [], str_repeat('x', 50));

        $run = $this->newRun();
        $run->execute(240.0);

        $this->assertSame(['wysiwyg/large.jpg', 'wysiwyg/medium.jpg', 'wysiwyg/small.jpg'], $this->converter->asked[0]['paths']);
    }

    public function testAPictureThatFailedBeforeIsTriedAloneSoThatItCannotTakeOthersWithIt(): void
    {
        $this->kit->picture('wysiwyg/fail.jpg', 'webp', [], str_repeat('x', 500));
        $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->picture('wysiwyg/b.jpg');

        $run = $this->newRun();
        $result = $run->execute(240.0);

        $this->assertSame(
            [['wysiwyg/fail.jpg', 'wysiwyg/a.jpg', 'wysiwyg/b.jpg'], ['wysiwyg/fail.jpg'], ['wysiwyg/fail.jpg']],
            array_column($this->converter->asked, 'paths')
        );
        $this->assertSame(['failed', 3], [
            $this->kit->table->row('wysiwyg/fail.jpg')['state'],
            $this->kit->table->row('wysiwyg/fail.jpg')['tries'],
        ]);
        $this->assertSame([2, 3], [$result['done'], $result['failed']]);
    }

    public function testOnlyTheAskedFormatsAreConverted(): void
    {
        $this->kit->picture('wysiwyg/a.jpg', 'webp');
        $this->kit->picture('wysiwyg/a.jpg', 'avif');

        $this->newRun()->execute(240.0);
        $this->assertSame(['done', 'new'], [
            $this->kit->table->row('wysiwyg/a.jpg', 'webp')['state'],
            $this->kit->table->row('wysiwyg/a.jpg', 'avif')['state'],
        ], 'only the configured format');

        $this->newRun()->execute(240.0, ['avif']);
        $this->assertSame('done', $this->kit->table->row('wysiwyg/a.jpg', 'avif')['state']);
    }

    public function testAProgramThatStopsWorkingEndsTheRunWithoutSpendingTries(): void
    {
        for ($n = 0; $n < 20; $n++) {
            $this->kit->picture('wysiwyg/p' . $n . '.jpg');
        }
        $this->kit->sandbox->binaryMode('exit2');

        $run = $this->newRun();
        $result = $run->execute(240.0);

        $this->assertSame('stopped', $result['status']);
        $this->assertStringContainsString('refused the job list', $result['reason']);
        $this->assertCount(1, $this->converter->asked);
        $this->assertCount(20, $this->kit->table->pending(['webp'], 100));
        $this->assertSame('stopped', $this->lastConversion()['status']);
        $this->assertFalse($this->locks->isLocked('storeframe_rustprism_convert'));
    }

    public function testChangedOriginalsAreNoticedBeforeConvertingAndConvertedInTheSameRun(): void
    {
        $this->kit->picture('wysiwyg/a.jpg', 'webp', ['state' => 'done', 'checked_at' => 1_000]);
        $this->kit->writeCopy('wysiwyg/a.jpg');
        $this->kit->sandbox->media('wysiwyg/a.jpg', 'another original', 1_950_000);
        $this->kit->picture('wysiwyg/recent.jpg', 'webp', ['state' => 'skipped', 'checked_at' => 2_000_000 - 3_599]);
        $this->kit->sandbox->media('wysiwyg/recent.jpg', 'changed a moment ago', 1_950_000);

        $result = $this->newRun()->execute(240.0);

        $row = $this->kit->table->row('wysiwyg/a.jpg');
        $this->assertSame(['done', 16, 0], [$row['state'], $row['source_size'], $row['copy_stale_at']]);
        $this->assertSame('copy', file_get_contents($this->kit->copy('wysiwyg/a.jpg')));
        $this->assertSame([1, 1], [$result['changed'], $result['done']]);
        $this->assertSame('skipped', $this->kit->table->row('wysiwyg/recent.jpg')['state'], 'looked at less than an hour ago');
    }

    public function testCopiesNoPageCanNameAreRemovedAtTheEndOfTheRun(): void
    {
        $this->kit->table->seed('wysiwyg/old.jpg', 'webp', ['state' => 'gone', 'copy_stale_at' => 1_000_000]);
        $copy = $this->kit->writeCopy('wysiwyg/old.jpg');
        $this->flags->flags['storeframe_rustprism_page_cache_emptied'] = 1_500_000;

        $result = $this->newRun()->execute(240.0);

        $this->assertFileDoesNotExist($copy);
        $this->assertSame(1, $result['removed']);
        $this->assertSame(1, $this->lastConversion()['removed']);
    }

    public function testEveryListIsReportedToTheCaller(): void
    {
        for ($n = 0; $n < 10; $n++) {
            $this->kit->picture('wysiwyg/p' . $n . '.jpg');
        }
        $seen = [];

        $this->newRun()->execute(0.0, null, static function (array $totals) use (&$seen): void {
            $seen[] = $totals['done'];
        });

        $this->assertSame([8, 10], $seen);
    }
}
