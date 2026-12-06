<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\Cores;

/**
 * Asks the program for a few copies and leaves on disk what came of each.
 *
 * A copy that was written gets the modification time of its original, which is what makes it good
 * (Model/Copy/Locator). When the copy would not be at least ten percent smaller, the program does not
 * convert this kind of picture, or the conversion failed, an empty file is left at the copy's path:
 * the marker that this original was tried. A copy that could not be written (a full disk, a folder
 * that may not be written to) says nothing about the picture: it leaves no marker and is tried again
 * by the next run. The program writes a copy under a temporary name and
 * renames it, so a copy that pages name is replaced in one step and never half written.
 *
 * Nothing is left on disk when the program could not be used at all, or when it ended badly on a list
 * of several pictures: the caller then hands the pictures over one at a time, and a picture the
 * program cannot get through alone gets its marker. A single picture that was stopped only because
 * the caller's time ran out, before the time one copy may take, gets no marker either: a marker says
 * something about the picture, and that stop says nothing about it. The caller hands it over again
 * with the program's own limit.
 */
class Converter
{
    /**
     * @param Binary $binary
     * @param Locator $locator
     * @param Cores $cores
     */
    public function __construct(
        private readonly Binary $binary,
        private readonly Locator $locator,
        private readonly Cores $cores
    ) {
    }

    /**
     * The threads the program gets: half the processor cores.
     *
     * @return int
     */
    public function threads(): int
    {
        return $this->cores->half();
    }

    /**
     * Makes the copies of a list in one run of the program.
     *
     * `status` is `ok`; `stopped`, with a `reason`, when the program could not be started or refused
     * the whole list (nothing was tried, and trying more now makes no sense); or `retry` when nothing
     * was decided and no marker is left: the program ended badly on a list of several pictures, or
     * was stopped on a single picture at a limit of the caller that is shorter than the time one copy
     * may take. `reasons` counts why pictures got a marker.
     *
     * @param array $jobs each with `path` and `format`
     * @param float|null $limit seconds the program may take; null for its own limit
     * @return array{status:string, reason?:string, done:int, skipped:int, failed:int, missing:int,
     *     bytes_in:int, bytes_out:int, seconds:float, reasons:array<string, int>}
     */
    public function convert(array $jobs, ?float $limit = null): array
    {
        $counts = ['status' => 'ok', 'done' => 0, 'skipped' => 0, 'failed' => 0, 'missing' => 0,
            'bytes_in' => 0, 'bytes_out' => 0, 'seconds' => 0.0, 'reasons' => []];
        [$list, $asked] = $this->jobList($jobs, $counts);
        if ($list === []) {
            return $counts;
        }
        $answer = $this->binary->convert($list, $this->threads(), $limit, true);
        $counts['seconds'] = (float) $answer['seconds'];
        $refusal = $this->refusal($answer);
        if ($refusal !== null) {
            $counts['status'] = 'stopped';
            $counts['reason'] = $refusal;
            return $counts;
        }
        $results = $answer['exit'] === 0 ? $this->results((string) $answer['stdout'], $list) : null;
        if ($results === null && $this->undecided($answer, count($asked), $limit)) {
            $counts['status'] = 'retry';
            return $counts;
        }
        foreach ($asked as $n => $job) {
            $result = $results[$n] ?? ['status' => 'failed',
                'reason' => $answer['exit'] === 0 ? 'answer_unreadable' : 'program_stopped'];
            $this->record($counts, $job, $result);
        }
        return $counts;
    }

    /**
     * The program's job list for the pictures that are there and whose copy folder could be made.
     *
     * @param array $jobs each with `path` and `format`
     * @param array<string,mixed> $counts counted up for the pictures that are left out
     * @return array{0:list<array<string,mixed>>, 1:list<array<string,mixed>>} the program's jobs, and
     *     the jobs they were made from with the `mtime` of their original
     */
    private function jobList(array $jobs, array &$counts): array
    {
        $list = [];
        $asked = [];
        foreach ($jobs as $job) {
            $source = $this->locator->source($job['path']);
            if ($source === null) {
                $counts['missing']++;
                continue;
            }
            $job['mtime'] = $source['mtime'];
            try {
                $target = $this->locator->prepare($job['path'], $job['format']);
            } catch (\Throwable $e) {
                $this->note($counts, 'failed', 'copy_folder');
                continue;
            }
            $list[] = [
                'source' => $source['file'],
                'target' => $target,
                'format' => $job['format'],
                'quality' => Settings::QUALITY[$job['format']],
                'min_saving_percent' => Settings::MIN_SAVING_PERCENT,
            ];
            $asked[] = $job;
        }
        return [$list, $asked];
    }

