<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

/**
 * The time, so that code with a time budget can be tested without waiting.
 */
class Clock
{
    /**
     * Seconds since the Unix epoch, with fractions.
     *
     * @return float
     */
    public function now(): float
    {
        return microtime(true);
    }
}
