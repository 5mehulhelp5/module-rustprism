<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Magento\Framework\App\CacheInterface;

/**
 * A cache in an array.
 */
class MemoryCache implements CacheInterface
{
    /**
     * @var array<string, string>
     */
    public array $entries = [];

    /**
     * @inheritdoc
     */
    public function getFrontend()
    {
        throw new \LogicException('not used');
    }

    /**
     * @inheritdoc
     */
    public function load($identifier)
    {
        return $this->entries[$identifier] ?? false;
    }

    /**
     * @inheritdoc
     */
    public function save($data, $identifier, $tags = [], $lifeTime = null)
    {
        $this->entries[$identifier] = $data;
        return true;
    }

    /**
     * @inheritdoc
     */
    public function remove($identifier)
    {
        unset($this->entries[$identifier]);
        return true;
    }

    /**
     * @inheritdoc
     */
    public function clean($tags = [])
    {
        $this->entries = [];
        return true;
    }
}
