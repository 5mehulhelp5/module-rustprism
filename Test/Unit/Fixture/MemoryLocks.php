<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Magento\Framework\Lock\LockManagerInterface;

/**
 * Locks in an array, with a note of every call.
 */
class MemoryLocks implements LockManagerInterface
{
    /**
     * @var array<string, bool> the locks that are held
     */
    public array $held = [];

    /**
     * @var list<string>
     */
    public array $calls = [];

    /**
     * @inheritdoc
     */
    public function lock(string $name, int $timeout = -1): bool
    {
        $this->calls[] = 'lock ' . $name . ' ' . $timeout;
        if (isset($this->held[$name])) {
            return false;
        }
        $this->held[$name] = true;
        return true;
    }

    /**
     * @inheritdoc
     */
    public function unlock(string $name): bool
    {
        $this->calls[] = 'unlock ' . $name;
        unset($this->held[$name]);
        return true;
    }

    /**
     * @inheritdoc
     */
    public function isLocked(string $name): bool
    {
        return isset($this->held[$name]);
    }
}
