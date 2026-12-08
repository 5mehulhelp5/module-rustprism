<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\Copy;

use Magento\Framework\Lock\LockManagerInterface;
use Storeframe\Rustprism\Model\Clock;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Model\VarFile;

/**
 * One run over the pictures of the media directory, for the cron job and the command alike.
 *
 * Only one run works at a time: a second one finds the lock held and ends. A run walks the media
 * directory and converts, in small lists, every picture that has neither a good copy nor a marker in
 * a wanted format. When its time budget is used up it writes down the picture it stopped behind
 * (`var/rustprism/cursor.json`), and the next run goes on from there. A walk that reaches the end
 * removes that note and then clears the copy folder of what belongs to originals that are gone.
 *
 * The budget is checked before every list, and the program may take what is left of the budget and
 * half a minute for a list. When the program ends badly on a list, its pictures are handed over one
 * at a time, at least one of them whatever the budget and with the program's own limit for one copy
 * (three minutes), so that a picture the program cannot get through costs the others nothing. The
 * same goes for a list of one picture that was stopped because the budget ended: only a picture that
 * had the program's own limit gets a marker for running out of time. A run therefore ends half a
 * minute after its budget as a rule, and three and a half minutes after it at the very latest.
 */
class Run
{
    public const LOCK = 'storeframe_rustprism_convert';
    public const CURSOR_FILE = 'cursor.json';
    public const LAST_RUN_FILE = 'last_run.json';

    /** Copies per list for each thread, and the most a list holds. */
    private const LIST_PER_THREAD = 4;
    private const LIST_MOST = 16;

    /** Seconds the program may run past the budget before it is stopped. */
    private const OVERRUN = 30.0;

    /** Pictures with nothing to do between two looks at the clock. */
    private const LOOK_EVERY = 1000;

    /**
     * Whether the walk at work is the one that makes the quick format alone.
     *
     * @var bool
     */
    private bool $first = false;

    /**
     * Whether the quick format only stands in for the best one (Settings::standIn), for this run.
     *
     * @var bool
     */
    private bool $standIn = false;

    /**
     * @param Settings $settings
     * @param Readiness $readiness
     * @param LockManagerInterface $lockManager
     * @param Walker $walker
     * @param Locator $locator
     * @param Converter $converter
     * @param VarFile $varFile
     * @param Clock $clock
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Readiness $readiness,
        private readonly LockManagerInterface $lockManager,
        private readonly Walker $walker,
        private readonly Locator $locator,
        private readonly Converter $converter,
        private readonly VarFile $varFile,
        private readonly Clock $clock
    ) {
    }

    /**
     * Null when copies can be made; otherwise why not.
     *
     * @return string|null
     */
    public function problem(): ?string
    {
        if (!$this->settings->enabled()) {
            return 'making copies is switched off';
        }
        if ($this->settings->formats() === []) {
            return 'no format is chosen';
        }
        return $this->readiness->storageProblem() ?? $this->readiness->folderProblem()
            ?? $this->readiness->binaryProblem();
    }

