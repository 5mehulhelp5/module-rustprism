<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\Copy;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Test\Unit\Fixture\CopyKit;

/**
 * Looking at originals: the first look at a new picture, and noticing changed and removed ones.
 */
class SourceCheckTest extends TestCase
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

    public function testANewPictureGetsTheSizeAndTimeOfItsOriginal(): void
    {
        $this->kit->sandbox->media('wysiwyg/a.jpg', '1234567', 1_800_000);
        $this->kit->table->seed('wysiwyg/a.jpg');
        $this->kit->table->seed('wysiwyg/a.jpg', 'avif');

        $this->assertSame(2, $this->kit->sourceCheck()->measure(10));

        foreach (['webp', 'avif'] as $format) {
            $row = $this->kit->table->row('wysiwyg/a.jpg', $format);
            $this->assertSame(['new', 7, 1_800_000, 2_000_000], [$row['state'], $row['source_size'], $row['source_mtime'], $row['checked_at']]);
        }
        $this->assertSame(0, $this->kit->sourceCheck()->measure(10), 'a measured row is not measured again');
    }

    public function testANewPictureWithoutAnOriginalLeavesTheList(): void
    {
        $this->kit->table->seed('wysiwyg/missing.jpg');
        $this->kit->table->seed('wysiwyg/../../etc/passwd.jpg');
        $this->kit->sandbox->media('wysiwyg/empty.jpg', '');
        $this->kit->table->seed('wysiwyg/empty.jpg');

        $this->assertSame(3, $this->kit->sourceCheck()->measure(10));

        $this->assertNull($this->kit->table->row('wysiwyg/missing.jpg'));
        $this->assertNull($this->kit->table->row('wysiwyg/../../etc/passwd.jpg'));
        $empty = $this->kit->table->row('wysiwyg/empty.jpg');
        $this->assertSame(['skipped', 'empty_file'], [$empty['state'], $empty['reason']]);
    }

    public function testOnlyAsManyRowsAsAskedAreMeasured(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            $this->kit->sandbox->media('wysiwyg/' . $name . '.jpg');
            $this->kit->table->seed('wysiwyg/' . $name . '.jpg');
        }

        $this->assertSame(2, $this->kit->sourceCheck()->measure(2));
        $this->assertSame(0, $this->kit->table->row('wysiwyg/c.jpg')['source_size']);
    }

    public function testAnUnchangedOriginalIsOnlyNotedAsLookedAt(): void
    {
        $this->kit->picture('wysiwyg/a.jpg', 'webp', ['state' => 'done', 'checked_at' => 1_000]);
        $this->kit->writeCopy('wysiwyg/a.jpg');
        $this->kit->picture('wysiwyg/b.jpg', 'webp', ['state' => 'skipped', 'reason' => 'not_smaller', 'checked_at' => 1_000]);
        $this->kit->picture('wysiwyg/recent.jpg', 'webp', ['state' => 'done', 'checked_at' => 1_999_000]);
        $this->kit->writeCopy('wysiwyg/recent.jpg');

        $found = $this->kit->sourceCheck()->recheck(1_990_000, 10);

        $this->assertSame(['checked' => 2, 'changed' => 0, 'gone' => 0], $found);
        $a = $this->kit->table->row('wysiwyg/a.jpg');
        $this->assertSame(['done', 2_000_000, 0], [$a['state'], $a['checked_at'], $a['copy_stale_at']]);
        $b = $this->kit->table->row('wysiwyg/b.jpg');
        $this->assertSame(['skipped', 'not_smaller', 2_000_000], [$b['state'], $b['reason'], $b['checked_at']]);
        $this->assertSame(1_999_000, $this->kit->table->row('wysiwyg/recent.jpg')['checked_at']);
        $this->assertSame(1, $this->kit->table->queries['change'], 'unchanged rows are noted in one statement');
    }

    public function testAChangedOriginalIsQueuedAgainAndItsCopyIsNoLongerNamed(): void
    {
        $this->kit->picture('wysiwyg/size.jpg', 'webp', ['state' => 'done', 'bytes_out' => 4]);
        $this->kit->writeCopy('wysiwyg/size.jpg');
        $this->kit->picture('wysiwyg/time.jpg', 'webp', ['state' => 'done']);
        $this->kit->writeCopy('wysiwyg/time.jpg');
        $this->kit->picture('wysiwyg/skipped.jpg', 'webp', ['state' => 'skipped', 'reason' => 'not_smaller']);
        $this->kit->picture('wysiwyg/failed.jpg', 'webp', ['state' => 'failed', 'reason' => 'decode', 'tries' => 3]);
        $this->kit->sandbox->media('wysiwyg/size.jpg', 'another original', 1_900_000);
        $this->kit->sandbox->media('wysiwyg/time.jpg', 'an original', 1_950_000);
        $this->kit->sandbox->media('wysiwyg/skipped.jpg', 'smaller', 1_950_000);
        $this->kit->sandbox->media('wysiwyg/failed.jpg', 'repaired', 1_950_000);

        $found = $this->kit->sourceCheck()->recheck(1_990_000, 10);

        $this->assertSame(['checked' => 4, 'changed' => 4, 'gone' => 0], $found);
        $size = $this->kit->table->row('wysiwyg/size.jpg');
        $this->assertSame(['new', 16, 1_900_000, 2_000_000, 2_000_000], [$size['state'], $size['source_size'],
            $size['source_mtime'], $size['checked_at'], $size['copy_stale_at']]);
        $this->assertSame(['new', 1_950_000, 2_000_000], [
            $this->kit->table->row('wysiwyg/time.jpg')['state'],
            $this->kit->table->row('wysiwyg/time.jpg')['source_mtime'],
            $this->kit->table->row('wysiwyg/time.jpg')['copy_stale_at'],
        ]);
        $skipped = $this->kit->table->row('wysiwyg/skipped.jpg');
        $this->assertSame(['new', null, 0], [$skipped['state'], $skipped['reason'], $skipped['copy_stale_at']]);
        $failed = $this->kit->table->row('wysiwyg/failed.jpg');
        $this->assertSame(['new', null, 0], [$failed['state'], $failed['reason'], $failed['tries']]);
        $this->assertFileExists($this->kit->copy('wysiwyg/size.jpg'), 'the copy stays until a new one takes its name');
    }

    public function testAnOriginalThatIsGoneIsMarkedWhenItHadACopyAndLeavesTheListOtherwise(): void
    {
        $this->kit->picture('wysiwyg/done.jpg', 'webp', ['state' => 'done']);
        $this->kit->writeCopy('wysiwyg/done.jpg');
        $this->kit->picture('wysiwyg/skipped.jpg', 'webp', ['state' => 'skipped']);
        $this->kit->picture('wysiwyg/stale.jpg', 'webp', ['state' => 'skipped', 'copy_stale_at' => 1_500_000]);
        foreach (['done', 'skipped', 'stale'] as $name) {
            unlink($this->kit->sandbox->root . '/media/wysiwyg/' . $name . '.jpg');
        }

        $found = $this->kit->sourceCheck()->recheck(1_990_000, 10);

        $this->assertSame(['checked' => 3, 'changed' => 0, 'gone' => 3], $found);
        $done = $this->kit->table->row('wysiwyg/done.jpg');
        $this->assertSame(['gone', 2_000_000, 2_000_000], [$done['state'], $done['copy_stale_at'], $done['checked_at']]);
        $this->assertNull($this->kit->table->row('wysiwyg/skipped.jpg'));
        $this->assertSame(['gone', 1_500_000], [
            $this->kit->table->row('wysiwyg/stale.jpg')['state'],
            $this->kit->table->row('wysiwyg/stale.jpg')['copy_stale_at'],
        ]);
        $this->assertFileExists($this->kit->copy('wysiwyg/done.jpg'), 'the copy is not removed here');
    }

    public function testAFinishedRowWhoseCopyFileIsGoneIsQueuedAgain(): void
    {
        $this->kit->picture('wysiwyg/a.jpg', 'webp', ['state' => 'done', 'bytes_out' => 4]);

        $found = $this->kit->sourceCheck()->recheck(1_990_000, 10);

        $this->assertSame(['checked' => 1, 'changed' => 1, 'gone' => 0], $found);
        $row = $this->kit->table->row('wysiwyg/a.jpg');
        $this->assertSame(['new', 0, 0], [$row['state'], $row['copy_stale_at'], $row['tries']]);
    }

    public function testTheRowsLookedAtLongestAgoComeFirst(): void
    {
        $this->kit->picture('wysiwyg/later.jpg', 'webp', ['state' => 'skipped', 'checked_at' => 500]);
        $this->kit->picture('wysiwyg/first.jpg', 'webp', ['state' => 'skipped', 'checked_at' => 100]);

        $this->kit->sourceCheck()->recheck(1_990_000, 1);

        $this->assertSame(2_000_000, $this->kit->table->row('wysiwyg/first.jpg')['checked_at']);
        $this->assertSame(500, $this->kit->table->row('wysiwyg/later.jpg')['checked_at']);
    }

    public function testNewRowsAreNotLookedAtHere(): void
    {
        $this->kit->picture('wysiwyg/new.jpg');

        $this->assertSame(['checked' => 0, 'changed' => 0, 'gone' => 0], $this->kit->sourceCheck()->recheck(1_990_000, 10));
    }

    public function testAGoneOriginalThatCameBackIsQueuedAgainAndOneThatDidNotStaysGone(): void
    {
        $this->kit->picture('wysiwyg/back.jpg', 'webp', ['state' => 'gone', 'copy_stale_at' => 1_500_000]);
        $this->kit->table->seed('wysiwyg/away.jpg', 'webp', ['state' => 'gone', 'copy_stale_at' => 1_500_000]);

        $found = $this->kit->sourceCheck()->recheck(1_990_000, 10);

        $this->assertSame(['checked' => 2, 'changed' => 1, 'gone' => 1], $found);
        $back = $this->kit->table->row('wysiwyg/back.jpg');
        $this->assertSame(['new', 1_500_000, 11], [$back['state'], $back['copy_stale_at'], $back['source_size']]);
        $away = $this->kit->table->row('wysiwyg/away.jpg');
        $this->assertSame(['gone', 1_500_000, 2_000_000], [$away['state'], $away['copy_stale_at'], $away['checked_at']]);
    }
}
