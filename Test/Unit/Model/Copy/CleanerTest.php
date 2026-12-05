<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\Copy\Cleaner;
use Storeframe\Rustprism\Model\PageCacheEmptied;
use Storeframe\Rustprism\Test\Unit\Fixture\CopyKit;
use Storeframe\Rustprism\Test\Unit\Fixture\FixedClock;
use Storeframe\Rustprism\Test\Unit\Fixture\MemoryFlags;

/**
 * A copy file is removed only when no kept page can name it any more.
 */
class CleanerTest extends TestCase
{
    /**
     * @var CopyKit
     */
    private CopyKit $kit;

    /**
     * @var MemoryFlags
     */
    private MemoryFlags $flags;

    protected function setUp(): void
    {
        $this->kit = new CopyKit();
        $this->flags = new MemoryFlags();
    }

    protected function tearDown(): void
    {
        $this->kit->sandbox->remove();
    }

    private function cleaner(): Cleaner
    {
        return new Cleaner($this->kit->locator, $this->kit->table, new PageCacheEmptied($this->flags, new FixedClock()));
    }

    private function emptiedAt(int $time): void
    {
        (new PageCacheEmptied($this->flags, new FixedClock((float) $time)))->note();
    }

    /**
     * A row whose original is gone and whose copy pages stopped naming at a time.
     */
    private function gone(string $path, int $staleAt): string
    {
        $this->kit->table->seed($path, 'webp', ['state' => 'gone', 'copy_stale_at' => $staleAt, 'source_size' => 11]);
        return $this->kit->writeCopy($path);
    }

    public function testNoCopyIsRemovedBeforeTheWholePageCacheWasEmptied(): void
    {
        $copy = $this->gone('wysiwyg/a.jpg', 1_000_000);

        $this->assertSame(0, $this->cleaner()->clean(100));

        $this->assertFileExists($copy);
        $this->assertSame('gone', $this->kit->table->row('wysiwyg/a.jpg')['state']);
    }

    public function testAnEmptyingBeforePagesStoppedNamingTheCopyDoesNotCount(): void
    {
        $copy = $this->gone('wysiwyg/a.jpg', 1_000_000);
        $this->emptiedAt(999_000);

        $this->assertSame(0, $this->cleaner()->clean(100));
        $this->assertFileExists($copy);
    }

    public function testAnEmptyingTooSoonAfterwardsDoesNotCountBecauseAPageMayStillBeOnItsWay(): void
    {
        $copy = $this->gone('wysiwyg/a.jpg', 1_000_000);
        $this->emptiedAt(1_000_000 + Cleaner::MARGIN - 1);

        $this->assertSame(0, $this->cleaner()->clean(100));
        $this->assertFileExists($copy);
    }

    public function testAfterALaterEmptyingTheCopyAndTheRowOfAGoneOriginalAreRemoved(): void
    {
        $copy = $this->gone('wysiwyg/a.jpg', 1_000_000);
        $this->gone('wysiwyg/b.jpg', 1_000_500);
        $other = $this->kit->writeCopy('wysiwyg/other.jpg');
        $this->emptiedAt(1_000_000 + Cleaner::MARGIN);

        $this->assertSame(1, $this->cleaner()->clean(100));

        $this->assertFileDoesNotExist($copy);
        $this->assertNull($this->kit->table->row('wysiwyg/a.jpg'));
        $this->assertFileExists($this->kit->copy('wysiwyg/b.jpg'), 'pages stopped naming this one later');
        $this->assertSame('gone', $this->kit->table->row('wysiwyg/b.jpg')['state']);
        $this->assertFileExists($other, 'a copy without a row is not this class\'s to remove');
    }

    public function testTheCopyOfAFinishedRowIsNeverRemoved(): void
    {
        $this->kit->picture('wysiwyg/a.jpg', 'webp', ['state' => 'done']);
        $copy = $this->kit->writeCopy('wysiwyg/a.jpg');
        $this->emptiedAt(1_999_999);

        $this->assertSame(0, $this->cleaner()->clean(100));
        $this->assertFileExists($copy);
        $this->assertSame('done', $this->kit->table->row('wysiwyg/a.jpg')['state']);
    }

    public function testAnOldCopyOfASkippedOrFailedOrWaitingPictureIsRemovedAndItsRowStays(): void
    {
        foreach (['skipped', 'failed', 'new'] as $state) {
            $this->kit->picture('wysiwyg/' . $state . '.jpg', 'webp', ['state' => $state, 'copy_stale_at' => 1_000_000]);
            $this->kit->writeCopy('wysiwyg/' . $state . '.jpg');
        }
        $this->emptiedAt(1_500_000);

        $this->assertSame(3, $this->cleaner()->clean(100));

        foreach (['skipped', 'failed', 'new'] as $state) {
            $this->assertFileDoesNotExist($this->kit->copy('wysiwyg/' . $state . '.jpg'));
            $row = $this->kit->table->row('wysiwyg/' . $state . '.jpg');
            $this->assertSame([$state, 0], [$row['state'], $row['copy_stale_at']]);
        }
    }

    public function testAnOriginalThatCameBackIsQueuedAgain(): void
    {
        $copy = $this->gone('wysiwyg/a.jpg', 1_000_000);
        $this->kit->sandbox->media('wysiwyg/a.jpg', 'back again');
        $this->emptiedAt(1_500_000);

        $this->cleaner()->clean(100);

        $this->assertFileDoesNotExist($copy);
        $row = $this->kit->table->row('wysiwyg/a.jpg');
        $this->assertSame(['new', 0, 0, 0], [$row['state'], $row['source_size'], $row['copy_stale_at'], $row['tries']]);
    }

    public function testARowWhoseCopyFileIsAlreadyGoneIsTidiedAllTheSame(): void
    {
        $this->kit->table->seed('wysiwyg/a.jpg', 'webp', ['state' => 'gone', 'copy_stale_at' => 1_000_000]);
        $this->emptiedAt(1_500_000);

        $this->assertSame(1, $this->cleaner()->clean(100));
        $this->assertNull($this->kit->table->row('wysiwyg/a.jpg'));
    }

    public function testOnlyAsManyRowsAsAskedAreDealtWith(): void
    {
        $this->gone('wysiwyg/a.jpg', 1_000_000);
        $this->gone('wysiwyg/b.jpg', 1_000_000);
        $this->emptiedAt(1_500_000);

        $this->assertSame(1, $this->cleaner()->clean(1));
        $this->assertCount(1, $this->kit->table->rows);
    }
}