    /**
     * Converts what needs it until the walk is through or the budget is used up.
     *
     * `status` is `ok`, `not_ready` (a condition fails; `reason` says which), `locked` (another run is
     * at work) or `stopped` (the program could not be used; `reason` says why). `left` says that the
     * budget ended before the walk did.
     *
     * @param float $budget seconds; 0 for no limit
     * @param list<string>|null $formats the formats to make; null for the configured ones
     * @param string|null $path only this folder or file under the media directory; null for all of it
     * @param callable|null $progress called with the totals so far after every list
     * @return array<string, mixed>
     */
    public function execute(
        float $budget = 0.0,
        ?array $formats = null,
        ?string $path = null,
        ?callable $progress = null
    ): array {
        $problem = $this->problem();
        if ($problem !== null) {
            return ['status' => 'not_ready', 'reason' => $problem];
        }
        if (!$this->lockManager->lock(self::LOCK, 0)) {
            return ['status' => 'locked', 'reason' => 'another run is at work'];
        }
        try {
            try {
                $this->readiness->prepareFolder();
            } catch (\Throwable $e) {
                return ['status' => 'not_ready', 'reason' => 'the folder of the copies cannot be made: '
                    . $e->getMessage()];
            }
            $formats ??= $this->settings->formats();
            $result = $this->work($budget, $formats, $path, $progress);
            $this->varFile->write(self::LAST_RUN_FILE, $result + ['time' => gmdate('c', (int) $this->clock->now()),
                'formats' => $formats, 'path' => $path]);
            return $result;
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }

    /**
     * The last run as it was written down; null when there was none.
     *
     * @return array<string, mixed>|null
     */
    public function last(): ?array
    {
        return $this->varFile->read(self::LAST_RUN_FILE);
    }

    /**
     * The result of a run as one line.
     *
     * @param array $result what execute() answered or last() read
     * @return string
     */
    public function describe(array $result): string
    {
        $status = (string) ($result['status'] ?? '');
        if ($status === 'not_ready' || $status === 'locked') {
            return 'nothing done: ' . ($result['reason'] ?? $status);
        }
        $megabytes = static fn (string $name): string
            => number_format((int) ($result[$name] ?? 0) / 1048576, 1, '.', '') . ' MB';
        $reasons = [];
        foreach ((array) ($result['reasons'] ?? []) as $reason => $number) {
            $reasons[] = $number . ' ' . $reason;
        }
        $line = sprintf(
            '%d pictures seen, %d converted (%s of originals as %s), %d skipped, %d failed%s, '
            . '%d copies of removed originals removed, %.2f s in the program',
            (int) ($result['seen'] ?? 0),
            (int) ($result['done'] ?? 0),
            $megabytes('bytes_in'),
            $megabytes('bytes_out'),
            (int) ($result['skipped'] ?? 0),
            (int) ($result['failed'] ?? 0),
            $reasons === [] ? '' : ' (' . implode(', ', $reasons) . ')',
            (int) ($result['removed'] ?? 0),
            (float) ($result['seconds'] ?? 0)
        );
        if ($status === 'stopped') {
            return $line . '; stopped: ' . ($result['reason'] ?? '');
        }
        if (!empty($result['left'])) {
            return $line . '; the time budget ended, the next run goes on'
                . (isset($result['cursor']) ? ' behind ' . $result['cursor'] : '');
        }
        return $line . '; the walk is through';
    }

    /**
     * The work of a run, under the lock.
     *
     * @param float $budget
     * @param list<string> $formats
     * @param string|null $path
     * @param callable|null $progress
     * @return array<string, mixed>
     */
    private function work(float $budget, array $formats, ?string $path, ?callable $progress): array
    {
        $start = $this->clock->now();
        $deadline = $budget > 0 ? $start + $budget : null;
        $totals = ['status' => 'ok', 'seen' => 0, 'done' => 0, 'skipped' => 0, 'failed' => 0, 'missing' => 0,
            'bytes_in' => 0, 'bytes_out' => 0, 'seconds' => 0.0, 'reasons' => [], 'removed' => 0, 'left' => false];
        $whole = $path === null;
        $this->standIn = $this->settings->standIn();
        $this->first = $whole && $this->begin($formats, $totals);
        $last = $this->pass($path, $this->first ? [Settings::FIRST_FORMAT] : $formats, $deadline, $totals, $progress);
        if ($this->first && $this->through($totals)) {
            $this->readiness->noteFirstPass();
            $this->varFile->delete(self::CURSOR_FILE);
            $this->first = false;
            $totals['seen'] = 0;
            $last = $this->pass($path, $formats, $deadline, $totals, $progress);
        }
        if ($whole && $this->through($totals)) {
            $this->varFile->delete(self::CURSOR_FILE);
            $totals['removed'] = $this->walker->clean();
        } elseif ($whole) {
            $this->keep(true, $last);
            $totals['cursor'] = $last;
        }
        $totals['seconds'] = round((float) $totals['seconds'], 2);
        $totals['took'] = round($this->clock->now() - $start, 2);
        return $totals;
    }

    /**
     * What a run of the whole directory settles before it walks; true for a walk with the quick format alone.
     *
     * Markers left under an older rule are removed once, so that those pictures are tried again from
     * the start of the walk. With several formats the quick one is made alone first: every picture
     * is smaller soon, and the slow format follows picture by picture in the walks after it.
     *
     * @param list<string> $formats
     * @param array $totals `retried` is set when markers were removed
     * @return bool
     */
    private function begin(array $formats, array &$totals): bool
    {
        if (!$this->readiness->markersCurrent()) {
            $totals['retried'] = $this->walker->forget();
            $this->varFile->delete(self::CURSOR_FILE);
            $this->readiness->noteMarkerRule();
        }
        return count($formats) > 1 && in_array(Settings::FIRST_FORMAT, $formats, true)
            && !$this->readiness->firstPassDone();
    }

    /**
     * One walk from where the last one stopped, with the list that is left handed over at its end.
     *
     * @param string|null $path
     * @param list<string> $formats
     * @param float|null $deadline
     * @param array $totals counted up
     * @param callable|null $progress
     * @return string|null the picture the walk has come to
     */
    private function pass(?string $path, array $formats, ?float $deadline, array &$totals, ?callable $progress): ?string
    {
        $list = [];
        $cursor = $path === null ? $this->cursor() : null;
        $last = $this->convertWalk($path, $cursor, $formats, $deadline, $list, $totals, $progress);
        if ($this->through($totals) && $list !== []) {
            $this->flush($list, $deadline, $totals, $progress);
        }
        return $last;
    }

    /**
     * Walks the pictures and converts every full list; answers the picture the walk has come to.
     *
     * The walk ends early when the budget is used up or the program cannot be used; `$totals` then
     * says so. What is in `$list` afterwards has not been handed over.
     *
     * @param string|null $path
     * @param string|null $cursor the picture an earlier run stopped behind
     * @param list<string> $formats
     * @param float|null $deadline
     * @param array $list jobs with `path` and `format`, collected for the next list
     * @param array $totals counted up
     * @param callable|null $progress
     * @return string|null
     */
    private function convertWalk(
        ?string $path,
        ?string $cursor,
        array $formats,
        ?float $deadline,
        array &$list,
        array &$totals,
        ?callable $progress
    ): ?string {
        $size = max(1, min(self::LIST_MOST, self::LIST_PER_THREAD * $this->converter->threads()));
        $last = $cursor;
        $idle = 0;
        foreach ($this->walker->pictures($path, $cursor) as $picture => $stat) {
            $totals['seen']++;
            $jobs = $this->jobs($picture, $formats, $stat['mtime'], $totals);
            if ($jobs === []) {
                $last = $list === [] ? $picture : $last;
                $idle++;
                if ($idle % self::LOOK_EVERY === 0 && $this->over($deadline)) {
                    $totals['left'] = true;
                    break;
                }
                continue;
            }
            array_push($list, ...$jobs);
            if (count($list) >= $size) {
                if (!$this->flush($list, $deadline, $totals, $progress)) {
                    break;
                }
                $last = $picture;
                $this->keep($path === null, $last);
            }
        }
        return $last;
    }

    /**
     * The copies a picture still needs: one job for every format without a good copy or a marker.
     *
     * A picture that has its copy in the best format needs no stand-in: none is made. Pages do not
     * name the one that is there any more (Locator::offered), and it is removed one wait after the
     * best copy was written: by then no page the cache kept names it.
     *
     * @param string $picture
     * @param list<string> $formats
     * @param int $mtime the modification time of the picture
     * @param array $totals `replaced` is counted up
     * @return list<array{path:string, format:string}>
     */
    private function jobs(string $picture, array $formats, int $mtime, array &$totals): array
    {
        $jobs = [];
        $best = $this->standIn ? $this->locator->copyState($picture, Settings::FORMATS[0], $mtime) : null;
        foreach ($formats as $format) {
            if ($format === Settings::FIRST_FORMAT && $this->standIn && $this->standsBack($picture, $best, $totals)) {
                continue;
            }
            $state = $format === Settings::FORMATS[0] && $this->standIn
                ? $best : $this->locator->copyState($picture, $format, $mtime);
            if ($state === null) {
                $jobs[] = ['path' => $picture, 'format' => $format];
            }
        }
        return $jobs;
    }

    /**
     * Whether the quick copy of a picture is left out of this walk, because the best one takes its place.
     *
     * After the first walk a picture without a best copy gets that one alone; the quick one follows
     * only when the best turned out not smaller. A quick copy is removed a wait after the best one.
     *
     * @param string $picture
     * @param array|null $best state of the best copy
     * @param array $totals `replaced` counts the quick copies removed
     * @return bool
     */
    private function standsBack(string $picture, ?array $best, array &$totals): bool
    {
        if ($best === null) {
            return !$this->first;
        }
        if ($best['kind'] !== 'copy') {
            return false;
        }
        if ($best['changed'] <= $this->clock->now() - $this->settings->standInWait()
            && $this->locator->drop($picture, Settings::FIRST_FORMAT)) {
            $totals['replaced'] = ($totals['replaced'] ?? 0) + 1;
        }
        return true;
    }

    /**
     * Whether the run is neither stopped nor out of its budget.
     *
     * @param array $totals
     * @return bool
     */
    private function through(array $totals): bool
    {
        return $totals['status'] === 'ok' && !$totals['left'];
    }

    /**
     * The seconds left of the budget; null without one.
     *
     * @param float|null $deadline the time the budget ends at; null without one
     * @return float|null
     */
    private function left(?float $deadline): ?float
    {
        return $deadline === null ? null : $deadline - $this->clock->now();
    }

    /**
     * Whether the budget is used up.
     *
     * @param float|null $deadline
     * @return bool
     */
    private function over(?float $deadline): bool
    {
        $seconds = $this->left($deadline);
        return $seconds !== null && $seconds <= 0;
    }

    /**
     * Converts the list and empties it; false when the run has to end here.
     *
     * When the budget is used up the list stays as it is.
     *
     * @param array $list jobs with `path` and `format`; emptied when it was worked on
     * @param float|null $deadline the time the budget ends at; null without one
     * @param array $totals counted up
     * @param callable|null $progress
     * @return bool
     */
    private function flush(array &$list, ?float $deadline, array &$totals, ?callable $progress): bool
    {
        $seconds = $this->left($deadline);
        if ($seconds !== null && $seconds <= 0) {
            $totals['left'] = true;
            return false;
        }
        if ($list === []) {
            return true;
        }
        $counts = $this->converter->convert($list, $seconds === null ? null : $seconds + self::OVERRUN);
        $this->add($totals, $counts);
        if ($counts['status'] === 'retry') {
            $counts = $this->oneAtATime($list, $deadline, $totals);
        }
        if ($counts === null) {
            $totals['left'] = true;
            return false;
        }
        $list = [];
        if ($counts['status'] === 'stopped') {
            $totals['status'] = 'stopped';
            $totals['reason'] = (string) ($counts['reason'] ?? '');
            return false;
        }
        if ($progress !== null) {
            $progress($totals);
        }
        return true;
    }

    /**
     * Hands the pictures of a list over one at a time, each with the program's own limit for one copy.
     *
     * The first one is handed over whatever the budget. Answers what the last one handed over gave;
     * null when the budget ended before the list did.
     *
     * @param array $list jobs with `path` and `format`
     * @param float|null $deadline
     * @param array $totals counted up
     * @return array<string, mixed>|null
     */
    private function oneAtATime(array $list, ?float $deadline, array &$totals): ?array
    {
        $counts = null;
        foreach ($list as $n => $job) {
            $over = $this->over($deadline);
            if ($n > 0 && $over) {
                return null;
            }
            $counts = $this->converter->convert([$job]);
            $this->add($totals, $counts);
            if ($counts['status'] === 'stopped') {
                break;
            }
        }
        return $counts;
    }

    /**
     * Adds what one list gave to the totals of the run.
     *
     * @param array $totals
     * @param array $counts
     * @return void
     */
    private function add(array &$totals, array $counts): void
    {
        foreach (['done', 'skipped', 'failed', 'missing', 'bytes_in', 'bytes_out', 'seconds'] as $name) {
            $totals[$name] += $counts[$name];
        }
        foreach ($counts['reasons'] as $reason => $number) {
            $totals['reasons'][$reason] = ($totals['reasons'][$reason] ?? 0) + $number;
        }
    }

    /**
     * The picture an earlier run of the whole directory stopped behind.
     *
     * @return string|null
     */
    private function cursor(): ?string
    {
        $cursor = $this->varFile->read(self::CURSOR_FILE) ?? [];
        $path = $cursor['path'] ?? null;
        // a place of the other kind of walk says nothing about this one
        return is_string($path) && $path !== '' && (bool) ($cursor['first'] ?? false) === $this->first ? $path : null;
    }

    /**
     * Writes down the picture a run of the whole directory has come to.
     *
     * @param bool $whole
     * @param string|null $path
     * @return void
     */
    private function keep(bool $whole, ?string $path): void
    {
        if ($whole && $path !== null) {
            $this->varFile->write(self::CURSOR_FILE, ['path' => $path, 'first' => $this->first]);
        }
    }
}
