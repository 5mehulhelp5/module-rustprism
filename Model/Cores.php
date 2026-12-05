<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

/**
 * The processor cores of the machine, for work that should leave half of them to the shop.
 *
 * Counted from the kernel's processor list. Where that cannot be read the answer is one core; the
 * program itself never starts more threads than the cores its process may use.
 */
class Cores
{
    /**
     * @param string $file the kernel's processor list
     */
    public function __construct(private readonly string $file = '/proc/cpuinfo')
    {
    }

    /**
     * The number of cores, at least one.
     *
     * @return int
     */
    public function count(): int
    {
        // phpcs:ignore Generic.PHP.NoSilencedErrors, Magento2.Functions.DiscouragedFunction -- the kernel's own list; unreadable counts as one core
        $list = @file_get_contents($this->file);
        return max(1, is_string($list) ? (int) preg_match_all('/^processor\s*:/m', $list) : 1);
    }

    /**
     * Half the cores, at least one.
     *
     * @return int
     */
    public function half(): int
    {
        return max(1, intdiv($this->count(), 2));
    }
}
