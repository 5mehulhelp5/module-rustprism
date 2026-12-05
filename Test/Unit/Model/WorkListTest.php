<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Api\WorkListInterface;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\WorkList;
use Storeframe\Rustprism\Test\Unit\Fixture\FixedClock;
use Storeframe\Rustprism\Test\Unit\Fixture\MemoryCache;
use Storeframe\Rustprism\Test\Unit\Fixture\MemoryWorkList;

/**
 * The work list as other code uses it: adding pictures and one read for many.
 */
class WorkListTest extends TestCase
{
    /**
     * @var MemoryWorkList
     */
    private MemoryWorkList $table;

    /**
     * @var FixedClock
     */
    private FixedClock $clock;

    /**
     * @var MemoryCache
     */
    private MemoryCache $cache;

    protected function setUp(): void
    {
        $this->table = new MemoryWorkList();
        $this->clock = new FixedClock();
        $this->cache = new MemoryCache();
    }

    private function list(int $cap = 0, string $formats = 'webp'): WorkList
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnMap([
            [Settings::XML_PATH_ROW_CAP, 'default', null, $cap],
            [Settings::XML_PATH_FORMATS, 'default', null, $formats],
        ]);
        return new WorkList($this->table, new Settings($config), $this->cache, $this->clock);
    }

    public function testItIsTheServiceContract(): void
    {
        $this->assertInstanceOf(WorkListInterface::class, $this->list());
    }

    public function testAPictureIsAddedOncePerConfiguredFormatAsNew(): void
    {
        $list = $this->list(0, 'avif,webp');

        $this->assertSame(4, $list->add(['catalog/product/a.jpg', 'wysiwyg/b.png', 'catalog/product/a.jpg', '']));
        $this->assertSame(0, $list->add(['catalog/product/a.jpg']), 'a picture in the list stays as it is');

        $this->assertCount(4, $this->table->rows);
        $row = $this->table->row('wysiwyg/b.png', 'avif');
        $this->assertSame('new', $row['state']);
        $this->assertSame(hash('sha256', 'wysiwyg/b.png'), $row['path_hash']);
        $this->assertSame(64, strlen(WorkList::hash('wysiwyg/b.png')));
    }

    public function testFormatsCanBeNamedAndUnknownOnesAreIgnored(): void
    {
        $list = $this->list(0, 'webp');

        $this->assertSame(1, $list->add(['a.jpg'], ['avif', 'gif']));
        $this->assertNotNull($this->table->row('a.jpg', 'avif'));
        $this->assertSame(0, $list->add(['b.jpg'], []));
        $this->assertSame(0, $this->list(0, '')->add(['c.jpg']), 'no format is configured');
    }

    public function testManyPicturesAreAddedInFewStatements(): void
    {
        $paths = [];
        for ($n = 0; $n < 1200; $n++) {
            $paths[] = 'catalog/product/' . $n . '.jpg';
        }

        $this->assertSame(1200, $this->list()->add($paths));
        $this->assertSame(3, $this->table->queries['insert']);
    }

    public function testStatesAreReadInOneQueryAndUnknownPicturesAreLeftOut(): void
    {
        $list = $this->list(0, 'avif,webp');
        $this->table->seed('a.jpg', 'webp', ['state' => 'done']);
        $this->table->seed('a.jpg', 'avif', ['state' => 'new']);
        $this->table->seed('b.jpg', 'webp', ['state' => 'skipped']);
        $this->table->seed('c.jpg', 'webp', ['state' => 'done']);

        $states = $list->states(['a.jpg', 'b.jpg', 'unknown.jpg']);

        $this->assertSame(['a.jpg' => ['webp' => 'done', 'avif' => 'new'], 'b.jpg' => ['webp' => 'skipped']], $states);
        $this->assertSame(1, $this->table->queries['states']);
        $this->assertSame(['a.jpg' => ['webp' => 'done']], $list->states(['a.jpg'], ['webp']));
    }

    public function testARowOfAnotherPathWithTheSameKeyIsNotTakenForThePicture(): void
    {
        $this->table->seed('other.jpg', 'webp', ['state' => 'done', 'path_hash' => hash('sha256', 'a.jpg')]);

        $this->assertSame([], $this->list()->states(['a.jpg']));
    }

    public function testNothingIsAddedAboveTheRowLimit(): void
    {
        $list = $this->list(3);

        $this->assertFalse($list->full());
        $this->assertSame(3, $list->add(['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg']));
        $this->assertTrue($list->full());
        $this->assertSame(0, $list->add(['e.jpg']));
        $this->assertCount(3, $this->table->rows);
        $this->assertSame(1, $this->table->queries['countRows'], 'the rows are counted once, then remembered');
    }

    public function testTheRowsAreCountedAgainAfterFiveMinutesWhateverWasAddedMeanwhile(): void
    {
        $list = $this->list(10);
        $list->add(['a.jpg']);
        $this->clock->time += 200;
        $list->add(['b.jpg']);
        $this->table->seed('by-another-process.jpg');
        $this->clock->time += 200;

        $list->add(['c.jpg']);

        $this->assertSame(2, $this->table->queries['countRows']);
        $this->assertSame('4:' . (int) $this->clock->time, $this->cache->entries['storeframe_rustprism_rows']);
    }

    public function testWithoutALimitTheRowsAreNeverCounted(): void
    {
        $list = $this->list(0);
        $list->add(['a.jpg']);

        $this->assertFalse($list->full());
        $this->assertArrayNotHasKey('countRows', $this->table->queries);
    }
}
