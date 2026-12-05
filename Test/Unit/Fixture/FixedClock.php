<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Storeframe\Rustprism\Model\Clock;

/**
 * A clock that shows what the test sets, and can move on by itself every time it is read.
 */
class FixedClock extends Clock
{
    /**
     * @param float $time
     * @param float $step seconds added after every reading
     */
    public function __construct(public float $time = 1_000_000.0, public float $step = 0.0)
    {
    }

    /**
     * @inheritdoc
     */
    public function now(): float
    {
        $now = $this->time;
        $this->time += $this->step;
        return $now;
    }
}