    /**
     * Why no more lists make sense after this answer; null when the program was started and took the list.
     *
     * @param array<string,mixed> $answer what the binary answered
     * @return string|null
     */
    private function refusal(array $answer): ?string
    {
        if ($answer['started'] && $answer['exit'] !== 2) {
            return null;
        }
        $why = trim((string) $answer['stderr']);
        return $answer['started'] ? 'the program refused the job list: ' . $why : $why;
    }

    /**
     * Whether a list whose answer cannot be used decides nothing about its pictures.
     *
     * A bad ending on several pictures does not say which one caused it. A single picture stopped at
     * a limit shorter than the time one copy may take was stopped by the caller's clock, not by what
     * the picture is; stopped after that time, it is a picture the program cannot get through.
     *
     * @param array<string,mixed> $answer what the binary answered
     * @param int $pictures how many the list held
     * @param float|null $limit the caller's limit
     * @return bool
     */
    private function undecided(array $answer, int $pictures, ?float $limit): bool
    {
        if ($pictures > 1) {
            return true;
        }
        return $answer['timed_out'] && $limit !== null && $limit < $this->binary->convertLimit(1);
    }

    /**
     * The program's results when there is exactly one for every job, in order; null otherwise.
     *
     * @param string $stdout
     * @param list<array<string,mixed>> $list
     * @return list<array<string, mixed>>|null
     */
    private function results(string $stdout, array $list): ?array
    {
        $answer = json_decode($stdout, true);
        $results = is_array($answer) ? ($answer['results'] ?? null) : null;
        if (!is_array($results) || !array_is_list($results) || count($results) !== count($list)) {
            return null;
        }
        foreach ($results as $n => $result) {
            if (!is_array($result) || ($result['target'] ?? null) !== $list[$n]['target']
                || !is_string($result['status'] ?? null)) {
                return null;
            }
        }
        return $results;
    }

    /**
     * Leaves on disk what the program answered for one picture, and counts it.
     *
     * @param array<string,mixed> $counts
     * @param array{path:string,format:string,mtime:int} $job
     * @param array<string,mixed> $result
     * @return void
     */
    private function record(array &$counts, array $job, array $result): void
    {
        $status = (string) $result['status'];
        if ($status === 'failed' && str_starts_with((string) ($result['reason'] ?? ''), 'write:')) {
            $this->note($counts, 'failed', 'write');
            return;
        }
        try {
            if ($status === 'ok' && $this->locator->seal($job['path'], $job['format'], $job['mtime'])) {
                $counts['done']++;
                $counts['bytes_in'] += (int) ($result['bytes_in'] ?? 0);
                $counts['bytes_out'] += (int) ($result['bytes_out'] ?? 0);
                return;
            }
            $this->locator->mark($job['path'], $job['format'], $job['mtime']);
        } catch (\Throwable $e) {
            $this->note($counts, 'failed', 'copy_folder');
            return;
        }
        if ($status === 'not_smaller') {
            $this->note($counts, 'skipped', 'not_smaller');
        } elseif ($status === 'refused') {
            $this->note($counts, 'skipped', (string) ($result['reason'] ?? '') ?: 'refused');
        } else {
            $this->note($counts, 'failed', $status === 'ok' ? 'copy_missing' : 'failed');
        }
    }

    /**
     * Counts a picture without a copy, with the reason.
     *
     * @param array<string,mixed> $counts
     * @param string $outcome `skipped` or `failed`
     * @param string $reason
     * @return void
     */
    private function note(array &$counts, string $outcome, string $reason): void
    {
        $counts[$outcome]++;
        $reason = substr($reason, 0, 64);
        $counts['reasons'][$reason] = ($counts['reasons'][$reason] ?? 0) + 1;
    }
}
