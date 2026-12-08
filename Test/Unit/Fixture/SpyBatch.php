<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Storeframe\Rustprism\Model\Batch;

/**
 * A batch that draws nothing: it keeps the order of the calls it gets and answers from a script.
 */
class SpyBatch extends Batch
{
    /**
     * @var string[]
     */
    public array $log = [];

    /**
     * @var array<int, int|null> what endOriginal() answers, call by call; null once used up
     */
    public array $tokens = [];

    /**
     * @var array<int, array<int, \Exception>> what flush() answers, call by call; [] once used up
     */
    public array $failures = [];

    public function __construct()
    {
    }

    /**
     * @inheritdoc
     */
    public function begin(): void
    {
        $this->log[] = 'begin';
    }

    /**
     * @inheritdoc
     */
    public function end(): void
    {
        $this->log[] = 'end';
    }

    /**
     * @inheritdoc
     */
    public function endOriginal(): ?int
    {
        return array_shift($this->tokens);
    }

    /**
     * @inheritdoc
     */
    public function flush(): array
    {
        $this->log[] = 'flush';
        return array_shift($this->failures) ?? [];
    }

    /**
     * @inheritdoc
     */
    public function discard(): void
    {
        $this->log[] = 'discard';
    }
}
