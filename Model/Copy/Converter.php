<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Storeframe\Rustprism\Api\WorkListInterface;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\Clock;
use Storeframe\Rustprism\Model\Cores;
use Storeframe\Rustprism\Model\ResourceModel\WorkList;

/**
 * Asks the program for the copies of a few rows of the work list and writes down what came of each.
 *
 * A row is `done` when its copy was written, `skipped` when the copy would not be at least ten percent
 * smaller or the program does not convert this kind of picture (with the reason; only another original
 * changes that), and after a failure it stays `new` with one more try until the third, which makes it
 * `failed`. Every row keeps the size and time of the original it was decided for.
 *
 * The program writes a copy under a temporary name and renames it, so a copy that pages name is replaced
 * in one step and never half written. Nothing here removes a copy: an original that is gone only gets
 * its row marked (Model/Copy/Cleaner removes the file when no cached page can name it any more).
 */
class Converter
{
    public const MAX_TRIES = 3;

    /** Refusals that are about the job this class wrote, not about the picture. */
    private const JOB_REFUSALS = ['path_not_absolute', 'unsupported_target_format', 'quality_out_of_range',
        'speed_out_of_range', 'invalid_dimensions', 'min_saving_out_of_range'];

    private const MAX_REASON = 64;

    /**
     * @param Binary $binary
     * @param Locator $locator
     * @param Settings $settings
     * @param WorkList $resource
     * @param Clock $clock
     * @param Cores $cores
     */
    public function __construct(
        private readonly Binary $binary,
        private readonly Locator $locator,
        private readonly Settings $settings,
        private readonly WorkList $resource,
        private readonly Clock $clock,
        private readonly Cores $cores
    ) {
    }

    /**
     * The threads the program gets: the setting, or half the cores.
     *
     * @return int
     */
    public function threads(): int
    {
        return $this->settings->threads() ?: $this->cores->half();
    }

    /**
     * Converts the originals of rows in one run of the program and records every result.
     *
     * `status` is `stopped`, with a `reason`, when the program could not be started or refused the
     * whole list: no row was changed then and trying more rows now makes no sense.
     *
     * @param list<array<string,mixed>> $rows rows of the work list in the state `new`
     * @param float|null $limit seconds the program may take; null for its own limit
     * @return array{status:string, reason?:string, done:int, skipped:int, failed:int, missing:int,
     *     bytes_in:int, bytes_out:int, seconds:float}
     */
    public function convert(array $rows, ?float $limit = null): array
    {
        $counts = ['status' => 'ok', 'done' => 0, 'skipped' => 0, 'failed' => 0, 'missing' => 0,
            'bytes_in' => 0, 'bytes_out' => 0, 'seconds' => 0.0];
        $now = (int) $this->clock->now();
        $jobs = [];
        $asked = [];
        foreach ($rows as $row) {
            $path = (string) $row['path'];
            $format = (string) $row['format'];
            $source = $this->locator->source($path);
            if ($source === null) {
                $this->missing($row, $now);
                $counts['missing']++;
                continue;
            }
            $row['source_size'] = $source['size'];
            $row['source_mtime'] = $source['mtime'];
            try {
                $this->locator->prepare($path);
                $target = $this->locator->copyFile($path, $format);
            } catch (\Throwable $e) {
                $this->fail($row, 'copy_folder', $now);
                $counts['failed']++;
                continue;
            }
            $jobs[] = [
                'source' => $source['file'],
                'target' => $target,
                'format' => $format,
                'quality' => $this->settings->quality($format),
                'min_saving_percent' => Settings::MIN_SAVING_PERCENT,
            ];
            $asked[] = $row;
        }
        if ($jobs === []) {
            return $counts;
        }
        $answer = $this->binary->convert($jobs, $this->threads(), $limit, true);
        $counts['seconds'] = (float) $answer['seconds'];
        if (!$answer['started'] || $answer['exit'] === 2) {
            $why = trim((string) $answer['stderr']);
            $reason = $answer['started'] ? 'the program refused the job list: ' . $why : $why;
            return ['status' => 'stopped', 'reason' => $reason] + $counts;
        }
        $results = $answer['exit'] === 0 ? $this->results((string) $answer['stdout'], $jobs) : null;
        foreach ($asked as $n => $row) {
            $outcome = $results === null
                ? $this->fail($row, $answer['exit'] === 0 ? 'answer_unreadable' : 'program_stopped', $now)
                : $this->record($row, $results[$n], $now);
            $counts[$outcome]++;
            if ($outcome === 'done') {
                $counts['bytes_in'] += (int) ($results[$n]['bytes_in'] ?? 0);
                $counts['bytes_out'] += (int) ($results[$n]['bytes_out'] ?? 0);
            }
        }
        return $counts;
    }

