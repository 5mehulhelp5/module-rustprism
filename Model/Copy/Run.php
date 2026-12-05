<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Magento\Framework\Lock\LockManagerInterface;
use Storeframe\Rustprism\Model\Clock;
use Storeframe\Rustprism\Model\ResourceModel\WorkList;

/**
 * One run over the work list, for the cron job and the command alike.
 *
 * Only one run works at a time: a second one finds the lock held and ends. The order of the work:
 * originals that were decided long ago are looked at again, new pictures get their first look, then
 * the new rows are converted in small lists, the largest originals first, and at the end copies that
 * no page can name any more are removed.
 *
 * The time budget is checked before every list, and the program may take what is left of the budget
 * and half a minute for a list, so a run ends at most half a minute after its budget. A picture that
 * failed before is converted in a list of its own, so that a picture the program cannot get through
 * costs the pictures next to it one try at most.
 */
class Run
{
    public const LOCK = 'storeframe_rustprism_convert';

    /** Seconds after which the original of a decided row is looked at again. */
    private const RECHECK_AFTER = 3600;

    /** Rows looked at again per run; a look reads no picture data. */
    private const RECHECK_ROWS = 2000;

    private const MEASURE_ROWS = 500;

    private const CLEAN_ROWS = 1000;

    /** Copies per list for each thread, and the most a list holds. */
    private const LIST_PER_THREAD = 4;
    private const LIST_MOST = 16;

    /** Seconds the program may run past the budget before it is stopped. */
    private const OVERRUN = 30.0;

    /**
     * @param Conditions $conditions
     * @param LockManagerInterface $lockManager
     * @param WorkList $resource
     * @param SourceCheck $sourceCheck
     * @param Converter $converter
     * @param Cleaner $cleaner
     * @param LastConversion $lastConversion
     * @param Clock $clock
     */
    public function __construct(
        private readonly Conditions $conditions,
        private readonly LockManagerInterface $lockManager,
        private readonly WorkList $resource,
        private readonly SourceCheck $sourceCheck,
        private readonly Converter $converter,
        private readonly Cleaner $cleaner,
        private readonly LastConversion $lastConversion,
        private readonly Clock $clock
    ) {
    }

    /**
     * Works on the list until it is empty or the budget is used up.
     *
     * `status` is `ok`, `not_ready` (a condition fails; `reason` says which), `locked` (another run is
     * at work) or `stopped` (the program could not be used; `reason` says why). `left` says that the
     * budget ended with pictures still waiting.
     *
     * @param float $budget seconds; 0 for no limit
     * @param list<string>|null $formats the formats to convert; null for the configured ones
     * @param callable|null $progress called with the totals so far after every list
     * @return array<string, mixed>
     */
    public function execute(float $budget = 0.0, ?array $formats = null, ?callable $progress = null): array
    {
        $problem = $this->conditions->problem();
        if ($problem !== null) {
            return ['status' => 'not_ready', 'reason' => $problem];
        }
        if (!$this->lockManager->lock(self::LOCK, 0)) {
            return ['status' => 'locked', 'reason' => 'another run is at work'];
        }
        try {
            $result = $this->work($budget, $formats, $progress);
            $this->lastConversion->write($result);
            return $result;
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }

    /**
     * The work of a run, under the lock.
     *
     * @param float $budget
     * @param list<string>|null $formats
     * @param callable|null $progress
     * @return array<string, mixed>
     */
    private function work(float $budget, ?array $formats, ?callable $progress): array
    {
        $start = $this->clock->now();
        $left = fn (): ?float => $budget > 0 ? $start + $budget - $this->clock->now() : null;
        $over = static fn (?float $seconds): bool => $seconds !== null && $seconds <= 0;
        $formats ??= $this->conditions->formats();
        $totals = ['status' => 'ok', 'done' => 0, 'skipped' => 0, 'failed' => 0, 'missing' => 0, 'bytes_in' => 0,
            'bytes_out' => 0, 'seconds' => 0.0, 'changed' => 0, 'gone' => 0, 'removed' => 0, 'left' => false];

        $looked = $this->sourceCheck->recheck((int) $start - self::RECHECK_AFTER, self::RECHECK_ROWS);
        $totals['changed'] = $looked['changed'];
        $totals['gone'] = $looked['gone'];
        while (!$over($left()) && $this->sourceCheck->measure(self::MEASURE_ROWS) === self::MEASURE_ROWS) {
            continue;
        }

        $size = max(1, min(self::LIST_MOST, self::LIST_PER_THREAD * $this->converter->threads()));
        while (true) {
            $rows = $this->nextList($formats, $size);
            if ($rows === []) {
                break;
            }
            $seconds = $left();
            if ($over($seconds)) {
                $totals['left'] = true;
                break;
            }
            $counts = $this->converter->convert($rows, $seconds === null ? null : $seconds + self::OVERRUN);
            foreach (['done', 'skipped', 'failed', 'missing', 'bytes_in', 'bytes_out', 'seconds'] as $name) {
                $totals[$name] += $counts[$name];
            }
            if ($counts['status'] !== 'ok') {
                $totals['status'] = 'stopped';
                $totals['reason'] = (string) ($counts['reason'] ?? '');
                break;
            }
            if ($progress !== null) {
                $progress($totals);
            }
            if ($counts['done'] + $counts['skipped'] + $counts['failed'] + $counts['missing'] === 0) {
                break;
            }
        }
        $totals['removed'] = $this->cleaner->clean(self::CLEAN_ROWS);
        $totals['seconds'] = round((float) $totals['seconds'], 2);
        return $totals;
    }

    /**
     * The next rows to convert together: the largest originals first, and a row that failed before alone.
     *
     * @param list<string> $formats
     * @param int $size
     * @return list<array<string, mixed>>
     */
    private function nextList(array $formats, int $size): array
    {
        $list = [];
        foreach ($this->resource->pending($formats, $size) as $row) {
            if ((int) $row['tries'] > 0) {
                return $list === [] ? [$row] : $list;
            }
            $list[] = $row;
        }
        return $list;
    }
}
