<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Storeframe\Rustprism\Api\WorkListInterface;
use Storeframe\Rustprism\Model\Cores;
use Storeframe\Rustprism\Model\PageCacheEmptied;
use Storeframe\Rustprism\Model\ResourceModel\WorkList;

/**
 * The copies in words, for `bin/magento rustprism:status` and `rustprism:convert`: what is switched on,
 * whether copies can be made, the work list in numbers and the last run.
 */
class Report
{
    private const STATES = [WorkListInterface::STATE_NEW, WorkListInterface::STATE_DONE,
        WorkListInterface::STATE_SKIPPED, WorkListInterface::STATE_FAILED, WorkListInterface::STATE_GONE];

    /**
     * @param Settings $settings
     * @param Conditions $conditions
     * @param Cores $cores
     * @param WorkList $resource
     * @param LastConversion $lastConversion
     * @param PageCacheEmptied $pageCacheEmptied
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Conditions $conditions,
        private readonly Cores $cores,
        private readonly WorkList $resource,
        private readonly LastConversion $lastConversion,
        private readonly PageCacheEmptied $pageCacheEmptied
    ) {
    }

    /**
     * Whether making copies is switched on.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return $this->settings->enabled();
    }

    /**
     * Whether making copies is switched on and cannot work.
     *
     * @return bool
     */
    public function failing(): bool
    {
        return $this->settings->enabled() && $this->conditions->problem() !== null;
    }

    /**
     * The lines of the status.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [];
        $enabled = $this->settings->enabled();
        $formats = $this->settings->formats();
        $quality = array_map(
            fn (string $format): string => $format . ' ' . $this->settings->quality($format),
            $formats
        );
        $threads = $this->settings->threads();
        $lines[] = 'compression:   ' . ($enabled ? 'on' : 'off') . ' (' . Settings::XML_PATH_ENABLED . ')'
            . ', formats: ' . ($formats === [] ? 'none' : implode(', ', $formats))
            . ($quality === [] ? '' : ', quality: ' . implode(', ', $quality))
            . ', threads: '
            . ($threads > 0 ? $threads : $this->cores->half() . ' (half of ' . $this->cores->count() . ' cores)');
        $lines[] = $this->conversion();
        $lines[] = 'page output:   ' . ($this->settings->outputEnabled() ? 'on' : 'off') . ' ('
            . Settings::XML_PATH_OUTPUT_ENABLED . ', as set for the default store)'
            . ', pictures seen in pages are added: ' . ($this->settings->queueFromPages() ? 'yes' : 'no');
        foreach ($this->workList() as $n => $line) {
            $lines[] = ($n === 0 ? 'work list:     ' : '               ') . $line;
        }
        $last = $this->lastConversion->read();
        $lines[] = 'last convert:  '
            . ($last === null ? 'none recorded' : $last['time'] . ': ' . $this->summary($last));
        try {
            $emptied = $this->pageCacheEmptied->time();
        } catch (\Throwable $e) {
            $emptied = 0;
        }
        $lines[] = 'page cache:    ' . ($emptied > 0
            ? 'last emptied ' . gmdate('c', $emptied)
            : 'no emptying seen yet: copies whose original changed or is gone stay on disk until one is');
        return $lines;
    }

    /**
     * The status line that says whether copies are made: `OFF`, `READY` or `NOT READY` with the reason.
     *
     * @return string
     */
    public function conversion(): string
    {
        if (!$this->settings->enabled()) {
            return 'conversion:    OFF: no copies are made';
        }
        $problem = $this->conditions->problem();
        return 'conversion:    ' . ($problem === null
            ? 'READY: a background job makes copies every five minutes' : 'NOT READY: ' . $problem);
    }

    /**
     * The result of a run in one line.
     *
     * @param array<string,mixed> $result what Model/Copy/Run answered
     * @return string
     */
    public function summary(array $result): string
    {
        $status = (string) ($result['status'] ?? 'ok');
        if ($status === 'not_ready' || $status === 'locked') {
            return 'nothing done: ' . ($result['reason'] ?? $status);
        }
        $line = sprintf(
            '%d converted (%s of originals as %s of copies), %d skipped, %d failed, %d without an original, '
            . '%d changed originals queued again, %d old copies removed, %.2f s in the program',
            (int) ($result['done'] ?? 0),
            $this->size((int) ($result['bytes_in'] ?? 0)),
            $this->size((int) ($result['bytes_out'] ?? 0)),
            (int) ($result['skipped'] ?? 0),
            (int) ($result['failed'] ?? 0),
            (int) ($result['missing'] ?? 0) + (int) ($result['gone'] ?? 0),
            (int) ($result['changed'] ?? 0),
            (int) ($result['removed'] ?? 0),
            (float) ($result['seconds'] ?? 0)
        );
        if ($status === 'stopped') {
            $line .= '; stopped: ' . ($result['reason'] ?? 'the program could not be used');
        }
        if (!empty($result['left'])) {
            $line .= '; the time was used up with pictures still waiting';
        }
        return $line;
    }

    /**
     * The work list per format: rows per state and what the finished copies save.
     *
     * @return list<string>
     */
    private function workList(): array
    {
        try {
            $totals = $this->resource->totals();
        } catch (\Throwable $e) {
            return ['unavailable: ' . $e->getMessage()];
        }
        $byFormat = [];
        foreach ($totals as $row) {
            $byFormat[(string) $row['format']][(string) $row['state']] = $row;
        }
        if ($byFormat === []) {
            return ['empty'];
        }
        ksort($byFormat);
        $lines = [];
        foreach ($byFormat as $format => $states) {
            $counts = [];
            foreach (self::STATES as $state) {
                $counts[] = (int) ($states[$state]['pictures'] ?? 0) . ' ' . $state;
            }
            $in = (int) ($states[WorkListInterface::STATE_DONE]['bytes_in'] ?? 0);
            $out = (int) ($states[WorkListInterface::STATE_DONE]['bytes_out'] ?? 0);
            $lines[] = $format . ': ' . implode(', ', $counts) . '; ' . $this->size($in) . ' of originals as '
                . $this->size($out) . ' of copies, ' . $this->size(max(0, $in - $out)) . ' saved';
        }
        return $lines;
    }

    /**
     * A number of bytes in megabytes.
     *
     * @param int $bytes
     * @return string
     */
    private function size(int $bytes): string
    {
        return number_format($bytes / 1_000_000, 1, '.', '') . ' MB';
    }
}
