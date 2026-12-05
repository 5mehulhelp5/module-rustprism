<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Storeframe\Rustprism\Model\ResourceModel\WorkList;

/**
 * The work list table kept in memory, with the queries of the resource model.
 */
class MemoryWorkList extends WorkList
{
    /**
     * @var array<int, array<string, mixed>> rows by id
     */
    public array $rows = [];

    /**
     * @var array<string, int> how often each query ran
     */
    public array $queries = [];

    /**
     * @var \Throwable|null thrown by every query while set
     */
    public ?\Throwable $failure = null;

    /**
     * @var int
     */
    private int $nextId = 1;

    // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod, Magento2.CodeAnalysis.EmptyBlock -- no database
    public function __construct()
    {
    }

    /**
     * Puts a row in the table as it is.
     *
     * @param string $path
     * @param string $format
     * @param array<string, mixed> $values
     * @return int its id
     */
    public function seed(string $path, string $format = 'webp', array $values = []): int
    {
        $id = $this->nextId++;
        $this->rows[$id] = $values + [
            'copy_id' => $id,
            'path_hash' => hash('sha256', $path),
            'path' => $path,
            'format' => $format,
            'state' => 'new',
            'reason' => null,
            'tries' => 0,
            'source_size' => 0,
            'source_mtime' => 0,
            'bytes_in' => 0,
            'bytes_out' => 0,
            'checked_at' => 0,
            'copy_stale_at' => 0,
        ];
        return $id;
    }

    /**
     * The row of a picture and format; null when there is none.
     *
     * @param string $path
     * @param string $format
     * @return array<string, mixed>|null
     */
    public function row(string $path, string $format = 'webp'): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['path'] === $path && $row['format'] === $format) {
                return $row;
            }
        }
        return null;
    }

    /**
     * @inheritdoc
     */
    public function states(array $hashes, array $formats): array
    {
        $this->ran('states');
        $found = [];
        foreach ($this->rows as $row) {
            if (in_array($row['path_hash'], $hashes, true) && in_array($row['format'], $formats, true)) {
                $found[] = array_intersect_key($row, array_flip(['path_hash', 'path', 'format', 'state']));
            }
        }
        return $found;
    }

    /**
     * @inheritdoc
     */
    public function insert(array $rows): int
    {
        $this->ran('insert');
        $added = 0;
        foreach ($rows as $new) {
            foreach ($this->rows as $row) {
                if ($row['path_hash'] === $new['path_hash'] && $row['format'] === $new['format']) {
                    continue 2;
                }
            }
            $this->seed($new['path'], $new['format'], ['path_hash' => $new['path_hash']]);
            $added++;
        }
        return $added;
    }

    /**
     * @inheritdoc
     */
    public function countRows(): int
    {
        $this->ran('countRows');
        return count($this->rows);
    }

    /**
     * @inheritdoc
     */
    public function unmeasured(int $limit): array
    {
        $this->ran('unmeasured');
        return $this->pick(static fn (array $r): bool => $r['state'] === 'new' && $r['source_size'] === 0, null, $limit);
    }

    /**
     * @inheritdoc
     */
    public function pending(array $formats, int $limit): array
    {
        $this->ran('pending');
        return $this->pick(
            static fn (array $r): bool => $r['state'] === 'new' && $r['source_size'] > 0
                && in_array($r['format'], $formats, true),
            static fn (array $a, array $b): int => [$b['source_size'], $a['copy_id']] <=> [$a['source_size'], $b['copy_id']],
            $limit
        );
    }

    /**
     * @inheritdoc
     */
    public function checkedBefore(array $states, int $before, int $limit): array
    {
        $this->ran('checkedBefore');
        return $this->pick(
            static fn (array $r): bool => in_array($r['state'], $states, true) && $r['checked_at'] < $before,
            static fn (array $a, array $b): int => [$a['checked_at'], $a['copy_id']] <=> [$b['checked_at'], $b['copy_id']],
            $limit
        );
    }

    /**
     * @inheritdoc
     */
    public function staleUntil(int $until, int $limit): array
    {
        $this->ran('staleUntil');
        return $this->pick(
            static fn (array $r): bool => $r['copy_stale_at'] > 0 && $r['copy_stale_at'] <= $until,
            null,
            $limit
        );
    }

    /**
     * @inheritdoc
     */
    public function change(array $ids, array $values): int
    {
        $this->ran('change');
        $changed = 0;
        foreach ($ids as $id) {
            if (isset($this->rows[$id])) {
                $this->rows[$id] = $values + $this->rows[$id];
                $changed++;
            }
        }
        return $changed;
    }

    /**
     * @inheritdoc
     */
    public function remove(array $ids): int
    {
        $this->ran('remove');
        $removed = 0;
        foreach ($ids as $id) {
            $removed += isset($this->rows[$id]) ? 1 : 0;
            unset($this->rows[$id]);
        }
        return $removed;
    }

    /**
     * @inheritdoc
     */
    public function totals(): array
    {
        $this->ran('totals');
        $totals = [];
        foreach ($this->rows as $row) {
            $key = $row['format'] . '/' . $row['state'];
            $totals[$key] ??= ['format' => $row['format'], 'state' => $row['state'], 'pictures' => '0',
                'bytes_in' => '0', 'bytes_out' => '0'];
            $totals[$key]['pictures'] = (string) ($totals[$key]['pictures'] + 1);
            $totals[$key]['bytes_in'] = (string) ($totals[$key]['bytes_in'] + $row['bytes_in']);
            $totals[$key]['bytes_out'] = (string) ($totals[$key]['bytes_out'] + $row['bytes_out']);
        }
        return array_values($totals);
    }

    /**
     * Counts a query, and fails it while a failure is set.
     *
     * @param string $query
     * @return void
     */
    private function ran(string $query): void
    {
        $this->queries[$query] = ($this->queries[$query] ?? 0) + 1;
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    /**
     * Rows that match, in an order, up to a number.
     *
     * @param callable $match
     * @param callable|null $order
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    private function pick(callable $match, ?callable $order, int $limit): array
    {
        $rows = array_values(array_filter($this->rows, $match));
        if ($order !== null) {
            usort($rows, $order);
        }
        return array_slice($rows, 0, max(1, $limit));
    }
}
