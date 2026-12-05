<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Model\ResourceModel\Db\Context;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Model\ResourceModel\WorkList;

/**
 * The statements the work list table is read and written with.
 */
class WorkListTest extends TestCase
{
    /**
     * @var list<array{string, array}> the statements sent to the connection
     */
    private array $sent = [];

    /**
     * @var array<string, mixed> what the connection answers, by method
     */
    private array $answers = [];

    /**
     * @var list<array{string, array}> the calls made on the select
     */
    private array $built = [];

    /**
     * @var WorkList
     */
    private WorkList $resource;

    protected function setUp(): void
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'limit', 'group'] as $method) {
            $select->method($method)->willReturnCallback(function (...$arguments) use ($method, $select) {
                while ($arguments !== [] && end($arguments) === null) {
                    array_pop($arguments);
                }
                $this->built[] = [$method, $arguments];
                return $select;
            });
        }
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        foreach (['fetchAll', 'fetchOne', 'insertOnDuplicate', 'update', 'delete'] as $method) {
            $connection->method($method)->willReturnCallback(function (...$arguments) use ($method) {
                $this->sent[] = [$method, $arguments];
                return $this->answers[$method] ?? ($method === 'fetchAll' ? [] : 0);
            });
        }
        $resources = $this->createStub(ResourceConnection::class);
        $resources->method('getConnection')->willReturn($connection);
        $resources->method('getTableName')->willReturnCallback(static fn (string $name): string => 'pfx_' . $name);
        $context = $this->createStub(Context::class);
        $context->method('getResources')->willReturn($resources);
        $this->resource = new WorkList($context);
    }

    /**
     * @return list<array{string, mixed}> the conditions of the select that was built
     */
    private function conditions(): array
    {
        return array_values(array_map(
            static fn (array $call): array => $call[1],
            array_filter($this->built, static fn (array $call): bool => $call[0] === 'where')
        ));
    }

    public function testStatesAreOneQueryByHashAndFormat(): void
    {
        $this->answers['fetchAll'] = [['path_hash' => 'h1']];

        $this->assertSame([['path_hash' => 'h1']], $this->resource->states(['h1', 'h2'], ['avif', 'webp']));
        $this->assertSame(
            ['from', ['pfx_storeframe_rustprism_copy', ['path_hash', 'path', 'format', 'state']]],
            $this->built[0]
        );
        $this->assertSame([['path_hash IN (?)', ['h1', 'h2']], ['format IN (?)', ['avif', 'webp']]], $this->conditions());
    }

    public function testNothingIsAskedForNothing(): void
    {
        $this->assertSame([], $this->resource->states([], ['webp']));
        $this->assertSame([], $this->resource->states(['h'], []));
        $this->assertSame([], $this->resource->pending([], 5));
        $this->assertSame([], $this->resource->checkedBefore([], 5, 5));
        $this->assertSame(0, $this->resource->insert([]));
        $this->assertSame(0, $this->resource->change([], ['state' => 'done']));
        $this->assertSame(0, $this->resource->change([1], []));
        $this->assertSame(0, $this->resource->remove([]));
        $this->assertSame([], $this->sent);
    }

    public function testRowsAreAddedInOneStatementThatLeavesExistingRowsAlone(): void
    {
        $rows = [['path_hash' => 'h1', 'path' => 'a.jpg', 'format' => 'webp']];
        $this->answers['insertOnDuplicate'] = 1;

        $this->assertSame(1, $this->resource->insert($rows));
        $this->assertSame([['insertOnDuplicate', ['pfx_storeframe_rustprism_copy', $rows, ['path_hash']]]], $this->sent);
    }

    public function testPendingRowsAreMeasuredNewOnesTheLargestOriginalFirst(): void
    {
        $this->resource->pending(['webp'], 8);

        $this->assertSame(
            [['state = ?', 'new'], ['source_size > ?', 0], ['format IN (?)', ['webp']]],
            $this->conditions()
        );
        $this->assertContains(['order', [['source_size DESC', 'copy_id ASC']]], $this->built);
        $this->assertContains(['limit', [8]], $this->built);
    }

    public function testUnmeasuredRowsAreNewOnesWithoutASize(): void
    {
        $this->resource->unmeasured(0);

        $this->assertSame([['state = ?', 'new'], ['source_size = ?', 0]], $this->conditions());
        $this->assertContains(['limit', [1]], $this->built);
    }

    public function testRowsToLookAtAgainAreTheOnesLookedAtLongestAgo(): void
    {
        $this->resource->checkedBefore(['done', 'skipped'], 1000, 50);

        $this->assertSame([['state IN (?)', ['done', 'skipped']], ['checked_at < ?', 1000]], $this->conditions());
        $this->assertContains(['order', [['checked_at ASC', 'copy_id ASC']]], $this->built);
    }

    public function testStaleCopiesAreTheOnesMarkedUntilATime(): void
    {
        $this->resource->staleUntil(900, 10);

        $this->assertSame([['copy_stale_at > ?', 0], ['copy_stale_at <= ?', 900]], $this->conditions());
    }

    public function testRowsAreChangedAndRemovedById(): void
    {
        $this->answers = ['update' => 2, 'delete' => 1];

        $this->assertSame(2, $this->resource->change([3, 4], ['state' => 'done']));
        $this->assertSame(1, $this->resource->remove([5]));
        $this->assertSame([
            ['update', ['pfx_storeframe_rustprism_copy', ['state' => 'done'], ['copy_id IN (?)' => [3, 4]]]],
            ['delete', ['pfx_storeframe_rustprism_copy', ['copy_id IN (?)' => [5]]]],
        ], $this->sent);
    }

    public function testRowsAreCountedAndSummedPerFormatAndState(): void
    {
        $this->answers = ['fetchOne' => '42', 'fetchAll' => [['format' => 'webp', 'state' => 'done']]];

        $this->assertSame(42, $this->resource->countRows());
        $this->assertSame([['format' => 'webp', 'state' => 'done']], $this->resource->totals());
        $this->assertContains(['group', [['format', 'state']]], $this->built);
    }

    public function testEveryColumnTheCodeUsesIsInTheSchema(): void
    {
        $schema = simplexml_load_file(dirname(__DIR__, 4) . '/etc/db_schema.xml');
        $table = $schema->table[0];
        $columns = array_map(static fn ($c): string => (string) $c['name'], $table->xpath('column'));
        $whitelist = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/etc/db_schema_whitelist.json'), true);

        $this->assertSame(WorkList::TABLE, (string) $table['name']);
        $used = (new \ReflectionClassConstant(WorkList::class, 'COLUMNS'))->getValue();
        $this->assertSame([], array_diff([...$used, 'path_hash'], $columns));
        $this->assertSame($columns, array_keys($whitelist[WorkList::TABLE]['column']));
        $unique = $table->xpath('constraint[@xsi:type="unique"]')[0];
        $this->assertSame(['path_hash', 'format'], array_map(static fn ($c): string => (string) $c['name'], $unique->xpath('column')));
        $names = array_map(static fn ($e): string => (string) $e['referenceId'], $table->xpath('constraint|index'));
        $this->assertEqualsCanonicalizing(
            $names,
            [...array_keys($whitelist[WorkList::TABLE]['constraint']), ...array_keys($whitelist[WorkList::TABLE]['index'])]
        );
    }
}
