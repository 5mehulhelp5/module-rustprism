<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Storeframe\Rustprism\Api\WorkListInterface;
use Storeframe\Rustprism\Model\Clock;
use Storeframe\Rustprism\Model\ResourceModel\WorkList;

/**
 * Looks at the originals of rows: the first look at a new picture, and noticing later that an original
 * was changed or removed.
 *
 * A changed original (another size or modification time than its row holds) makes its row `new` again.
 * From that moment pages stop naming the copy, and the file stays where it is until a new copy takes
 * its name. So does a finished row whose copy file is not there any more. An original that is gone
 * only gets its row marked `gone`, and is queued again when it comes back; a row that never had a copy
 * file is simply removed. No copy file is removed here.
 */
class SourceCheck
{
    /**
     * @param Locator $locator
     * @param WorkList $resource
     * @param Clock $clock
     */
    public function __construct(
        private readonly Locator $locator,
        private readonly WorkList $resource,
        private readonly Clock $clock
    ) {
    }

    /**
     * Gives new rows the size and time of their original, so that the largest can be converted first.
     *
     * @param int $limit rows at most
     * @return int rows looked at
     */
    public function measure(int $limit): int
    {
        $now = (int) $this->clock->now();
        $rows = $this->resource->unmeasured($limit);
        foreach ($rows as $row) {
            $source = $this->locator->source((string) $row['path']);
            if ($source === null) {
                $this->gone($row, $now);
            } elseif ($source['size'] === 0) {
                $this->resource->change([(int) $row['copy_id']], ['state' => WorkListInterface::STATE_SKIPPED,
                    'reason' => 'empty_file', 'source_mtime' => $source['mtime'], 'checked_at' => $now]);
            } else {
                $this->resource->change([(int) $row['copy_id']], ['source_size' => $source['size'],
                    'source_mtime' => $source['mtime'], 'checked_at' => $now]);
            }
        }
        return count($rows);
    }

    /**
     * Looks again at the originals of decided and of gone rows that were last looked at before a time.
     *
     * @param int $before unix time
     * @param int $limit rows at most
     * @return array{checked:int, changed:int, gone:int}
     */
    public function recheck(int $before, int $limit): array
    {
        $now = (int) $this->clock->now();
        $found = ['checked' => 0, 'changed' => 0, 'gone' => 0];
        $unchanged = [];
        $states = [WorkListInterface::STATE_DONE, WorkListInterface::STATE_SKIPPED, WorkListInterface::STATE_FAILED,
            WorkListInterface::STATE_GONE];
        foreach ($this->resource->checkedBefore($states, $before, $limit) as $row) {
            $found['checked']++;
            $done = $row['state'] === WorkListInterface::STATE_DONE;
            $source = $this->locator->source((string) $row['path']);
            if ($source === null) {
                $this->gone($row, $now);
                $found['gone']++;
                continue;
            }
            $hasCopy = !$done || $this->locator->hasCopy((string) $row['path'], (string) $row['format']);
            $same = $source['size'] === (int) $row['source_size'] && $source['mtime'] === (int) $row['source_mtime'];
            if ($hasCopy && $same && $row['state'] !== WorkListInterface::STATE_GONE) {
                $unchanged[] = (int) $row['copy_id'];
                continue;
            }
            $this->resource->change([(int) $row['copy_id']], [
                'state' => WorkListInterface::STATE_NEW,
                'reason' => null,
                'tries' => 0,
                'source_size' => $source['size'],
                'source_mtime' => $source['mtime'],
                'checked_at' => $now,
                'copy_stale_at' => $done && $hasCopy ? $now : (int) $row['copy_stale_at'],
            ]);
            $found['changed']++;
        }
        $this->resource->change($unchanged, ['checked_at' => $now]);
        return $found;
    }

    /**
     * Marks the row of an original that is gone, or removes it.
     *
     * The row is marked when a copy of the original is or may be on disk, and removed otherwise.
     *
     * @param array<string,mixed> $row
     * @param int $now
     * @return void
     */
    private function gone(array $row, int $now): void
    {
        $stale = (int) $row['copy_stale_at'];
        if ($stale === 0 && $row['state'] === WorkListInterface::STATE_DONE) {
            $stale = $now;
        }
        if ($stale === 0) {
            $this->resource->remove([(int) $row['copy_id']]);
            return;
        }
        $this->resource->change([(int) $row['copy_id']], ['state' => WorkListInterface::STATE_GONE,
            'copy_stale_at' => $stale, 'checked_at' => $now]);
    }
}
