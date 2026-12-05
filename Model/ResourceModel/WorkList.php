<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * The table of the work list: one row per media picture and copy format.
 *
 * Plain storage. What a state means and when it changes is decided by the callers.
 */
class WorkList extends AbstractDb
{
    public const TABLE = 'storeframe_rustprism_copy';

    private const COLUMNS = ['copy_id', 'path', 'format', 'state', 'reason', 'tries', 'source_size', 'source_mtime',
        'bytes_in', 'bytes_out', 'checked_at', 'copy_stale_at'];

    /**
     * @inheritdoc
     */
    protected function _construct(): void
    {
        $this->_init(self::TABLE, 'copy_id');
    }

    /**
     * The rows of pictures by the hashes of their paths, in one query.
     *
     * @param list<string> $hashes
     * @param list<string> $formats
     * @return list<array{path_hash:string, path:string, format:string, state:string}>
     */
    public function states(array $hashes, array $formats): array
    {
        if ($hashes === [] || $formats === []) {
            return [];
        }
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable(), ['path_hash', 'path', 'format', 'state'])
            ->where('path_hash IN (?)', $hashes)
            ->where('format IN (?)', $formats);
        return $connection->fetchAll($select);
    }

    /**
     * Adds rows in one statement; a picture and format that has a row keeps it as it is.
     *
     * @param list<array{path_hash:string, path:string, format:string}> $rows
     * @return int rows added
     */
    public function insert(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        return (int) $this->getConnection()->insertOnDuplicate($this->getMainTable(), $rows, ['path_hash']);
    }

    /**
     * How many rows there are.
     *
     * @return int
     */
    public function countRows(): int
    {
        $connection = $this->getConnection();
        $select = $connection->select()->from($this->getMainTable(), ['rows' => new \Zend_Db_Expr('COUNT(*)')]);
        return (int) $connection->fetchOne($select);
    }

    /**
     * New rows whose original has not been looked at yet.
     *
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    public function unmeasured(int $limit): array
    {
        return $this->fetch(['state = ?' => 'new', 'source_size = ?' => 0], 'copy_id ASC', $limit);
    }

    /**
     * New rows whose original has been looked at, the largest original first.
     *
     * @param list<string> $formats
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    public function pending(array $formats, int $limit): array
    {
        if ($formats === []) {
            return [];
        }
        return $this->fetch(
            ['state = ?' => 'new', 'source_size > ?' => 0, 'format IN (?)' => $formats],
            ['source_size DESC', 'copy_id ASC'],
            $limit
        );
    }

    /**
     * Rows in one of the states whose original was last looked at before a time, the longest ago first.
     *
     * @param list<string> $states
     * @param int $before unix time
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    public function checkedBefore(array $states, int $before, int $limit): array
    {
        if ($states === []) {
            return [];
        }
        return $this->fetch(
            ['state IN (?)' => $states, 'checked_at < ?' => $before],
            ['checked_at ASC', 'copy_id ASC'],
            $limit
        );
    }

    /**
     * Rows with a copy file that pages stopped naming at or before a time.
     *
     * @param int $until unix time
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    public function staleUntil(int $until, int $limit): array
    {
        return $this->fetch(['copy_stale_at > ?' => 0, 'copy_stale_at <= ?' => $until], 'copy_id ASC', $limit);
    }

    /**
     * Sets columns of rows.
     *
     * @param list<int> $ids
     * @param array<string, mixed> $values
     * @return int
     */
    public function change(array $ids, array $values): int
    {
        if ($ids === [] || $values === []) {
            return 0;
        }
        return (int) $this->getConnection()->update($this->getMainTable(), $values, ['copy_id IN (?)' => $ids]);
    }

    /**
     * Removes rows.
     *
     * @param list<int> $ids
     * @return int
     */
    public function remove(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        return (int) $this->getConnection()->delete($this->getMainTable(), ['copy_id IN (?)' => $ids]);
    }

    /**
     * Counts and byte sums per format and state.
     *
     * @return list<array{format:string, state:string, pictures:string, bytes_in:string, bytes_out:string}>
     */
    public function totals(): array
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable(), [
                'format',
                'state',
                'pictures' => new \Zend_Db_Expr('COUNT(*)'),
                'bytes_in' => new \Zend_Db_Expr('SUM(bytes_in)'),
                'bytes_out' => new \Zend_Db_Expr('SUM(bytes_out)'),
            ])
            ->group(['format', 'state']);
        return $connection->fetchAll($select);
    }

    /**
     * Rows by conditions.
     *
     * @param array<string, mixed> $where
     * @param string|list<string> $order
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    private function fetch(array $where, string|array $order, int $limit): array
    {
        $connection = $this->getConnection();
        $select = $connection->select()->from($this->getMainTable(), self::COLUMNS);
        foreach ($where as $condition => $value) {
            $select->where($condition, $value);
        }
        $select->order($order)->limit(max(1, $limit));
        return $connection->fetchAll($select);
    }
}
