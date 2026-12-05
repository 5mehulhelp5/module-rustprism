<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

use Magento\Framework\App\CacheInterface;
use Storeframe\Rustprism\Api\WorkListInterface;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\ResourceModel\WorkList as Resource;

/**
 * The work list as other code uses it: which pictures have a finished copy, and adding pictures.
 *
 * A row is found by the SHA-256 of the picture's path and its format. The number of rows is counted at
 * most every five minutes and remembered in the cache with what this code added since, so the limit
 * is held within what other processes add in between.
 */
class WorkList implements WorkListInterface
{
    private const COUNT_CACHE_ID = 'storeframe_rustprism_rows';
    private const COUNT_LIFETIME = 300;

    /** Rows per insert statement. */
    private const CHUNK = 500;

    /**
     * @param Resource $resource
     * @param Settings $settings
     * @param CacheInterface $cache
     * @param Clock $clock
     */
    public function __construct(
        private readonly Resource $resource,
        private readonly Settings $settings,
        private readonly CacheInterface $cache,
        private readonly Clock $clock
    ) {
    }

    /**
     * The key of a path in the table.
     *
     * @param string $path
     * @return string
     */
    public static function hash(string $path): string
    {
        return hash('sha256', $path);
    }

    /**
     * @inheritdoc
     */
    public function add(array $paths, ?array $formats = null): int
    {
        $formats = $this->known($formats);
        $paths = array_values(array_unique(array_filter(array_map('strval', $paths), static fn (string $p): bool => $p !== '')));
        if ($paths === [] || $formats === []) {
            return 0;
        }
        $room = $this->room();
        $rows = [];
        foreach ($paths as $path) {
            foreach ($formats as $format) {
                if ($room !== null && count($rows) >= $room) {
                    break 2;
                }
                $rows[] = ['path_hash' => self::hash($path), 'path' => $path, 'format' => $format];
            }
        }
        $added = 0;
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $added += $this->resource->insert($chunk);
        }
        if ($added > 0 && $room !== null) {
            [$count, $time] = $this->counted();
            $this->remember($count + $added, $time);
        }
        return $added;
    }

    /**
     * @inheritdoc
     */
    public function states(array $paths, ?array $formats = null): array
    {
        $formats = $this->known($formats);
        $byHash = [];
        foreach ($paths as $path) {
            $byHash[self::hash((string) $path)] = (string) $path;
        }
        $states = [];
        foreach ($this->resource->states(array_map('strval', array_keys($byHash)), $formats) as $row) {
            $path = $byHash[$row['path_hash']] ?? null;
            if ($path !== null && $path === $row['path']) {
                $states[$path][(string) $row['format']] = (string) $row['state'];
            }
        }
        return $states;
    }

    /**
     * Whether the list holds as many rows as it may.
     *
     * @return bool
     */
    public function full(): bool
    {
        return $this->room() === 0;
    }

    /**
     * How many rows may still be added; null without a limit.
     *
     * @return int|null
     */
    private function room(): ?int
    {
        $cap = $this->settings->rowCap();
        return $cap === 0 ? null : max(0, $cap - $this->counted()[0]);
    }

    /**
     * The number of rows and when they were counted; counted again when that is too long ago.
     *
     * Rows added since are in the number, so the count is not pushed into the future by adding.
     *
     * @return array{int, int}
     */
    private function counted(): array
    {
        $now = (int) $this->clock->now();
        $kept = $this->cache->load(self::COUNT_CACHE_ID);
        if (is_string($kept) && preg_match('/^(\d+):(\d+)$/', $kept, $m) && $now - (int) $m[2] < self::COUNT_LIFETIME
            && (int) $m[2] <= $now) {
            return [(int) $m[1], (int) $m[2]];
        }
        $count = $this->resource->countRows();
        $this->remember($count, $now);
        return [$count, $now];
    }

    /**
     * Keeps a number of rows and the time of its count.
     *
     * @param int $count
     * @param int $time
     * @return void
     */
    private function remember(int $count, int $time): void
    {
        $this->cache->save($count . ':' . $time, self::COUNT_CACHE_ID, [], self::COUNT_LIFETIME);
    }

    /**
     * The formats asked for that exist; the configured ones for null.
     *
     * @param string[]|null $formats
     * @return list<string>
     */
    private function known(?array $formats): array
    {
        if ($formats === null) {
            return $this->settings->formats();
        }
        return array_values(array_intersect(Settings::FORMATS, array_map('strval', $formats)));
    }
}
