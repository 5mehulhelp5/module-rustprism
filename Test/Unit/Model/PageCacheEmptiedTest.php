<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Model;

use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Storeframe\Rustprism\Model\PageCacheEmptied;
use Storeframe\Rustprism\Observer\NotePageCacheEmptied;
use Storeframe\Rustprism\Test\Unit\Fixture\FixedClock;
use Storeframe\Rustprism\Test\Unit\Fixture\MemoryFlags;

/**
 * Remembering when the whole page cache was emptied, and the observer that notes it.
 */
class PageCacheEmptiedTest extends TestCase
{
    public function testNothingWasSeenAtFirst(): void
    {
        $this->assertSame(0, (new PageCacheEmptied(new MemoryFlags(), new FixedClock()))->time());
    }

    public function testTheTimeOfANoteIsKept(): void
    {
        $flags = new MemoryFlags();
        $clock = new FixedClock(1_234_567.8);
        (new PageCacheEmptied($flags, $clock))->note();

        $this->assertSame(1_234_567, (new PageCacheEmptied($flags, $clock))->time());
        $this->assertSame(['storeframe_rustprism_page_cache_emptied' => 1_234_567], $flags->flags);
    }

    public function testAValueThatIsNoTimeCountsAsNone(): void
    {
        $flags = new MemoryFlags();
        $flags->flags['storeframe_rustprism_page_cache_emptied'] = ['broken'];

        $this->assertSame(0, (new PageCacheEmptied($flags, new FixedClock()))->time());
    }

    public function testTheObserverNotesTheMoment(): void
    {
        $flags = new MemoryFlags();
        $observer = new NotePageCacheEmptied(new PageCacheEmptied($flags, new FixedClock(77.0)), $this->logger());

        $observer->execute(new Observer());

        $this->assertSame(77, $flags->flags['storeframe_rustprism_page_cache_emptied']);
    }

    public function testEmptyingTheCacheNeverFailsBecauseOfTheNote(): void
    {
        $flags = new MemoryFlags();
        $flags->failure = new \RuntimeException('no database');
        $logger = $this->logger();

        (new NotePageCacheEmptied(new PageCacheEmptied($flags, new FixedClock()), $logger))->execute(new Observer());

        $this->assertCount(1, $logger->lines);
        $this->assertStringContainsString('no database', $logger->lines[0]);
    }

    public function testTheObserverListensWhereTheFrameworkEmptiesEveryPage(): void
    {
        $events = simplexml_load_file(dirname(__DIR__, 3) . '/etc/events.xml');
        $names = [];
        foreach ($events->event as $event) {
            $names[] = (string) $event['name'];
            $this->assertSame(NotePageCacheEmptied::class, (string) $event->observer['instance']);
        }

        $this->assertSame(['adminhtml_cache_flush_system', 'adminhtml_cache_flush_all'], $names);
    }

    private function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /**
             * @var list<string>
             */
            public array $lines = [];

            /**
             * @inheritdoc
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $level . ': ' . $message;
            }
        };
    }
}
