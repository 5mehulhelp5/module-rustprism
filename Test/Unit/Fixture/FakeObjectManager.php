<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Magento\Framework\ObjectManagerInterface;

/**
 * An object manager that builds the few types a test names, each from its own closure.
 */
class FakeObjectManager implements ObjectManagerInterface
{
    /**
     * @var array<int, array{0:string, 1:array}>
     */
    public array $created = [];

    /**
     * @param array<string, callable(array):object> $makers by type name
     */
    public function __construct(private array $makers = [])
    {
    }

    /**
     * Sets how a type is built.
     *
     * @param string $type
     * @param callable(array):object $maker
     * @return void
     */
    public function set(string $type, callable $maker): void
    {
        $this->makers[$type] = $maker;
    }

    /**
     * @inheritdoc
     */
    public function create($type, array $arguments = [])
    {
        if (!isset($this->makers[$type])) {
            throw new \LogicException('The test did not say how to build ' . $type);
        }
        $this->created[] = [$type, $arguments];
        return ($this->makers[$type])($arguments);
    }

    /**
     * @inheritdoc
     */
    public function get($type)
    {
        return $this->create($type);
    }

    /**
     * @inheritdoc
     */
    public function configure(array $configuration)
    {
    }

    /**
     * How many objects of a type were built.
     *
     * @param string $type
     * @return int
     */
    public function count(string $type): int
    {
        return count(array_filter($this->created, static fn (array $made): bool => $made[0] === $type));
    }
}
