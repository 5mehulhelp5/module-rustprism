<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

use Magento\Framework\Filesystem;
use Psr\Log\LoggerInterface;
use Storeframe\Rustprism\Model\Image\Adapter;

/**
 * What the object manager hands out for the module's adapter when a plugin is declared on the image
 * adapter's save(): a subclass that runs the plugin's before, around and after methods around the
 * original method, in the order a generated interceptor runs them.
 */
class InterceptedAdapter extends Adapter
{
    /**
     * @param Filesystem $filesystem
     * @param LoggerInterface $logger
     * @param SavePlugin $plugin
     */
    public function __construct(Filesystem $filesystem, LoggerInterface $logger, private readonly SavePlugin $plugin)
    {
        parent::__construct($filesystem, $logger);
    }

    /**
     * @inheritdoc
     */
    public function save($destination = null, $newName = null)
    {
        $changed = $this->plugin->beforeSave($this, $destination, $newName);
        if (is_array($changed)) {
            [$destination, $newName] = $changed + [null, null];
        }
        $result = $this->plugin->aroundSave(
            $this,
            function ($destination = null, $newName = null) {
                return parent::save($destination, $newName);
            },
            $destination,
            $newName
        );
        return $this->plugin->afterSave($this, $result, $destination, $newName);
    }
}