    /**
     * The program's results when there is exactly one for every job, in order; null otherwise.
     *
     * @param string $stdout
     * @param list<array<string,mixed>> $jobs
     * @return list<array<string, mixed>>|null
     */
    private function results(string $stdout, array $jobs): ?array
    {
        $answer = json_decode($stdout, true);
        $results = is_array($answer) ? ($answer['results'] ?? null) : null;
        if (!is_array($results) || !array_is_list($results) || count($results) !== count($jobs)) {
            return null;
        }
        foreach ($results as $n => $result) {
            if (!is_array($result) || ($result['target'] ?? null) !== $jobs[$n]['target']
                || !is_string($result['status'] ?? null)) {
                return null;
            }
        }
        return $results;
    }

    /**
     * Writes one result of the program into its row.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $result
     * @param int $now
     * @return string `done`, `skipped` or `failed`
     */
    private function record(array $row, array $result, int $now): string
    {
        $path = (string) $row['path'];
        $format = (string) $row['format'];
        $reason = (string) ($result['reason'] ?? '');
        $status = (string) $result['status'];
        if ($status === 'ok') {
            if (!$this->locator->hasCopy($path, $format)) {
                return $this->fail($row, 'copy_missing', $now);
            }
            $this->resource->change([(int) $row['copy_id']], [
                'state' => WorkListInterface::STATE_DONE,
                'reason' => null,
                'tries' => 0,
                'bytes_in' => (int) ($result['bytes_in'] ?? 0),
                'bytes_out' => (int) ($result['bytes_out'] ?? 0),
                'copy_stale_at' => 0,
            ] + $this->looked($row, $now));
            return 'done';
        }
        $jobRefused = in_array($reason, self::JOB_REFUSALS, true) || str_starts_with($reason, 'unknown_field:');
        if ($status === 'not_smaller' || ($status === 'refused' && !$jobRefused)) {
            $this->resource->change([(int) $row['copy_id']], [
                'state' => WorkListInterface::STATE_SKIPPED,
                'reason' => $status === 'refused' ? $this->reason($reason, 'refused') : 'not_smaller',
                'tries' => 0,
                'bytes_in' => (int) ($result['bytes_in'] ?? 0),
                'bytes_out' => (int) ($result['bytes_out'] ?? 0),
                'copy_stale_at' => $this->staleSince($row, $now),
            ] + $this->looked($row, $now));
            return 'skipped';
        }
        return $this->fail($row, $this->reason($reason, $status), $now);
    }

    /**
     * Counts a failed try; the third makes the row `failed`.
     *
     * @param array<string,mixed> $row
     * @param string $reason
     * @param int $now
     * @return string `failed`
     */
    private function fail(array $row, string $reason, int $now): string
    {
        $tries = (int) $row['tries'] + 1;
        $last = $tries >= self::MAX_TRIES;
        $this->resource->change([(int) $row['copy_id']], [
            'state' => $last ? WorkListInterface::STATE_FAILED : WorkListInterface::STATE_NEW,
            'reason' => $this->reason($reason, 'failed'),
            'tries' => $tries,
            'copy_stale_at' => $last ? $this->staleSince($row, $now) : (int) $row['copy_stale_at'],
        ] + $this->looked($row, $now));
        return 'failed';
    }

    /**
     * Marks the row of an original that is gone when a copy of it may be on disk, and removes it otherwise.
     *
     * @param array<string,mixed> $row
     * @param int $now
     * @return void
     */
    private function missing(array $row, int $now): void
    {
        $stale = $this->staleSince($row, $now);
        if ($stale === 0) {
            $this->resource->remove([(int) $row['copy_id']]);
            return;
        }
        $this->resource->change([(int) $row['copy_id']], [
            'state' => WorkListInterface::STATE_GONE,
            'copy_stale_at' => $stale,
            'checked_at' => $now,
        ]);
    }

    /**
     * Since when a copy file of the row is on disk that pages no longer name; 0 when there is no file.
     *
     * @param array<string,mixed> $row
     * @param int $now
     * @return int
     */
    private function staleSince(array $row, int $now): int
    {
        if ((int) $row['copy_stale_at'] > 0) {
            return (int) $row['copy_stale_at'];
        }
        try {
            return $this->locator->hasCopy((string) $row['path'], (string) $row['format']) ? $now : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * The columns that say which original a decision was made for.
     *
     * @param array<string,mixed> $row with the original's size and time as they are now
     * @param int $now
     * @return array<string, int>
     */
    private function looked(array $row, int $now): array
    {
        return ['source_size' => (int) $row['source_size'], 'source_mtime' => (int) $row['source_mtime'],
            'checked_at' => $now];
    }

    /**
     * A reason that fits its column.
     *
     * @param string $reason
     * @param string $otherwise
     * @return string
     */
    private function reason(string $reason, string $otherwise): string
    {
        return substr($reason !== '' ? $reason : $otherwise, 0, self::MAX_REASON);
    }
}
