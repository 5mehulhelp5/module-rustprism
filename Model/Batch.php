<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

use Magento\Framework\Image\Factory as ImageFactory;
use Psr\Log\LoggerInterface;
use Storeframe\Rustprism\Model\Image\Adapter;

/**
 * The pictures recorded for the rustprism program, and what happens to them.
 *
 * Plugin/FlushBatch opens the batch around the resize service; only then does the image factory hand
 * out recording images, so nothing is recorded that nobody will flush. A flush makes the target
 * folders the way the framework's adapters do, runs the program once over everything recorded, gives
 * each file it made the mode a PHP-made file has, and calls the image adapter's save() for it so the
 * save plugins of other modules run. A picture the program refused, failed on or left without a file,
 * and every picture when the program's answer cannot be used, is drawn by a real image of the
 * framework with the recorded calls, in the recorded order. As in the resize service, the first error
 * of an original ends the framework's drawing for that original; the error is returned, not thrown.
 *
 * Whatever the module's own steps throw (running the program, reading its answer) is caught and the
 * framework draws. What the framework's own drawing or another module's save hook throws is not
 * touched: an exception is returned for its original as the resize service would report it, and
 * anything else passes through as it would from the framework.
 */
class Batch
{
    /** The most threads the program gets for a web request. */
    private const REQUEST_THREADS = 4;

    /**
     * @var array<int, array{original:int, source:string, target:string, width:int, height:int,
     *     adapter:Adapter, calls:array<int, array{0:string, 1:array}>}>
     */
    private array $jobs = [];

    /**
     * @var array<string, true> the targets recorded
     */
    private array $targets = [];

    /**
     * @var int the number of the original being recorded
     */
    private int $original = 0;

    /**
     * @var int jobs recorded for that original
     */
    private int $inOriginal = 0;

    /**
     * @var int open scopes
     */
    private int $scopes = 0;

    /**
     * @var bool
     */
    private readonly bool $request;

    /**
     * @param Binary $binary
     * @param ImageFactory $imageFactory the framework's factory, for the pictures the program does not draw
     * @param LoggerInterface $logger
     * @param SourceLimit $sourceLimit
     * @param bool|null $request whether a web request waits for the pictures; null asks PHP
     */
    public function __construct(
        private readonly Binary $binary,
        private readonly ImageFactory $imageFactory,
        private readonly LoggerInterface $logger,
        private readonly SourceLimit $sourceLimit,
        ?bool $request = null
    ) {
        $this->request = $request ?? PHP_SAPI !== 'cli';
    }

    /**
     * Opens a scope that ends in a flush or a discard.
     *
     * @return void
     */
    public function begin(): void
    {
        $this->scopes++;
    }

    /**
     * Closes a scope.
     *
     * @return void
     */
    public function end(): void
    {
        $this->scopes = max(0, $this->scopes - 1);
    }

    /**
     * Whether a scope is open, so that a recorded job will be flushed or discarded.
     *
     * @return bool
     */
    public function accepts(): bool
    {
        return $this->scopes > 0;
    }

    /**
     * Records one picture: one size of one original.
     *
     * @param string $source the original
     * @param string $target the file to make
     * @param int $width
     * @param int $height
     * @param Adapter $adapter opened on the original, carrying the rules; gets the save call
     * @param array $calls the calls to replay on a real image, each a method name and its arguments
     * @return void
     */
    public function add(
        string $source,
        string $target,
        int $width,
        int $height,
        Adapter $adapter,
        array $calls
    ): void {
        if (isset($this->targets[$target])) {
            return;
        }
        $this->targets[$target] = true;
        $this->inOriginal++;
        $this->jobs[] = [
            'original' => $this->original,
            'source' => $source,
            'target' => $target,
            'width' => $width,
            'height' => $height,
            'adapter' => $adapter,
            'calls' => $calls,
        ];
    }

    /**
     * Closes the original being recorded.
     *
     * @return int|null its number in the result of flush(); null when it recorded nothing
     */
    public function endOriginal(): ?int
    {
        if ($this->inOriginal === 0) {
            return null;
        }
        $this->inOriginal = 0;
        return $this->original++;
    }

    /**
     * Drops everything recorded.
     *
     * @return void
     */
    public function discard(): void
    {
        $this->jobs = [];
        $this->targets = [];
        if ($this->inOriginal > 0) {
            $this->inOriginal = 0;
            $this->original++;
        }
    }

    /**
     * Makes every recorded picture and leaves the batch empty.
     *
     * @return array<int, \Exception> the first error of each original that had one, by original number
     */
    public function flush(): array
    {
        $jobs = $this->jobs;
        $this->discard();
        if (!$jobs) {
            return [];
        }
        try {
            $drawn = $this->draw($jobs);
        } catch (\Throwable $e) {
            // the module's own steps never fail a picture: the framework draws all of them
            $this->warn('the program could not be used, the framework draws: ' . $e->getMessage());
            $drawn = [];
        }
        $failures = [];
        foreach ($jobs as $index => $job) {
            $original = $job['original'];
            try {
                if (isset($drawn[$index])) {
                    $job['adapter']->save($job['target']);
                } elseif (!isset($failures[$original])) {
                    $this->drawWithTheFramework($job);
                }
            } catch (\Exception $e) {
                $failures[$original] ??= $e;
            }
        }
        return $failures;
    }

