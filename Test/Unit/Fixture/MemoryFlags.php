<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Magento\Framework\FlagManager;

/**
 * Flags in an array.
 */
class MemoryFlags extends FlagManager
{
    /**
     * @var array<string, mixed>
     */
    public array $flags = [];

    /**
     * @var \Throwable|null thrown by every call while set
     */
    public ?\Throwable $failure = null;

    // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod, Magento2.CodeAnalysis.EmptyBlock -- no database
    public function __construct()
    {
    }

    /**
     * @inheritdoc
     */
    public function getFlagData($code)
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        return $this->flags[$code] ?? null;
    }

    /**
     * @inheritdoc
     */
    public function saveFlag($code, $value)
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->flags[$code] = $value;
        return true;
    }
}
