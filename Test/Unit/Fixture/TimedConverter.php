<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Storeframe\Rustprism\Model\Copy\Converter;

/**
 * A converter that takes a set time on the test's clock for every list, and notes what it was asked.
 */
class TimedConverter extends Converter
{
    /**
     * @var list<array{paths: list<string>, limit: float|null}>
     */
    public array $asked = [];

    /**
     * @var \Throwable|null thrown instead of converting while set
     */
    public ?\Throwable $failure = null;

    /**
     * @param Converter $converter
     * @param FixedClock $clock
     * @param float $seconds the clock moves on by this much per list
     */
    public function __construct(
        private readonly Converter $converter,
        private readonly FixedClock $clock,
        public float $seconds = 0.0
    ) {
    }

    /**
     * @inheritdoc
     */
    public function threads(): int
    {
        return $this->converter->threads();
    }

    /**
     * @inheritdoc
     */
    public function convert(array $rows, ?float $limit = null): array
    {
        $this->asked[] = ['paths' => array_column($rows, 'path'), 'limit' => $limit];
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->clock->time += $this->seconds;
        return $this->converter->convert($rows, $limit);
    }
}
