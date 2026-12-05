<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Storeframe\Rustprism\Api\WorkListInterface;
use Storeframe\Rustprism\Model\PageCacheEmptied;
use Storeframe\Rustprism\Model\ResourceModel\WorkList;

/**
 * Removes copy files that no page can name any more. The only place a copy file is removed.
 *
 * A page names a copy only while its row is `done`. A row that leaves `done` (the original was changed
 * or removed) keeps its copy file and the time since which no newly rendered page names it. A page
 * rendered before that time may still be kept by the page cache, so the file is removed only after the
 * whole page cache was emptied later than that time, and later by a margin that is longer than any
 * page takes to render: a page that read the row as `done` just before it changed has then either
 * been stored and emptied with the rest, or would have had to take longer than the margin to render.
 * Until a full emptying is seen, the file stays.
 */
class Cleaner
{
    /** Seconds between the moment pages stopped naming a copy and an emptying that counts for it. */
    public const MARGIN = 900;

    /**
     * @param Locator $locator
     * @param WorkList $resource
     * @param PageCacheEmptied $pageCacheEmptied
     */
    public function __construct(
        private readonly Locator $locator,
        private readonly WorkList $resource,
        private readonly PageCacheEmptied $pageCacheEmptied
    ) {
    }

    /**
     * Removes the copy files whose time has come.
     *
     * @param int $limit rows at most
     * @return int files and rows dealt with
     */
    public function clean(int $limit): int
    {
        $emptied = $this->pageCacheEmptied->time();
        if ($emptied <= self::MARGIN) {
            return 0;
        }
        $rows = $this->resource->staleUntil($emptied - self::MARGIN, $limit);
        foreach ($rows as $row) {
            $this->locator->removeCopy((string) $row['path'], (string) $row['format']);
            if ($row['state'] !== WorkListInterface::STATE_GONE) {
                $this->resource->change([(int) $row['copy_id']], ['copy_stale_at' => 0]);
            } elseif ($this->locator->source((string) $row['path']) === null) {
                $this->resource->remove([(int) $row['copy_id']]);
            } else {
                $this->resource->change([(int) $row['copy_id']], ['state' => WorkListInterface::STATE_NEW,
                    'reason' => null, 'tries' => 0, 'source_size' => 0, 'source_mtime' => 0, 'copy_stale_at' => 0]);
            }
        }
        return count($rows);
    }
}