    /**
     * Logs a warning; a logger that fails is ignored.
     *
     * @param string $message
     * @return void
     */
    private function warn(string $message): void
    {
        try {
            $this->logger->warning('rustprism: ' . $message);
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * Draws one recorded picture with a real image of the framework.
     *
     * @param array $job
     * @return void
     */
    private function drawWithTheFramework(array $job): void
    {
        $image = $this->imageFactory->create($job['source']);
        foreach ($job['calls'] as [$method, $arguments]) {
            $image->$method(...$arguments);
        }
        $image->save($job['target']);
    }

    /**
     * Runs the program over the jobs and says which of them now have their file.
     *
     * @param array $jobs
     * @return array<int, true> by job index
     */
    private function draw(array $jobs): array
    {
        $bySource = [];
        foreach ($jobs as $index => $job) {
            try {
                $job['adapter']->makeFolder($job['target']);
            } catch (\Exception $e) {
                // the framework's drawing reports this folder in its own words
                continue;
            }
            $bySource[$job['source']][$index] = ['target' => $job['target'], 'width' => $job['width'],
                'height' => $job['height']] + $job['adapter']->rules();
        }
        $list = [];
        $order = [];
        foreach ($bySource as $source => $sizes) {
            $list[] = ['source' => (string) $source, 'sizes' => array_values($sizes)];
            array_push($order, ...array_keys($sizes));
        }
        $results = $list ? $this->ask($list, $order, $jobs) : null;
        if ($results === null) {
            return [];
        }
        $drawn = [];
        $mode = 0666 & ~umask();
        clearstatcache();
        // phpcs:disable Magento2.Functions.DiscouragedFunction -- local files the program just made
        foreach ($order as $position => $index) {
            $target = $jobs[$index]['target'];
            if (($results[$position]['status'] ?? '') !== 'ok' || !is_file($target)) {
                continue;
            }
            // the program writes 0664 less the umask; a file PHP writes gets 0666 less the umask
            if ((fileperms($target) & 0777) !== $mode) {
                chmod($target, $mode);
            }
            $drawn[$index] = true;
        }
        // phpcs:enable Magento2.Functions.DiscouragedFunction
        return $drawn;
    }

    /**
     * The threads the program is asked for; 0 lets it use every core.
     *
     * The command line gets every core. A web request gets one thread per size, at most
     * REQUEST_THREADS: many requests for missing pictures can arrive at once, each starts its own
     * program, and each must stay a small load. The program itself never starts more threads than the
     * cores it may use.
     *
     * @param int $sizes
     * @return int
     */
    private function threads(int $sizes): int
    {
        return $this->request ? max(1, min($sizes, self::REQUEST_THREADS)) : 0;
    }

    /**
     * Runs the program and returns its results, one per size in the order asked.
     *
     * @param array $list the program's job list
     * @param int[] $order job index per size, in the order of the list
     * @param array $jobs
     * @return array<int, array<string, mixed>>|null null when the answer cannot be used
     */
    private function ask(array $list, array $order, array $jobs): ?array
    {
        $answer = $this->binary->draw(
            $list,
            $this->threads(count($order)),
            $this->sourceLimit->pixels(),
            $this->request
        );
        $targets = [];
        foreach ($order as $index) {
            $targets[] = $jobs[$index]['target'];
        }
        $results = $answer['exit'] === 0 ? $this->results(json_decode($answer['stdout'], true), $targets) : null;
        if ($results === null) {
            $this->warn(sprintf(
                'the program\'s answer cannot be used (exit %d), the framework draws: %s',
                $answer['exit'],
                substr(trim($answer['stderr']) ?: trim($answer['stdout']), 0, 300)
            ));
        }
        return $results;
    }

    /**
     * The results in an answer of the program; null when the answer cannot be used.
     *
     * It can when it names this module's version and has exactly one result per target, in the order
     * asked.
     *
     * @param mixed $report the decoded answer
     * @param string[] $targets the targets asked for, in order
     * @return array<int, array<string, mixed>>|null
     */
    private function results($report, array $targets): ?array
    {
        $results = is_array($report) ? ($report['results'] ?? null) : null;
        if (!is_array($results) || count($results) !== count($targets)
            || Binary::ACCEPTED_VERSION !== 'rustprism ' . ($report['version'] ?? '')) {
            return null;
        }
        foreach ($targets as $position => $target) {
            $result = $results[$position] ?? null;
            if (!is_array($result) || ($result['target'] ?? null) !== $target) {
                return null;
            }
        }
        return $results;
    }
}
