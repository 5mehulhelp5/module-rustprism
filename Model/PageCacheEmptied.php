<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

use Magento\Framework\FlagManager;

/**
 * When the whole page cache was last emptied, as far as this module saw it.
 *
 * Pages kept by the page cache may name a copy. After the whole cache was emptied no kept page is older
 * than that moment, which is what allows a copy that pages stopped naming before it to be removed.
 */
class PageCacheEmptied
{
    private const FLAG = 'storeframe_rustprism_page_cache_emptied';

    /**
     * @param FlagManager $flagManager
     * @param Clock $clock
     */
    public function __construct(private readonly FlagManager $flagManager, private readonly Clock $clock)
    {
    }

    /**
     * Notes that the whole page cache is being emptied now.
     *
     * @return void
     */
    public function note(): void
    {
        $this->flagManager->saveFlag(self::FLAG, (int) $this->clock->now());
    }

    /**
     * The unix time of the last emptying that was seen; 0 for none.
     *
     * @return int
     */
    public function time(): int
    {
        $time = $this->flagManager->getFlagData(self::FLAG);
        return is_numeric($time) ? max(0, (int) $time) : 0;
    }
}
