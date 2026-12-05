<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;
use Storeframe\Rustprism\Model\PageCacheEmptied;

/**
 * Notes the moment the whole page cache is emptied.
 *
 * Listens to the two events on which the framework's own observers empty every kept page, in the
 * built-in page cache and in a caching proxy alike: a cache clean that includes the page cache, and a
 * flush of the cache storage. Emptying the cache must never fail because of this note.
 */
class NotePageCacheEmptied implements ObserverInterface
{
    /**
     * @param PageCacheEmptied $pageCacheEmptied
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly PageCacheEmptied $pageCacheEmptied,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritdoc
     */
    public function execute(Observer $observer): void
    {
        try {
            $this->pageCacheEmptied->note();
        } catch (\Throwable $e) {
            $this->logger->warning('Rustprism: the emptying of the page cache could not be noted: ' . $e->getMessage());
        }
    }
}
